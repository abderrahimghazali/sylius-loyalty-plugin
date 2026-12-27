<?php

declare(strict_types=1);

namespace Abderrahim\SyliusLoyaltyPlugin\Service;

use Abderrahim\SyliusLoyaltyPlugin\Entity\LoyaltyAccountInterface;
use Abderrahim\SyliusLoyaltyPlugin\Entity\PointTransactionInterface;
use Abderrahim\SyliusLoyaltyPlugin\Enum\TransactionType;
use Abderrahim\SyliusLoyaltyPlugin\Repository\LoyaltyAccountRepositoryInterface;
use Abderrahim\SyliusLoyaltyPlugin\Repository\PointTransactionRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Customer\Model\CustomerInterface;
use Sylius\Component\Resource\Factory\FactoryInterface;

final class LoyaltyBalanceManager implements LoyaltyBalanceManagerInterface
{
    public function __construct(
        private readonly LoyaltyAccountRepositoryInterface $accountRepository,
        private readonly PointTransactionRepositoryInterface $transactionRepository,
        private readonly FactoryInterface $accountFactory,
        private readonly FactoryInterface $transactionFactory,
        private readonly EntityManagerInterface $entityManager,
        private readonly PointsCalculatorInterface $pointsCalculator,
        private readonly TierEvaluatorInterface $tierEvaluator,
        private readonly LoyaltyConfigurationProviderInterface $configProvider,
    ) {
    }

    public function getOrCreateAccount(CustomerInterface $customer): LoyaltyAccountInterface
    {
        $account = $this->accountRepository->findOneByCustomer($customer);

        if ($account !== null) {
            return $account;
        }

        /** @var LoyaltyAccountInterface $account */
        $account = $this->accountFactory->createNew();
        $account->setCustomer($customer);

        $this->entityManager->persist($account);

        return $account;
    }

    public function addTransaction(
        LoyaltyAccountInterface $account,
        TransactionType $type,
        int $points,
        ?string $description = null,
        ?OrderInterface $order = null,
        ?ChannelInterface $channel = null,
    ): PointTransactionInterface {
        return $this->record($account, $type, $points, $description, $order, $channel);
    }

    /**
     * @param int|null $consume for debits, how many points to take from the oldest credits (defaults to the full debit)
     */
    private function record(
        LoyaltyAccountInterface $account,
        TransactionType $type,
        int $points,
        ?string $description = null,
        ?OrderInterface $order = null,
        ?ChannelInterface $channel = null,
        bool $countsTowardLifetime = true,
        ?int $consume = null,
    ): PointTransactionInterface {
        /** @var PointTransactionInterface $transaction */
        $transaction = $this->transactionFactory->createNew();
        $transaction->setType($type);
        $transaction->setPoints($points);
        $transaction->setDescription($description);
        $transaction->setOrder($order);

        // Set expiry for earn/bonus transactions using channel-specific config
        $config = $channel !== null
            ? $this->configProvider->getConfigurationForChannel($channel)
            : $this->configProvider->getConfiguration();

        $expiryDays = $config->getExpiryDays();
        if (in_array($type, [TransactionType::Earn, TransactionType::Bonus], true) && $expiryDays > 0) {
            $expiresAt = new \DateTime(sprintf('+%d days', $expiryDays));
            $transaction->setExpiresAt($expiresAt);
        }

        // Update account balance — clamp debits to available balance
        if ($type->isDebit()) {
            $safePoints = min($points, $account->getPointsBalance());
            if ($safePoints <= 0) {
                return $transaction;
            }
            $transaction->setPoints($safePoints);
            $account->addTransaction($transaction);
            $account->debitPoints($safePoints);
            $this->consumeOldestCredits($account, min($consume ?? $safePoints, $safePoints));
        } else {
            $transaction->setRemainingPoints($points);
            $account->addTransaction($transaction);
            $account->creditPoints($points, $countsTowardLifetime);
        }

        // Re-evaluate tier
        $this->tierEvaluator->evaluate($account, $channel);

        $this->entityManager->persist($transaction);

        return $transaction;
    }

    /**
     * Keeps track of which credits a debit used up, so expiry only removes points that are still unspent.
     */
    private function consumeOldestCredits(LoyaltyAccountInterface $account, int $points): void
    {
        if ($points <= 0 || $account->getId() === null) {
            return;
        }

        foreach ($this->transactionRepository->findOpenCredits($account) as $credit) {
            $taken = min($points, $credit->getRemainingPoints());
            $credit->setRemainingPoints($credit->getRemainingPoints() - $taken);
            $points -= $taken;

            if ($points <= 0) {
                return;
            }
        }
    }

    public function awardPointsForOrder(OrderInterface $order): ?PointTransactionInterface
    {
        $customer = $order->getCustomer();
        if ($customer === null) {
            return null;
        }

        $account = $this->getOrCreateAccount($customer);

        if (!$account->isEnabled()) {
            return null;
        }

        // A newly created account (no ID yet) cannot have existing transactions
        if ($account->getId() !== null) {
            $existing = $this->transactionRepository->findEarnByOrder($account, $order);
            if ($existing !== null) {
                return null;
            }
        }

        $channel = $order->getChannel();
        $points = $this->pointsCalculator->calculateForOrder($order, $account, $channel);

        if ($points <= 0) {
            return null;
        }

        return $this->addTransaction(
            $account,
            TransactionType::Earn,
            $points,
            sprintf('Points earned for order #%s', $order->getNumber()),
            $order,
            $channel,
        );
    }

    public function revokePointsForOrder(OrderInterface $order, string $reason = 'cancelled'): ?PointTransactionInterface
    {
        $account = $this->findAccountForOrder($order);
        if ($account === null) {
            return null;
        }

        $earnTransaction = $this->transactionRepository->findEarnByOrder($account, $order);
        if ($earnTransaction === null) {
            return null;
        }

        // Idempotency: check if points were already revoked for this order
        $existingDeduct = $this->transactionRepository->findDeductByOrder($account, $order);
        if ($existingDeduct !== null) {
            return null;
        }

        return $this->revoke($account, $earnTransaction, $order, sprintf('Points revoked for %s order #%s', $reason, $order->getNumber()));
    }

    public function revokeBonusForOrder(OrderInterface $order, string $reason = 'cancelled'): ?PointTransactionInterface
    {
        $account = $this->findAccountForOrder($order);
        if ($account === null) {
            return null;
        }

        $bonusTransaction = $this->transactionRepository->findBonusByOrder($account, $order);
        if ($bonusTransaction === null) {
            return null;
        }

        // Idempotency: a Deduct transaction on this order whose description starts with "Bonus revoked"
        $existingDeduct = $this->transactionRepository->findBonusDeductByOrder($account, $order);
        if ($existingDeduct !== null) {
            return null;
        }

        return $this->revoke($account, $bonusTransaction, $order, sprintf('Bonus revoked for %s order #%s', $reason, $order->getNumber()));
    }

    public function restorePointsForOrder(OrderInterface $order, string $reason = 'cancelled'): ?PointTransactionInterface
    {
        $account = $this->findAccountForOrder($order);
        if ($account === null) {
            return null;
        }

        $redeemTransaction = $this->transactionRepository->findRedeemByOrder($account, $order);
        if ($redeemTransaction === null || $this->transactionRepository->findRestoreByOrder($account, $order) !== null) {
            return null;
        }

        return $this->record(
            $account,
            TransactionType::Adjust,
            $redeemTransaction->getPoints(),
            sprintf('Points restored for %s order #%s', $reason, $order->getNumber()),
            $order,
            countsTowardLifetime: false,
        );
    }

    public function expireTransaction(PointTransactionInterface $transaction): ?PointTransactionInterface
    {
        $account = $transaction->getLoyaltyAccount();
        $remaining = $transaction->getRemainingPoints();

        $transaction->setRemainingPoints(0);
        $transaction->setExpired(true);

        if ($account === null || $remaining <= 0) {
            return null;
        }

        return $this->record(
            $account,
            TransactionType::Expire,
            $remaining,
            sprintf('Points expired (earned on %s)', $transaction->getCreatedAt()?->format('Y-m-d')),
            consume: 0,
        );
    }

    private function findAccountForOrder(OrderInterface $order): ?LoyaltyAccountInterface
    {
        $customer = $order->getCustomer();

        return $customer !== null ? $this->accountRepository->findOneByCustomer($customer) : null;
    }

    /**
     * Takes back an earn or bonus: closes the original so it cannot expire later, and removes it from lifetime points.
     */
    private function revoke(
        LoyaltyAccountInterface $account,
        PointTransactionInterface $original,
        OrderInterface $order,
        string $description,
    ): ?PointTransactionInterface {
        // Already expired: those points are gone, there is nothing left to take back
        if ($original->isExpired()) {
            return null;
        }

        $unspent = $original->getRemainingPoints();
        $original->setRemainingPoints(0);
        $original->setExpired(true);
        $account->revokeLifetimePoints($original->getPoints());

        $deduction = $this->record(
            $account,
            TransactionType::Deduct,
            $original->getPoints(),
            $description,
            $order,
            $order->getChannel(),
            consume: $original->getPoints() - $unspent,
        );

        $this->tierEvaluator->evaluate($account, $order->getChannel(), true);

        return $deduction;
    }
}
