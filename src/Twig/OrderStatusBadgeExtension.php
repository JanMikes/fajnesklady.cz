<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Contract;
use App\Entity\Order;
use App\Service\Order\OrderStatusBadge;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Status badge for an order row. OrderStatus::COMPLETED only means "the order
 * flow finished and a contract exists" — rendering it raw as "Dokončeno" made
 * every running rental look finished. For completed orders the badge shows the
 * CONTRACT's state instead (Aktivní / výpověď podána / platba selhala /
 * ukončeno …) via {@see OrderStatusBadge}; pre-completion statuses keep their
 * granular admin labels.
 *
 * Rendered by components/order_status_badge.html.twig.
 */
final class OrderStatusBadgeExtension extends AbstractExtension
{
    public function __construct(
        private readonly OrderStatusBadge $orderStatusBadge,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('order_status_badge', $this->badge(...)),
        ];
    }

    /**
     * @return array{label: string, tone: string, title: string|null}
     */
    public function badge(Order $order, ?Contract $contract = null): array
    {
        return $this->orderStatusBadge->resolve($order, $contract);
    }
}
