<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Payment;

use App\Enum\AllocationStepType;
use App\Service\Payment\AllocationPlan;
use App\Service\Payment\AllocationStep;
use PHPUnit\Framework\TestCase;

/**
 * When does an auto-matched transfer deserve the "Neshoda částky" flag (admin
 * badge + admin and customer e-mails)?
 *
 * 2026-12-07: two customers paid EXACTLY the debt they were asked for and were
 * told the amount did not match, because the waterfall's next obligation (the
 * first payment / the cycle) was reached with nothing left and counted as an
 * unsettled shortfall. Money is applied to the debt first; a transfer that
 * finishes what it reached is not a mismatch.
 */
final class AllocationPlanTest extends TestCase
{
    public function testDebtPaidExactlyIsNotAMismatchEvenIfALaterObligationGotNothing(): void
    {
        $plan = new AllocationPlan(
            steps: [
                new AllocationStep(AllocationStepType::ONBOARDING_DEBT, expected: 25_000, allocated: 25_000, fullySettled: true),
                new AllocationStep(AllocationStepType::FIRST_PAYMENT, expected: 150_000, allocated: 0, fullySettled: false),
            ],
            available: 25_000,
            creditUsed: 0,
            unallocated: 0,
        );

        self::assertNull($plan->mismatchExpectedAmount());
    }

    public function testDebtPaidExactlyBeforeAnUntouchedCycleIsNotAMismatch(): void
    {
        $plan = new AllocationPlan(
            steps: [
                new AllocationStep(AllocationStepType::ONBOARDING_DEBT, expected: 2_400_000, allocated: 2_400_000, fullySettled: true),
                new AllocationStep(AllocationStepType::BILLING_CYCLE, expected: 240_000, allocated: 0, fullySettled: false),
            ],
            available: 2_400_000,
            creditUsed: 0,
            unallocated: 0,
        );

        self::assertNull($plan->mismatchExpectedAmount());
    }

    public function testPartlyPaidDebtIsAMismatch(): void
    {
        $plan = new AllocationPlan(
            steps: [
                new AllocationStep(AllocationStepType::ONBOARDING_DEBT, expected: 25_000, allocated: 10_000, fullySettled: false),
            ],
            available: 10_000,
            creditUsed: 0,
            unallocated: 0,
        );

        self::assertSame(25_000, $plan->mismatchExpectedAmount());
    }

    public function testPartlyPaidFirstPaymentAfterTheDebtIsAMismatch(): void
    {
        $plan = new AllocationPlan(
            steps: [
                new AllocationStep(AllocationStepType::ONBOARDING_DEBT, expected: 25_000, allocated: 25_000, fullySettled: true),
                new AllocationStep(AllocationStepType::FIRST_PAYMENT, expected: 150_000, allocated: 50_000, fullySettled: false),
            ],
            available: 75_000,
            creditUsed: 0,
            unallocated: 0,
        );

        self::assertSame(150_000, $plan->mismatchExpectedAmount());
    }

    /**
     * A cycle is all-or-nothing: an under-payment allocates 0 to it and parks
     * the money as credit. The money DID reach the cycle, so it stays flagged.
     */
    public function testCycleShortfallParkedAsCreditIsStillAMismatch(): void
    {
        $plan = new AllocationPlan(
            steps: [
                new AllocationStep(AllocationStepType::BILLING_CYCLE, expected: 150_000, allocated: 0, fullySettled: false),
                new AllocationStep(AllocationStepType::CREDIT, expected: 100_000, allocated: 100_000, fullySettled: true),
            ],
            available: 100_000,
            creditUsed: 0,
            unallocated: 0,
        );

        self::assertSame(150_000, $plan->mismatchExpectedAmount());
    }

    /**
     * Money with nowhere to go (no contract yet to hold credit) used to be
     * paired as a clean match and silently forgotten. It is an over-payment:
     * expected = what the transfer actually settled.
     */
    public function testSurplusWithNowhereToGoIsAnOverpayment(): void
    {
        $plan = new AllocationPlan(
            steps: [
                new AllocationStep(AllocationStepType::ONBOARDING_DEBT, expected: 25_000, allocated: 25_000, fullySettled: true),
            ],
            available: 175_000,
            creditUsed: 0,
            unallocated: 150_000,
        );

        self::assertSame(25_000, $plan->mismatchExpectedAmount());
    }

    public function testSurplusParkedAsContractCreditIsNotAMismatch(): void
    {
        $plan = new AllocationPlan(
            steps: [
                new AllocationStep(AllocationStepType::BILLING_CYCLE, expected: 150_000, allocated: 150_000, fullySettled: true),
                new AllocationStep(AllocationStepType::CREDIT, expected: 50_000, allocated: 50_000, fullySettled: true),
            ],
            available: 200_000,
            creditUsed: 0,
            unallocated: 0,
        );

        self::assertNull($plan->mismatchExpectedAmount());
    }
}
