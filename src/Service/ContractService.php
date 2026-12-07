<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Contract;
use App\Entity\Order;
use App\Entity\StorageUnavailability;
use App\Enum\TerminationReason;
use App\Repository\ContractRepository;
use App\Repository\HandoverProtocolRepository;
use App\Repository\ManualPaymentRequestRepository;
use App\Repository\OrderRepository;
use App\Repository\StorageUnavailabilityRepository;
use App\Service\GoPay\GoPayClient;
use App\Service\Identity\ProvideIdentity;
use App\Service\Payment\VariableSymbolGenerator;

/**
 * Service for managing contract lifecycle.
 *
 * Handles: creation from order, termination, expiration tracking.
 */
final readonly class ContractService
{
    /**
     * VOP čl. X: a tenant who has not cleared the unit by the end of the lease
     * gets a substitute period of 15 calendar days before the landlord may
     * clear it. Nobody else may move in during that period.
     */
    public const int VACATE_PERIOD_DAYS = 15;

    public function __construct(
        private ContractRepository $contractRepository,
        private HandoverProtocolRepository $handoverProtocolRepository,
        private ManualPaymentRequestRepository $manualPaymentRequestRepository,
        private ContractDocumentGenerator $documentGenerator,
        private AuditLogger $auditLogger,
        private GoPayClient $goPayClient,
        private StorageUnavailabilityRepository $unavailabilityRepository,
        private OrderRepository $orderRepository,
        private ProvideIdentity $identityProvider,
        private VariableSymbolGenerator $variableSymbolGenerator,
        private string $contractTemplatePath,
    ) {
    }

    /**
     * Generate and attach document to a contract.
     *
     * @return string Path to the generated document
     */
    public function generateDocument(Contract $contract, ?string $signaturePath, \DateTimeImmutable $now, ?string $signingPlace = null, ?\DateTimeImmutable $signedAt = null): string
    {
        $documentPath = $this->documentGenerator->generate($contract, $this->contractTemplatePath, $signaturePath, $signingPlace, $signedAt);
        $contract->attachDocument($documentPath, $now);

        return $documentPath;
    }

    /**
     * Sign a contract.
     */
    public function signContract(Contract $contract, \DateTimeImmutable $now): void
    {
        if ($contract->isSigned()) {
            throw new \DomainException('Contract is already signed.');
        }

        $contract->sign($now);
        $this->auditLogger->logContractSigned($contract);
    }

    /**
     * Terminate a contract (natural end of term, notice, or early termination).
     */
    public function terminateContract(Contract $contract, \DateTimeImmutable $now, TerminationReason $reason = TerminationReason::EXPIRED): void
    {
        if ($contract->isTerminated()) {
            throw new \DomainException('Contract is already terminated.');
        }

        // Cancel recurring payment in GoPay if active
        if ($contract->hasActiveRecurringPayment()) {
            /** @var string $parentPaymentId */
            $parentPaymentId = $contract->goPayParentPaymentId;
            $this->goPayClient->voidRecurrence($parentPaymentId);
            $contract->cancelRecurringPayment();
        }

        $handover = $this->handoverProtocolRepository->findByContract($contract);
        $hasIncompleteHandover = null !== $handover && !$handover->isFullyCompleted();

        $contract->terminate($now, $reason, !$hasIncompleteHandover);
        $this->auditLogger->logContractTerminated($contract);

        // The terminated contract's unpaid cycle is now void — its receivable is
        // either crystallised into outstandingDebtAmount or forgiven. Cancel any
        // still-pending request so the payment overview stops double-counting it
        // as an overdue row (applies to the admin action and the overdue cron).
        foreach ($this->manualPaymentRequestRepository->findPendingByContract($contract) as $request) {
            $request->cancel();
        }

        if (!$hasIncompleteHandover) {
            $this->auditLogger->logStorageReleased($contract->storage, sprintf('Contract terminated (%s)', $reason->value));
        }

        // The debt e-mail asks for a bank transfer; without a variable symbol
        // (card orders) the FIO cron could never pair the payment.
        if ($contract->hasOutstandingDebt() && null === $contract->order->variableSymbol) {
            $contract->order->assignVariableSymbol($this->variableSymbolGenerator->generate($contract->order->id));
        }

        if (in_array($reason, [TerminationReason::PAYMENT_FAILURE, TerminationReason::ADMIN], true)) {
            $this->holdStorageForVacating($contract, $now);
        }
    }

    /**
     * A no-notice termination (non-payment, admin immediate) ends the lease
     * while the tenant's belongings are usually still inside. Block the unit
     * for the VOP čl. X vacate period so it cannot be booked by someone else
     * (2026-12-04: unit 4 Místek went straight to "available" after a
     * payment-failure termination). Admins can delete the block early from
     * the unavailability list once the unit is confirmed empty.
     *
     * Also re-applied when a rental renewal that had lifted this hold dies
     * unsigned ({@see \App\Event\RevertDeadRenewalHandler}).
     */
    public function holdStorageForVacating(Contract $contract, \DateTimeImmutable $now): void
    {
        $storage = $contract->storage;
        $start = $now->setTime(0, 0);
        $end = $start->modify(sprintf('+%d days', self::VACATE_PERIOD_DAYS));

        // Never override a booking that already exists for that window: the
        // block would silently double-book the unit for its new tenant.
        if ([] !== $this->contractRepository->findOverlappingByStorage($storage, $start, $end, $contract)
            || [] !== $this->orderRepository->findOverlappingByStorage($storage, $start, $end, $contract->order)) {
            $this->auditLogger->log(
                entityType: 'storage',
                entityId: $storage->id->toRfc4122(),
                eventType: 'vacate_hold_skipped',
                payload: ['contract_id' => $contract->id->toRfc4122(), 'reason' => 'storage already booked in the vacate period'],
                orderId: $contract->order->id,
                userIdContext: $contract->user->id,
            );

            return;
        }

        $this->unavailabilityRepository->save(new StorageUnavailability(
            id: $this->identityProvider->next(),
            storage: $storage,
            startDate: $start,
            endDate: $end,
            reason: sprintf(
                'Lhůta k vyklizení po ukončení smlouvy (čl. X VOP) – %s. Po vyklizení blokaci smažte.',
                $contract->user->fullName,
            ),
            createdBy: null,
            createdAt: $now,
        ));

        $storage->markUnavailable($now);

        $this->auditLogger->log(
            entityType: 'storage',
            entityId: $storage->id->toRfc4122(),
            eventType: 'vacate_hold_created',
            payload: [
                'contract_id' => $contract->id->toRfc4122(),
                'until' => $end->format('Y-m-d'),
            ],
            orderId: $contract->order->id,
            userIdContext: $contract->user->id,
        );
    }

    /**
     * Calculate outstanding debt: period between paidThroughDate and termination date.
     *
     * @return int Amount in haléře (cents), 0 if no debt
     */
    public function calculateOutstandingDebt(Contract $contract, \DateTimeImmutable $terminationDate): int
    {
        return $contract->calculateOutstandingDebt($terminationDate);
    }

    /**
     * Get contract for an order.
     */
    public function getContractForOrder(Order $order): ?Contract
    {
        return $this->contractRepository->findByOrder($order);
    }

    /**
     * Find contracts expiring within specified days.
     *
     * @return Contract[]
     */
    public function findExpiringContracts(int $days, \DateTimeImmutable $now): array
    {
        return $this->contractRepository->findExpiringWithinDays($days, $now);
    }

    /**
     * Find contracts expiring in exactly N days (for reminder emails).
     *
     * @return Contract[]
     */
    public function findContractsExpiringOnDay(int $daysFromNow, \DateTimeImmutable $now): array
    {
        $targetDate = $now->modify("+{$daysFromNow} days")->setTime(0, 0, 0);
        $nextDay = $targetDate->modify('+1 day');

        $contracts = $this->contractRepository->findExpiringWithinDays($daysFromNow, $now);

        // Spec 076: no contract auto-extends, so EVERY contract hitting the
        // reminder offset gets the expiration e-mail (with the continuation CTA).
        return array_filter($contracts, function (Contract $contract) use ($targetDate, $nextDay) {
            $endDate = $contract->endDate->setTime(0, 0, 0);

            return $endDate >= $targetDate && $endDate < $nextDay;
        });
    }

    /**
     * Check if contract can be terminated.
     */
    public function canTerminate(Contract $contract): bool
    {
        return !$contract->isTerminated();
    }

    /**
     * Get days remaining until contract expires.
     */
    public function getDaysRemaining(Contract $contract, \DateTimeImmutable $now): ?int
    {
        if ($contract->isTerminated()) {
            return null;
        }

        $diff = $now->diff($contract->endDate);

        if ($diff->invert) {
            return 0; // Already expired
        }

        // Days is false only when using DateTimeImmutable::diff with relative DateInterval
        // For absolute date diffs, it's always an int
        return (int) $diff->days;
    }
}
