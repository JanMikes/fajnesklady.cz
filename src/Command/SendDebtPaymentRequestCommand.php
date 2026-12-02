<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Order;

/**
 * Admin (re)sends the debt payment request for an order: the debt left on its
 * terminated contract, or the onboarding debt from a previous contract.
 */
final readonly class SendDebtPaymentRequestCommand
{
    public function __construct(
        public Order $order,
    ) {
    }
}
