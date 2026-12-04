<?php

declare(strict_types=1);

namespace App\Service\Order;

use App\Entity\Contract;
use App\Entity\Order;
use App\Enum\OrderStatus;
use App\Repository\ContractRepository;

/**
 * The order status as admins / landlords see it in lists: for a COMPLETED
 * order the CONTRACT state ("Aktivní", "Aktivní (výpověď podána)",
 * "Pozastaveno z důvodu nezaplacení", …), never the bare "Dokončeno"
 * order-flow status.
 *
 * Single source for {@see \App\Twig\OrderStatusBadgeExtension} (list badges)
 * and the portal search palette.
 */
final readonly class OrderStatusBadge
{
    /** @var array<string, array{string, string}> */
    private const array PRE_COMPLETION = [
        'created' => ['Vytvořeno', 'gray'],
        'reserved' => ['Rezervováno', 'yellow'],
        'awaiting_payment' => ['Čeká na platbu', 'amber'],
        'paid' => ['Zaplaceno', 'green'],
        'cancelled' => ['Zrušeno', 'red'],
        'expired' => ['Expirováno', 'gray'],
    ];

    private const array VARIANT_TONES = [
        'success' => 'green',
        'info' => 'blue',
        'warning' => 'amber',
        'error' => 'red',
        'neutral' => 'gray',
    ];

    public function __construct(
        private ContractRepository $contractRepository,
        private OrderDisplayStatusResolver $resolver,
    ) {
    }

    /**
     * @param bool $lookUpContract load the contract when none is passed
     *                             (false when the caller already batch-loaded
     *                             contracts and null really means "none")
     *
     * @return array{label: string, tone: string, title: string|null}
     */
    public function resolve(Order $order, ?Contract $contract = null, bool $lookUpContract = true): array
    {
        if (OrderStatus::COMPLETED !== $order->status) {
            [$label, $tone] = self::PRE_COMPLETION[$order->status->value];

            return ['label' => $label, 'tone' => $tone, 'title' => null];
        }

        if (null === $contract && $lookUpContract) {
            $contract = $this->contractRepository->findByOrder($order);
        }
        $display = $this->resolver->resolve($order, $contract);

        $title = $display->description;
        if (null !== $contract?->terminatedAt) {
            $title = sprintf('%s (%s)', $title ?? 'Smlouva ukončena', $contract->terminatedAt->format('d.m.Y'));
        }

        return [
            'label' => $display->label,
            'tone' => self::VARIANT_TONES[$display->variant] ?? 'gray',
            'title' => $title,
        ];
    }
}
