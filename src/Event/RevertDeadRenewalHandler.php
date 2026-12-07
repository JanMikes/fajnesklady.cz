<?php

declare(strict_types=1);

namespace App\Event;

use App\Entity\Contract;
use App\Entity\Order;
use App\Enum\AllocationStepType;
use App\Repository\BankTransactionAllocationRepository;
use App\Repository\ContractRepository;
use App\Repository\OrderRepository;
use App\Service\AuditLogger;
use App\Service\ContractService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A rental renewal takes over two things from the terminated rental: its
 * post-termination debt (moved into the new order's onboarding debt) and the
 * vacate hold on its unit (lifted). When the renewal dies before it ever
 * became a contract — admin cancels it, or the customer never signs and it
 * expires — both must go back, or the debt vanishes with the dead order and
 * the unit turns "available" with the customer's things still inside.
 */
final readonly class RevertDeadRenewalHandler
{
    public function __construct(
        private OrderRepository $orderRepository,
        private ContractRepository $contractRepository,
        private BankTransactionAllocationRepository $allocationRepository,
        private ContractService $contractService,
        private AuditLogger $auditLogger,
    ) {
    }

    #[AsMessageHandler]
    public function onCancelled(OrderCancelled $event): void
    {
        $this->revert($this->orderRepository->get($event->orderId), 'cancelled', $event->occurredOn);
    }

    #[AsMessageHandler]
    public function onExpired(OrderExpired $event): void
    {
        $this->revert($this->orderRepository->get($event->orderId), 'expired', $event->occurredOn);
    }

    private function revert(Order $order, string $why, \DateTimeImmutable $now): void
    {
        $previous = $order->renewalOf;
        if (null === $previous) {
            return;
        }

        $contract = $this->contractRepository->findByOrder($previous);
        if (null === $contract) {
            return;
        }

        $this->restoreDebt($order, $contract, $why);

        // Same unit: put the vacate hold back (a fresh VOP čl. X period from
        // today — the admin deletes it once the unit is confirmed empty). It
        // skips itself when someone else has booked the unit meanwhile.
        if ($order->storage->id->equals($contract->storage->id)) {
            $this->contractService->holdStorageForVacating($contract, $now);
        }
    }

    /**
     * Only the transferred part, and only what is still unpaid of it: anything
     * the admin added on top (the days between termination and renewal) was
     * never owed under the old contract.
     */
    private function restoreDebt(Order $order, Contract $contract, string $why): void
    {
        $transferred = $order->renewalTransferredDebtInHaler ?? 0;
        if ($transferred <= 0 || !$order->hasUnpaidDebt()) {
            return;
        }

        $paid = $this->allocationRepository->sumForOrderByType($order, AllocationStepType::ONBOARDING_DEBT);
        $restore = min($transferred, max(0, (int) $order->onboardingDebtInHaler - $paid));
        if ($restore <= 0) {
            return;
        }

        $contract->setOutstandingDebt(($contract->outstandingDebtAmount ?? 0) + $restore);

        $this->auditLogger->log(
            entityType: 'contract',
            entityId: $contract->id->toRfc4122(),
            eventType: 'debt_returned_from_renewal',
            payload: [
                'amount' => $restore,
                'renewal_order_id' => $order->id->toRfc4122(),
                'reason' => 'renewal order '.$why,
            ],
            orderId: $contract->order->id,
            userIdContext: $contract->user->id,
        );
    }
}
