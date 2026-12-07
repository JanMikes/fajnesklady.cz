<?php

declare(strict_types=1);

namespace App\Service\Payment;

use App\Enum\AllocationStepType;

/**
 * What a given amount of money would settle for a given order, computed without
 * touching anything. The admin confirm screen renders exactly the plan that
 * {@see PaymentAllocator::apply()} will then execute.
 */
final readonly class AllocationPlan
{
    /**
     * @param list<AllocationStep> $steps
     */
    public function __construct(
        public array $steps,
        /** Money on the table: the incoming transfer plus any contract credit. */
        public int $available,
        /** Credit drawn on to build this plan (already included in $available). */
        public int $creditUsed,
        /**
         * Money that reached no obligation and has nowhere to go — only possible
         * for an order with no contract, which has no credit balance to hold it.
         */
        public int $unallocated,
    ) {
    }

    public function totalAllocated(): int
    {
        $total = 0;
        foreach ($this->steps as $step) {
            if (AllocationStepType::CREDIT !== $step->type) {
                $total += $step->allocated;
            }
        }

        return $total;
    }

    public function settlesEverything(): bool
    {
        foreach ($this->steps as $step) {
            if (AllocationStepType::CREDIT === $step->type) {
                continue;
            }
            if (!$step->fullySettled) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether this transfer, auto-matched, deserves the "Neshoda částky" flag
     * (admin badge + admin and customer e-mails) — and what to report as the
     * expected amount. Null when the money squares with what it reached.
     *
     *  - Shortfall: an obligation the money REACHED but could not finish (a
     *    partly paid debt / first payment, or a cycle whose all-or-nothing rule
     *    parked the money as credit). Expected = that obligation.
     *  - Overpayment: money nothing could take (no contract yet to hold credit),
     *    which used to be paired as a clean match and forgotten. Expected =
     *    what the transfer did settle.
     *
     * A later obligation the money never reached is NOT a shortfall: money goes
     * to the debt first, and a customer who paid exactly the debt they were
     * asked for did nothing wrong (2026-12-07, orders 01a25004 + 01a23847 were
     * told their exact debt payment "did not match" the monthly rent).
     */
    public function mismatchExpectedAmount(): ?int
    {
        $funds = $this->available;

        foreach ($this->obligationSteps() as $step) {
            if (!$step->fullySettled && $funds > 0) {
                return $step->expected;
            }

            $funds -= $step->allocated;
        }

        if ($this->unallocated > 0) {
            return $this->totalAllocated();
        }

        return null;
    }

    public function step(AllocationStepType $type): ?AllocationStep
    {
        foreach ($this->steps as $step) {
            if ($type === $step->type) {
                return $step;
            }
        }

        return null;
    }

    /**
     * The obligations this money touched, credit aside — what the admin confirm
     * screen lists.
     *
     * @return list<AllocationStep>
     */
    public function obligationSteps(): array
    {
        return array_values(array_filter(
            $this->steps,
            static fn (AllocationStep $step): bool => AllocationStepType::CREDIT !== $step->type,
        ));
    }

    public function creditAdded(): int
    {
        $step = $this->step(AllocationStepType::CREDIT);

        return null !== $step ? $step->allocated : 0;
    }
}
