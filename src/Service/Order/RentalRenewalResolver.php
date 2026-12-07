<?php

declare(strict_types=1);

namespace App\Service\Order;

use App\Entity\Order;
use App\Enum\TerminationReason;
use App\Repository\ContractRepository;
use App\Repository\OrderRepository;
use App\Repository\StorageUnavailabilityRepository;
use App\Service\ContractService;
use App\Service\StorageAvailabilityChecker;
use App\Value\RentalRenewal;

/**
 * A rental that ended WITHOUT notice (the overdue sweep, or an admin's
 * immediate termination) can be renewed: the customer usually still has their
 * things in the unit and simply missed a payment. The renewal is a new admin
 * onboarding order for the same customer and unit — never an un-termination
 * of the old contract, whose termination already voided the card token,
 * cancelled the open payment requests and e-mailed the customer.
 */
final readonly class RentalRenewalResolver
{
    private const array RENEWABLE_REASONS = [TerminationReason::PAYMENT_FAILURE, TerminationReason::ADMIN];

    public function __construct(
        private ContractRepository $contractRepository,
        private OrderRepository $orderRepository,
        private StorageUnavailabilityRepository $unavailabilityRepository,
        private StorageAvailabilityChecker $availabilityChecker,
    ) {
    }

    /**
     * Null when the order's rental is not of the renewable kind at all (still
     * running, ended at its term or by the tenant's notice, never started).
     */
    public function resolve(Order $previous, \DateTimeImmutable $now): ?RentalRenewal
    {
        $contract = $this->contractRepository->findByOrder($previous);

        if (null === $contract
            || !$contract->isTerminated()
            || !in_array($contract->terminationReason, self::RENEWABLE_REASONS, true)) {
            return null;
        }

        $today = $now->setTime(0, 0);
        $endDate = $contract->endDate > $today ? $contract->endDate : $today->modify('+1 month');

        $terminationDay = ($contract->terminatedAt ?? $now)->setTime(0, 0);
        $hold = $this->unavailabilityRepository->findVacateHold($contract->storage, $terminationDay, $today, ContractService::VACATE_PERIOD_DAYS);
        $gapDays = $terminationDay < $today ? (int) $terminationDay->diff($today)->days : 0;

        return new RentalRenewal(
            previousOrder: $previous,
            contract: $contract,
            liveRenewal: $this->orderRepository->findLiveRenewalOf($previous),
            vacateHold: $hold,
            sameUnitAvailable: $this->availabilityChecker->isAvailable($contract->storage, $today, $endDate, ignoreUnavailability: $hold),
            debtInHaler: $contract->hasOutstandingDebt() ? (int) $contract->outstandingDebtAmount : 0,
            gapDays: $gapDays,
            gapAmountInHaler: (int) round($gapDays * $contract->getEffectiveMonthlyAmount() / 30),
            suggestedStartDate: $today,
            suggestedEndDate: $endDate,
        );
    }
}
