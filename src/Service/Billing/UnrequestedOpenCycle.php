<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Entity\Contract;
use App\Repository\ManualPaymentRequestRepository;

/**
 * A manual-track contract whose current cycle is already inside its request
 * window but has no payment request at all: the request should have gone out
 * and did not. (2026-12-07: two rentals activated after their initial offset
 * day and nothing asked them for the next period.) The admin "Odeslat výzvu k
 * platbě" button creates and sends it.
 */
final readonly class UnrequestedOpenCycle
{
    public function __construct(
        private ManualPaymentRequestRepository $manualPaymentRequestRepository,
    ) {
    }

    public function exists(Contract $contract, \DateTimeImmutable $now): bool
    {
        $dueDate = $contract->nextBillingDate;

        return null !== $dueDate
            && $contract->usesManualBillingTrack()
            && !$contract->isTerminated()
            && !$contract->isFree()
            && ManualBillingReminderSchedule::fromOrder($contract->order)->isRequestWindowOpen($now, $dueDate)
            && null === $this->manualPaymentRequestRepository->findByContractAndPeriod($contract, $dueDate);
    }
}
