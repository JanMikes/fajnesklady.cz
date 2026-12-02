<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Contract;
use App\Entity\ManualPaymentRequest;
use App\Exception\ManualPaymentRequestNotFound;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Symfony\Component\Uid\Uuid;

final class ManualPaymentRequestRepository
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function save(ManualPaymentRequest $request): void
    {
        $this->entityManager->persist($request);
    }

    public function get(Uuid $id): ManualPaymentRequest
    {
        return $this->entityManager->find(ManualPaymentRequest::class, $id)
            ?? throw ManualPaymentRequestNotFound::withId($id);
    }

    public function findByContractAndPeriod(Contract $contract, \DateTimeImmutable $periodStart): ?ManualPaymentRequest
    {
        return $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(ManualPaymentRequest::class, 'r')
            ->where('r.contract = :contract')
            ->andWhere('r.periodStart = :periodStart')
            ->setParameter('contract', $contract)
            ->setParameter('periodStart', $periodStart->setTime(0, 0, 0))
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Every billing-cycle request of a contract, oldest period first — the
     * admin payment overview renders one row per cycle.
     *
     * @return list<ManualPaymentRequest>
     */
    public function findAllByContract(Contract $contract): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(ManualPaymentRequest::class, 'r')
            ->where('r.contract = :contract')
            ->setParameter('contract', $contract)
            ->orderBy('r.periodStart', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Webhook lookup for a MANUAL_RECURRING cycle payment. SELECT ... FOR UPDATE
     * for the same reason as
     * {@see ContractRepository::findByGoPayParentPaymentIdForUpdate()}: two
     * parallel deliveries of one notification would both clear the
     * existsByGoPayPaymentId guard at the top of
     * {@see \App\Command\ProcessPaymentNotificationHandler::__invoke()} and both
     * reach Fakturoid. The duplicate Payment INSERT is caught at flush, but the
     * invoice the loser already created is not undone by the rollback.
     */
    public function findByGoPayPaymentIdForUpdate(string $paymentId): ?ManualPaymentRequest
    {
        return $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(ManualPaymentRequest::class, 'r')
            ->where('r.goPayPaymentId = :paymentId')
            ->setParameter('paymentId', $paymentId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            // The row may already be in the identity map (e.g. the payment
            // return page loads the order before dispatching): without the
            // refresh hint Doctrine waits for the lock and then hands back the
            // STALE in-memory copy, so the loser of the race re-runs the work
            // (2026-11-12: contract.order_id unique violation, FAJNE-SKLADY-N).
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    /**
     * Acquire a row lock for the per-stage idempotency check. Concurrent cron
     * runs serialise on the row; the second caller blocks until the first
     * commits, then sees the already-recorded stage and no-ops. Returns null
     * when the row doesn't exist yet — the caller must then create one, and
     * the unique constraint on (contract_id, period_start) backstops any
     * application-level race between two creators.
     */
    public function lockForUpdate(Contract $contract, \DateTimeImmutable $periodStart): ?ManualPaymentRequest
    {
        return $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(ManualPaymentRequest::class, 'r')
            ->where('r.contract = :contract')
            ->andWhere('r.periodStart = :periodStart')
            ->setParameter('contract', $contract)
            ->setParameter('periodStart', $periodStart->setTime(0, 0, 0))
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            // The row may already be in the identity map (e.g. the payment
            // return page loads the order before dispatching): without the
            // refresh hint Doctrine waits for the lock and then hands back the
            // STALE in-memory copy, so the loser of the race re-runs the work
            // (2026-11-12: contract.order_id unique violation, FAJNE-SKLADY-N).
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    /**
     * Every still-pending request of a contract — cancelled in bulk when the
     * contract is terminated so no stale cycle keeps showing as overdue.
     *
     * @return list<ManualPaymentRequest>
     */
    public function findPendingByContract(Contract $contract): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(ManualPaymentRequest::class, 'r')
            ->where('r.contract = :contract')
            ->andWhere('r.status = :pending')
            ->setParameter('contract', $contract)
            ->setParameter('pending', ManualPaymentRequest::STATUS_PENDING)
            ->getQuery()
            ->getResult();
    }

    public function findUnpaidByContractAndPeriod(Contract $contract, \DateTimeImmutable $periodStart): ?ManualPaymentRequest
    {
        return $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(ManualPaymentRequest::class, 'r')
            ->where('r.contract = :contract')
            ->andWhere('r.periodStart = :periodStart')
            ->andWhere('r.status = :pending')
            ->setParameter('contract', $contract)
            ->setParameter('periodStart', $periodStart->setTime(0, 0, 0))
            ->setParameter('pending', ManualPaymentRequest::STATUS_PENDING)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Pending (not paid, not cancelled, not expired) request whose period
     * spans $now. Used by the view-model to surface a "Zaplatit nyní" link
     * on the customer's order detail / status pages.
     */
    public function findPendingForCurrentCycle(Contract $contract, \DateTimeImmutable $now): ?ManualPaymentRequest
    {
        return $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(ManualPaymentRequest::class, 'r')
            ->where('r.contract = :contract')
            ->andWhere('r.status = :pending')
            ->andWhere('r.periodEnd >= :now')
            ->setParameter('contract', $contract)
            ->setParameter('pending', ManualPaymentRequest::STATUS_PENDING)
            ->setParameter('now', $now)
            ->orderBy('r.periodStart', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The oldest still-unpaid request of the contract, including one whose
     * period has already ended (a past-due cycle under an extended deadline).
     * Used by the admin "Odeslat výzvu k platbě" re-send; the d-stage crons and
     * the order stage keep using findPendingForCurrentCycle().
     */
    public function findOldestPending(Contract $contract): ?ManualPaymentRequest
    {
        return $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(ManualPaymentRequest::class, 'r')
            ->where('r.contract = :contract')
            ->andWhere('r.status = :pending')
            ->setParameter('contract', $contract)
            ->setParameter('pending', ManualPaymentRequest::STATUS_PENDING)
            ->orderBy('r.periodStart', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
