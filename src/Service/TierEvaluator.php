<?php

declare(strict_types=1);

namespace Abderrahim\SyliusLoyaltyPlugin\Service;

use Abderrahim\SyliusLoyaltyPlugin\Entity\LoyaltyAccountInterface;
use Abderrahim\SyliusLoyaltyPlugin\Entity\LoyaltyTierInterface;
use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Component\Resource\Repository\RepositoryInterface;
use Symfony\Component\EventDispatcher\GenericEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class TierEvaluator implements TierEvaluatorInterface
{
    /** Dispatched with the account as subject and the "tier" and "previousTier" arguments. */
    public const TIER_UPGRADED_EVENT = 'sylius_loyalty.tier_upgraded';

    public function __construct(
        private readonly RepositoryInterface $tierRepository,
        private readonly LoyaltyConfigurationProviderInterface $configProvider,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
    ) {
    }

    public function evaluate(LoyaltyAccountInterface $account, ?ChannelInterface $channel = null, bool $allowDowngrade = false): void
    {
        $config = $channel !== null
            ? $this->configProvider->getConfigurationForChannel($channel)
            : $this->configProvider->getConfiguration();

        if (!$config->isTiersEnabled()) {
            return;
        }

        $tiers = $this->tierRepository->findBy(
            ['enabled' => true],
            ['minPoints' => 'DESC'],
        );

        $currentTier = $account->getTier();
        $lifetimePoints = $account->getLifetimePoints();

        $earnedTier = null;
        foreach ($tiers as $tier) {
            assert($tier instanceof LoyaltyTierInterface);
            if ($lifetimePoints >= $tier->getMinPoints()) {
                $earnedTier = $tier;

                break;
            }
        }

        if ($earnedTier !== null && ($currentTier === null || $earnedTier->getMinPoints() > $currentTier->getMinPoints())) {
            $account->setTier($earnedTier);
            $this->eventDispatcher?->dispatch(
                new GenericEvent($account, ['tier' => $earnedTier, 'previousTier' => $currentTier]),
                self::TIER_UPGRADED_EVENT,
            );

            return;
        }

        if ($allowDowngrade && $earnedTier !== $currentTier) {
            $account->setTier($earnedTier);
        }
    }
}
