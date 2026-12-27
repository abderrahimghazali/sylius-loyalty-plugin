<?php

declare(strict_types=1);

namespace Abderrahim\SyliusLoyaltyPlugin\EventListener;

use Sylius\Bundle\ApiBundle\Event\OrderCompleted;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Repository\OrderRepositoryInterface;
use Symfony\Component\EventDispatcher\GenericEvent;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The API checkout does not dispatch sylius.order.post_complete; it publishes OrderCompleted on the
 * event bus instead. Award the same points as the shop checkout does.
 */
#[AsMessageHandler(bus: 'sylius.event_bus')]
final class ApiOrderCompletedHandler
{
    /** @param OrderRepositoryInterface<OrderInterface> $orderRepository */
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly OrderCompleteListener $orderCompleteListener,
        private readonly FirstOrderBonusListener $firstOrderBonusListener,
    ) {
    }

    public function __invoke(OrderCompleted $orderCompleted): void
    {
        $order = $this->orderRepository->findOneBy(['tokenValue' => $orderCompleted->orderToken()]);
        if (!$order instanceof OrderInterface) {
            return;
        }

        ($this->orderCompleteListener)(new GenericEvent($order));
        ($this->firstOrderBonusListener)(new GenericEvent($order));
    }
}
