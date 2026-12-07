<?php

declare(strict_types=1);

namespace App\Value;

use App\Entity\Contract;
use App\Entity\Order;
use App\Entity\StorageUnavailability;

/**
 * Everything the admin needs to decide on, and carry out, the renewal of a
 * rental that ended without notice (non-payment or admin termination): is it
 * possible, what happens to the debt and to the unit, and what the days
 * between the termination and today would cost.
 */
final readonly class RentalRenewal
{
    public function __construct(
        public Order $previousOrder,
        public Contract $contract,
        /** The renewal already created from this order (still alive), if any. */
        public ?Order $liveRenewal,
        /** The system vacate hold still blocking the unit, if any. */
        public ?StorageUnavailability $vacateHold,
        /** Whether a new booking of the SAME unit from today would clash with someone else. */
        public bool $sameUnitAvailable,
        /** Post-termination debt that moves over to the renewal order. */
        public int $debtInHaler,
        /** Whole days from the termination day up to (not including) today. */
        public int $gapDays,
        /** Those days at the contract's monthly rate (÷ 30, as the debt is computed). */
        public int $gapAmountInHaler,
        /** Today — a renewal starts now; a backdated start would need a false "paid through". */
        public \DateTimeImmutable $suggestedStartDate,
        /** The original end of the lease, or a month from today when that has passed. */
        public \DateTimeImmutable $suggestedEndDate,
    ) {
    }

    public function isEligible(): bool
    {
        return null === $this->liveRenewal;
    }

    public function hasDebt(): bool
    {
        return $this->debtInHaler > 0;
    }
}
