<?php

declare(strict_types=1);

namespace App\Event;

use Symfony\Component\Uid\Uuid;

/**
 * Admin asked the customer (again) to pay the debt left on a terminated
 * contract (`Contract::$outstandingDebtAmount`). The handler reads the amount
 * live, so a partial settle / waive in between is reflected.
 */
final readonly class ContractDebtPaymentRequested
{
    public function __construct(
        public Uuid $contractId,
        public \DateTimeImmutable $occurredOn,
    ) {
    }
}
