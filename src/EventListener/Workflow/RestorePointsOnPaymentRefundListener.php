<?php

declare(strict_types=1);

namespace Abderrahim\SyliusLoyaltyPlugin\EventListener\Workflow;

use Abderrahim\SyliusLoyaltyPlugin\Entity\Order\LoyaltyOrderInterface;
use Abderrahim\SyliusLoyaltyPlugin\Repository\LoyaltyAccountRepositoryInterface;
use Abderrahim\SyliusLoyaltyPlugin\Service\LoyaltyBalanceManagerInterface;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Workflow\Event\CompletedEvent;

/**
 * When an order is fully refunded, reverse its loyalty effects like a cancellation does:
 * revoke the points it earned and restore the points it redeemed.
 *
 * Workflow: sylius_payment, transition: refund
 */
#[AsEventListener(event: 'workflow.sylius_payment.completed.refund')]
final class RestorePointsOnPaymentRefundListener
{
    public function __construct(
        private readonly LoyaltyAccountRepositoryInterface $accountRepository,
        private readonly LoyaltyBalanceManagerInterface $balanceManager,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(CompletedEvent $event): void
    {
        $payment = $event->getSubject();
        if (!$payment instanceof PaymentInterface) {
            return;
        }

        $order = $payment->getOrder();
        if (!$order instanceof OrderInterface || !$order instanceof LoyaltyOrderInterface) {
            return;
        }

        // Another payment of this order is still paid: the order is only partly refunded
        foreach ($order->getPayments() as $otherPayment) {
            if ($otherPayment !== $payment && $otherPayment->getState() === PaymentInterface::STATE_COMPLETED) {
                return;
            }
        }

        $customer = $order->getCustomer();
        if ($customer === null) {
            return;
        }

        $account = $this->accountRepository->findOneByCustomer($customer);
        if ($account === null) {
            return;
        }

        // Lock the account row to prevent concurrent double-restore
        $this->entityManager->find($account::class, $account->getId(), LockMode::PESSIMISTIC_WRITE);
        $this->entityManager->refresh($account);

        $this->balanceManager->revokePointsForOrder($order, 'refunded');
        $this->balanceManager->revokeBonusForOrder($order, 'refunded');
        $this->balanceManager->restorePointsForOrder($order, 'refunded');

        $this->entityManager->flush();
    }
}
