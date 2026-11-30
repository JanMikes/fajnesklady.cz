<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Contract;
use App\Entity\HandoverProtocol;
use App\Entity\Order;
use App\Entity\Place;
use App\Entity\Storage;
use App\Entity\StorageType;
use App\Entity\User;
use App\Enum\BillingMode;
use App\Enum\PaymentMethod;
use App\Exception\ContractNotFound;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Uid\Uuid;

class ContractRepository
{
    /**
     * Predicate identifying contracts that are on a recurring billing track
     * (AUTO via GoPay token or MANUAL via per-cycle e-mail links). Used as a
     * proxy for "owes us money every month" across MRR / active-recurring
     * queries. Excludes ONE_TIME (short rentals) and externally-prepaid
     * contracts that have not yet converted.
     */
    public const array RECURRING_BILLING_MODES = ['auto_recurring', 'manual_recurring'];

    /**
     * Single source of truth for "this contract is overdue". EVERY overdue
     * surface (the /po-splatnosti list, the sidebar badge count, the overdue
     * sum, and the per-user / per-order overdue badges) MUST filter through
     * this so they can never disagree.
     *
     * Overdue = an ACTIVE contract with a billing problem (a failed billing
     * attempt, or a nextBillingDate more than a day in the past) whose
     * admin-granted payment-deadline extension (spec 086,
     * {@see Contract::$paymentGraceUntil}) has lapsed — OR any contract still
     * carrying outstanding debt. The grace guard is what previously drifted:
     * it lived only in the list query, so an extended contract vanished from
     * the list yet was still tallied by the badge ("badge says 2, list shows 1").
     *
     * References both :overdueThreshold and :graceThreshold — bind them via
     * {@see self::setOverdueParameters()}.
     */
    private const string OVERDUE_PREDICATE =
        '(c.terminatedAt IS NULL AND (c.paymentGraceUntil IS NULL OR c.paymentGraceUntil < :graceThreshold) '
        .'AND (c.failedBillingAttempts > 0 OR '
        .'(c.nextBillingDate IS NOT NULL AND c.nextBillingDate < :overdueThreshold) OR '
        // Unscheduled unpaid time: still running past paidThroughDate with no
        // billing anchor at all — nothing will ever bill, remind or terminate
        // it, so it must surface here (2026-11 card cancels wiped anchors).
        // Mirrors Contract::hasUnscheduledUnpaidPeriod().
        // Effective end = the EARLIER of endDate and a pending termination
        // (Contract::getEffectiveEndDate()): paid up to it is paid, not
        // unscheduled.
        .'(c.nextBillingDate IS NULL AND c.paidThroughDate IS NOT NULL AND c.paidThroughDate < c.endDate '
        .'AND (c.terminatesAt IS NULL OR c.paidThroughDate < c.terminatesAt) '
        .'AND c.paidThroughDate < :overdueThreshold '
        .'AND (c.individualMonthlyAmount IS NULL OR c.individualMonthlyAmount <> 0)))) OR '
        .'(c.outstandingDebtAmount IS NOT NULL AND c.outstandingDebtAmount > 0)';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function save(Contract $contract): void
    {
        $this->entityManager->persist($contract);
    }

    public function get(Uuid $id): Contract
    {
        return $this->entityManager->find(Contract::class, $id)
            ?? throw ContractNotFound::withId($id);
    }

    /**
     * SELECT ... FOR UPDATE variant — serialises contract-lifecycle mutations
     * (prolongation vs the termination cron racing at the endDate boundary).
     * Requires an active transaction (the command-bus middleware provides one).
     */
    public function getForUpdate(Uuid $id): Contract
    {
        return $this->entityManager->find(Contract::class, $id, LockMode::PESSIMISTIC_WRITE)
            ?? throw ContractNotFound::withId($id);
    }

    public function findByOrder(Order $order): ?Contract
    {
        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->where('c.order = :order')
            ->setParameter('order', $order)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Contracts for the given order IDs, keyed by `order.id->toRfc4122()`.
     * Lets the admin user-detail grid attach each order's contract financial
     * state in one batch query (Contract is OneToOne → Order).
     *
     * @param Uuid[] $orderIds
     *
     * @return array<string, Contract>
     */
    public function findByOrderIds(array $orderIds): array
    {
        if ([] === $orderIds) {
            return [];
        }

        /** @var Contract[] $contracts */
        $contracts = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->where('c.order IN (:ids)')
            ->setParameter('ids', $orderIds)
            ->getQuery()
            ->getResult();

        $byOrderId = [];
        foreach ($contracts as $contract) {
            $byOrderId[$contract->order->id->toRfc4122()] = $contract;
        }

        return $byOrderId;
    }

    /**
     * @return Contract[]
     */
    public function findByUser(User $user): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->where('c.user = :user')
            ->setParameter('user', $user)
            ->orderBy('c.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return Contract[]
     */
    public function findActiveByUser(User $user, \DateTimeImmutable $now): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->where('c.user = :user')
            ->andWhere('c.terminatedAt IS NULL')
            ->andWhere('c.endDate IS NULL OR c.endDate >= :now')
            ->setParameter('user', $user)
            ->setParameter('now', $now)
            ->orderBy('c.startDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return Contract[]
     */
    public function findByStorage(Storage $storage): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->where('c.storage = :storage')
            ->setParameter('storage', $storage)
            ->orderBy('c.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Find active contracts for a storage (not terminated and not past end date).
     *
     * @return Contract[]
     */
    public function findActiveByStorage(Storage $storage, \DateTimeImmutable $now): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->where('c.storage = :storage')
            ->andWhere('c.terminatedAt IS NULL')
            ->andWhere('c.endDate IS NULL OR c.endDate >= :now')
            ->setParameter('storage', $storage)
            ->setParameter('now', $now)
            ->orderBy('c.startDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Bulk variant of {@see self::findActiveByStorage()} — used by
     * {@see \App\Service\Storage\StorageOccupancyService} to fetch the active
     * contract per storage in one query.
     *
     * @param Storage[] $storages
     *
     * @return Contract[]
     */
    public function findActiveByStorages(array $storages, \DateTimeImmutable $now): array
    {
        if ([] === $storages) {
            return [];
        }

        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->where('c.storage IN (:storages)')
            ->andWhere('c.terminatedAt IS NULL')
            ->andWhere('c.startDate <= :now')
            ->andWhere('c.endDate IS NULL OR c.endDate >= :now')
            ->setParameter('storages', $storages)
            ->setParameter('now', $now)
            ->getQuery()
            ->getResult();
    }

    /**
     * Active (non-terminated) contracts overlapping [$from, $to] for the given
     * storages. Drives the calendar Gantt strip + per-day detail panel, and the
     * availability map (via {@see \App\Service\StorageAvailabilityChecker}).
     *
     * $to is nullable: a null upper bound means the requested window is
     * open-ended (UNLIMITED), so any active contract from $from onward overlaps —
     * mirroring {@see self::findOverlappingByStorage()}'s null-end branch.
     *
     * @param Storage[] $storages
     *
     * @return Contract[]
     */
    public function findOverlappingByStorages(
        array $storages,
        \DateTimeImmutable $from,
        ?\DateTimeImmutable $to,
    ): array {
        if ([] === $storages) {
            return [];
        }

        $qb = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->where('c.storage IN (:storages)')
            ->andWhere('c.terminatedAt IS NULL')
            // Spec 076 availability guarantee: a live-token card contract without a
            // pending termination blocks every future window; everything else blocks
            // only up to its effective end (terminatesAt wins over endDate).
            ->andWhere('(c.billingMode = :autoRecurring AND c.goPayParentPaymentId IS NOT NULL AND c.terminatesAt IS NULL) OR COALESCE(c.terminatesAt, c.endDate) >= :from')
            ->setParameter('storages', $storages)
            ->setParameter('from', $from)
            ->setParameter('autoRecurring', BillingMode::AUTO_RECURRING)
            ->orderBy('c.startDate', 'ASC');

        if (null !== $to) {
            $qb->andWhere('c.startDate <= :to')
                ->setParameter('to', $to);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Earliest future startDate per storage among active or upcoming contracts
     * with startDate strictly greater than $strictlyAfter. Used to compute
     * "next reservation" hints on free storages.
     *
     * MIN() over a DATE_IMMUTABLE column comes back as a Y-m-d string —
     * Doctrine skips its type-conversion pass on SQL aggregates, so we
     * rehydrate in PHP.
     *
     * @param Storage[] $storages
     *
     * @return array<string, \DateTimeImmutable> keyed by Storage->id->toRfc4122()
     */
    public function findNextStartByStorages(array $storages, \DateTimeImmutable $strictlyAfter): array
    {
        if ([] === $storages) {
            return [];
        }

        /** @var array<int, array{storageId: string, nextStart: string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(c.storage) AS storageId, MIN(c.startDate) AS nextStart')
            ->from(Contract::class, 'c')
            ->where('c.storage IN (:storages)')
            ->andWhere('c.terminatedAt IS NULL')
            ->andWhere('c.startDate > :after')
            ->setParameter('storages', $storages)
            ->setParameter('after', $strictlyAfter)
            ->groupBy('c.storage')
            ->getQuery()
            ->getArrayResult();

        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row['storageId']] = new \DateTimeImmutable((string) $row['nextStart']);
        }

        return $result;
    }

    /**
     * Contracts ending within $days where no HandoverProtocol row exists yet —
     * surfaces the gap between contract expiry and the daily protocol-creation
     * cron firing (operator's sanity check).
     *
     * @return Contract[]
     */
    public function findExpiringWithoutProtocol(int $days, \DateTimeImmutable $now): array
    {
        $threshold = $now->modify("+{$days} days");

        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->leftJoin(HandoverProtocol::class, 'hp', 'WITH', 'hp.contract = c')
            ->where('c.endDate IS NOT NULL')
            ->andWhere('c.endDate BETWEEN :now AND :threshold')
            ->andWhere('c.terminatedAt IS NULL')
            ->andWhere('hp.id IS NULL')
            ->setParameter('now', $now)
            ->setParameter('threshold', $threshold)
            ->orderBy('c.endDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function countExpiringWithoutProtocol(int $days, \DateTimeImmutable $now): int
    {
        $threshold = $now->modify("+{$days} days");

        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(c.id)')
            ->from(Contract::class, 'c')
            ->leftJoin(HandoverProtocol::class, 'hp', 'WITH', 'hp.contract = c')
            ->where('c.endDate IS NOT NULL')
            ->andWhere('c.endDate BETWEEN :now AND :threshold')
            ->andWhere('c.terminatedAt IS NULL')
            ->andWhere('hp.id IS NULL')
            ->setParameter('now', $now)
            ->setParameter('threshold', $threshold)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Find contracts expiring within a given number of days.
     *
     * @return Contract[]
     */
    public function findExpiringWithinDays(int $days, \DateTimeImmutable $now): array
    {
        $futureDate = $now->modify("+{$days} days");

        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->where('c.terminatedAt IS NULL')
            ->andWhere('c.endDate IS NOT NULL')
            ->andWhere('c.endDate >= :now')
            ->andWhere('c.endDate <= :futureDate')
            ->setParameter('now', $now)
            ->setParameter('futureDate', $futureDate)
            ->orderBy('c.endDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function countByUser(User $user): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(c.id)')
            ->from(Contract::class, 'c')
            ->where('c.user = :user')
            ->setParameter('user', $user)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Find contracts that overlap with a given period.
     * Only considers active contracts (not terminated and not past end date).
     *
     * @return Contract[]
     */
    public function findOverlappingByStorage(
        Storage $storage,
        \DateTimeImmutable $startDate,
        ?\DateTimeImmutable $endDate,
        ?Contract $excludeContract = null,
    ): array {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->where('c.storage = :storage')
            ->andWhere('c.terminatedAt IS NULL')
            ->setParameter('storage', $storage);

        if (null !== $excludeContract) {
            $qb->andWhere('c.id != :excludeId')
                ->setParameter('excludeId', $excludeContract->id);
        }

        // Spec 076 availability guarantee — mirrors findOverlappingByStorages():
        // live-token card contracts (no pending termination) block open-endedly;
        // everything else blocks up to COALESCE(terminatesAt, endDate).
        $guaranteeOrEffectiveEnd = '(c.billingMode = :autoRecurring AND c.goPayParentPaymentId IS NOT NULL AND c.terminatesAt IS NULL) OR COALESCE(c.terminatesAt, c.endDate) >= :startDate';

        if (null === $endDate) {
            // Requested period is indefinite - any active contract overlaps
            $qb->andWhere($guaranteeOrEffectiveEnd)
                ->setParameter('startDate', $startDate)
                ->setParameter('autoRecurring', BillingMode::AUTO_RECURRING);
        } else {
            // Standard overlap: startA <= endB AND startB <= endA
            $qb->andWhere('c.startDate <= :endDate')
                ->andWhere($guaranteeOrEffectiveEnd)
                ->setParameter('startDate', $startDate)
                ->setParameter('endDate', $endDate)
                ->setParameter('autoRecurring', BillingMode::AUTO_RECURRING);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * @return Contract[]
     */
    public function findAllPaginated(int $page, int $limit): array
    {
        $offset = ($page - 1) * $limit;

        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->orderBy('c.createdAt', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function countTotal(): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(c.id)')
            ->from(Contract::class, 'c')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Find contracts that are due for recurring billing.
     *
     * @return Contract[]
     */
    public function findDueForBilling(\DateTimeImmutable $now): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->where('c.goPayParentPaymentId IS NOT NULL')
            ->andWhere('c.terminatedAt IS NULL')
            ->andWhere('c.nextBillingDate IS NOT NULL')
            ->andWhere('c.nextBillingDate <= :now')
            ->andWhere('c.failedBillingAttempts = 0')
            ->andWhere('c.endDate IS NULL OR c.endDate >= :now')
            ->andWhere('c.terminatesAt IS NULL OR c.terminatesAt >= :now')
            // Spec 086: an active admin extension pauses auto-charging until it lapses.
            ->andWhere('c.paymentGraceUntil IS NULL OR c.paymentGraceUntil < :graceThreshold')
            ->setParameter('now', $now)
            ->setParameter('graceThreshold', $now->setTime(0, 0, 0))
            ->getQuery()
            ->getResult();
    }

    /**
     * Find recurring contracts that need a 7-business-day advance notice
     * because ≥6 months have elapsed since the last successful charge
     * (Podmínky opakovaných plateb čl. V).
     *
     * Window: nextBillingDate is 8–10 calendar days away (covers 7 working
     * days with margin even in a week with one Czech public holiday). Skip
     * contracts that already received an advance notice in the last 90 days
     * — that's the idempotency guard against the daily cron.
     *
     * @return Contract[]
     */
    public function findRequiringAdvanceNotice(\DateTimeImmutable $now): array
    {
        $windowStart = $now->modify('+8 days');
        $windowEnd = $now->modify('+10 days');
        // Measured at the charge (end of the 8–10 day window), not today: a gap
        // of 6 months + a few days must still trigger the notice (Podmínky čl. V).
        $sixMonthsAgo = $windowEnd->modify('-6 months');
        $idempotencyCutoff = $now->modify('-90 days');

        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->join('c.order', 'o')
            ->where('c.goPayParentPaymentId IS NOT NULL')
            ->andWhere('c.terminatedAt IS NULL')
            ->andWhere('c.nextBillingDate IS NOT NULL')
            ->andWhere('c.nextBillingDate >= :windowStart')
            ->andWhere('c.nextBillingDate <= :windowEnd')
            // The card order's first payment leaves lastBilledAt null; with
            // two-walk billing an order paid months ahead can reach its first
            // recurring charge > 6 months later (Podmínky čl. V) — count from
            // the first payment then.
            ->andWhere('COALESCE(c.lastBilledAt, o.paidAt) IS NOT NULL')
            ->andWhere('COALESCE(c.lastBilledAt, o.paidAt) <= :sixMonthsAgo')
            ->andWhere('c.lastAdvanceNoticeSentAt IS NULL OR c.lastAdvanceNoticeSentAt <= :idempotencyCutoff')
            ->setParameter('windowStart', $windowStart)
            ->setParameter('windowEnd', $windowEnd)
            ->setParameter('sixMonthsAgo', $sixMonthsAgo)
            ->setParameter('idempotencyCutoff', $idempotencyCutoff)
            ->getQuery()
            ->getResult();
    }

    /**
     * Find contracts that need retry after failed billing (3 days later).
     *
     * @return Contract[]
     */
    /**
     * Find contracts needing retry: attempt 1 after 3 days, attempt 2 after 7 days.
     *
     * @return Contract[]
     */
    public function findNeedingRetry(\DateTimeImmutable $now): array
    {
        $retryAfter3Days = $now->modify('-3 days');
        // VOP XI: final retry at day 7 (not day 10). Day 3 + 4 more = day 7.
        $retryAfter4Days = $now->modify('-4 days');

        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->where('c.goPayParentPaymentId IS NOT NULL')
            ->andWhere('c.terminatedAt IS NULL')
            ->andWhere('c.lastBillingFailedAt IS NOT NULL')
            ->andWhere(
                '(c.failedBillingAttempts = 1 AND c.lastBillingFailedAt <= :retryAfter3Days) OR '
                .'(c.failedBillingAttempts = 2 AND c.lastBillingFailedAt <= :retryAfter4Days)'
            )
            // Spec 086: an active admin extension pauses retries until it lapses.
            ->andWhere('c.paymentGraceUntil IS NULL OR c.paymentGraceUntil < :graceThreshold')
            ->setParameter('retryAfter3Days', $retryAfter3Days)
            ->setParameter('retryAfter4Days', $retryAfter4Days)
            ->setParameter('graceThreshold', $now->setTime(0, 0, 0))
            ->getQuery()
            ->getResult();
    }

    /**
     * Find contracts due for termination:
     * - Pending termination notice due (terminatesAt <= now)
     * - ONE_TIME contracts past endDate with no unpaid upfront tranche
     *   (spec 078 tranches: a live anchor means an outstanding tranche —
     *   grace, then the overdue sweep)
     * - AUTO_RECURRING past endDate, fully settled (no retries / in-flight charge)
     *   — spec 076: the token no longer keeps a contract alive past its end;
     *   ContractService::terminateContract() voids it during termination
     * - MANUAL_RECURRING past endDate with no pending billing and no retries
     *
     * Contracts mid-retry (failedBillingAttempts > 0) keep being retried by
     * app:retry-failed-payments; payment-default termination is owned by
     * app:terminate-overdue-contracts (spec 078).
     *
     * @return Contract[]
     */
    public function findDueForTermination(\DateTimeImmutable $now): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->where('c.terminatedAt IS NULL')
            ->andWhere(
                '(c.terminatesAt IS NOT NULL AND c.terminatesAt <= :now) OR '
                // Spec 078 tranches: an upfront contract with an unpaid tranche
                // (anchor set / overdue chase running) stays in billing grace —
                // payment-default termination is owned by the overdue sweep.
                .'(c.endDate <= :now AND c.billingMode = :oneTime AND c.nextBillingDate IS NULL AND c.failedBillingAttempts = 0) OR '
                .'(c.endDate <= :now AND c.billingMode = :autoRecurring AND c.failedBillingAttempts = 0 AND c.pendingRecurringPaymentId IS NULL AND c.nextBillingDate IS NULL) OR '
                .'(c.endDate <= :now AND c.billingMode = :manualRecurring AND c.nextBillingDate IS NULL AND c.failedBillingAttempts = 0)'
            )
            ->setParameter('now', $now)
            ->setParameter('oneTime', BillingMode::ONE_TIME->value)
            ->setParameter('autoRecurring', BillingMode::AUTO_RECURRING->value)
            ->setParameter('manualRecurring', BillingMode::MANUAL_RECURRING->value)
            ->getQuery()
            ->getResult();
    }

    /**
     * Contracts in arrears long enough for VOP čl. XI no-notice termination:
     * payment was due (nextBillingDate) and has not been received for the
     * platform-configured number of days. Covers AUTO (failed charges),
     * MANUAL (unpaid cycle), and externally-prepaid (lapsed paidThroughDate)
     * alike — nextBillingDate only advances when a payment is recorded.
     * ONE_TIME contracts (nextBillingDate NULL) never match.
     *
     * Free contracts are filtered in PHP by the caller (mirrors OverdueChecker,
     * keeps the "free" definition in one place: {@see Contract::isFree()}).
     *
     * @return Contract[]
     */
    public function findOverdueForTermination(\DateTimeImmutable $overdueSince): array
    {
        return $this->entityManager->createQueryBuilder()
            // Same fetch-joins as findWithPaymentIssues() so the debt calc +
            // audit log + emails don't lazy-load per row (N+1).
            ->select('c', 'u', 's', 'st', 'p', 'o')
            ->from(Contract::class, 'c')
            ->leftJoin('c.user', 'u')
            ->leftJoin('c.storage', 's')
            ->leftJoin('s.storageType', 'st')
            ->leftJoin('s.place', 'p')
            ->leftJoin('c.order', 'o')
            ->where('c.terminatedAt IS NULL')
            ->andWhere('c.nextBillingDate IS NOT NULL')
            // Spec 086: an admin extension (paymentGraceUntil) re-anchors the
            // termination countdown to the extended date — measure overdue
            // against it, not the raw billing anchor.
            // Candidate superset: the caller re-checks under lock with
            // Contract::terminationCountdownAnchor(), which also waits until an
            // already-paid period ends (due date precedes the period).
            ->andWhere('COALESCE(c.paymentGraceUntil, c.nextBillingDate) < :overdueSince')
            ->setParameter('overdueSince', $overdueSince)
            ->orderBy('c.nextBillingDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Find contracts with payment issues for admin dashboard.
     *
     * @return Contract[]
     */
    public function findWithPaymentIssues(\DateTimeImmutable $now): array
    {
        $qb = $this->entityManager->createQueryBuilder()
            // Fetch-join the to-one relations the overdue views + dashboard
            // tiles + export all traverse (user, storage→type/place, order) so
            // rendering them doesn't fire a lazy query per contract (N+1).
            ->select('c', 'u', 's', 'st', 'p', 'o')
            ->from(Contract::class, 'c')
            ->leftJoin('c.user', 'u')
            ->leftJoin('c.storage', 's')
            ->leftJoin('s.storageType', 'st')
            ->leftJoin('s.place', 'p')
            ->leftJoin('c.order', 'o')
            ->where(self::OVERDUE_PREDICATE)
            ->orderBy('c.outstandingDebtAmount', 'DESC')
            ->addOrderBy('c.failedBillingAttempts', 'DESC');
        $this->setOverdueParameters($qb, $now);

        return $qb->getQuery()->getResult();
    }

    /**
     * Binds the two named parameters referenced by {@see self::OVERDUE_PREDICATE}.
     *
     * `overdueThreshold` = now minus a day (a bill is only "overdue" once it is
     * more than a day late). `graceThreshold` = today at midnight, so a
     * day-precision `paymentGraceUntil` still in effect today suppresses the row.
     */
    private function setOverdueParameters(QueryBuilder $qb, \DateTimeImmutable $now): void
    {
        $qb->setParameter('overdueThreshold', $now->modify('-1 day'))
            ->setParameter('graceThreshold', $now->setTime(0, 0, 0));
    }

    /**
     * Find all contracts with outstanding debt (terminated due to payment failure).
     *
     * @return Contract[]
     */
    public function findWithOutstandingDebt(): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->where('c.outstandingDebtAmount IS NOT NULL')
            ->andWhere('c.outstandingDebtAmount > 0')
            ->orderBy('c.terminatedAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Sum total outstanding debt across all contracts.
     */
    public function sumOutstandingDebt(): int
    {
        $result = $this->entityManager->createQueryBuilder()
            ->select('SUM(c.outstandingDebtAmount)')
            ->from(Contract::class, 'c')
            ->where('c.outstandingDebtAmount IS NOT NULL')
            ->andWhere('c.outstandingDebtAmount > 0')
            ->getQuery()
            ->getSingleScalarResult();

        return (int) ($result ?? 0);
    }

    /**
     * Count contracts with outstanding debt.
     */
    public function countWithOutstandingDebt(): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(c.id)')
            ->from(Contract::class, 'c')
            ->where('c.outstandingDebtAmount IS NOT NULL')
            ->andWhere('c.outstandingDebtAmount > 0')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countOverdueContracts(\DateTimeImmutable $now): int
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('COUNT(c.id)')
            ->from(Contract::class, 'c')
            ->where(self::OVERDUE_PREDICATE)
            // Free contracts (individualMonthlyAmount = 0) skip charging entirely — a "0 Kč overdue"
            // entry would be meaningless. Mirrors OverdueChecker::findOverdueViews()'s isFree() filter.
            ->andWhere('c.individualMonthlyAmount IS NULL OR c.individualMonthlyAmount > 0');
        $this->setOverdueParameters($qb, $now);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    public function sumOverdueAmount(\DateTimeImmutable $now): int
    {
        // SUM = outstandingDebt for terminated, else order.firstPaymentPrice (one unpaid month).
        $qb = $this->entityManager->createQueryBuilder()
            ->select(
                'SUM(CASE WHEN c.terminatedAt IS NOT NULL AND c.outstandingDebtAmount > 0 '
                .'THEN c.outstandingDebtAmount ELSE o.firstPaymentPrice END)'
            )
            ->from(Contract::class, 'c')
            ->join('c.order', 'o')
            ->where(self::OVERDUE_PREDICATE)
            // Free contracts (individualMonthlyAmount = 0) skip charging — exclude them so the
            // sum stays consistent with countOverdueContracts() and OverdueChecker::summarise().
            ->andWhere('c.individualMonthlyAmount IS NULL OR c.individualMonthlyAmount > 0');
        $this->setOverdueParameters($qb, $now);
        $result = $qb->getQuery()->getSingleScalarResult();

        return (int) ($result ?? 0);
    }

    /**
     * Returns RFC-4122 user UUID strings of users who have ≥1 overdue contract.
     *
     * @param Uuid[]|null $restrictToUserIds when non-null, the result is the
     *                                       intersection of overdue users and
     *                                       this list — used by paginated lists
     *                                       to badge only the visible page's users
     *
     * @return string[]
     */
    public function findOverdueUserIds(\DateTimeImmutable $now, ?array $restrictToUserIds = null): array
    {
        if (null !== $restrictToUserIds && [] === $restrictToUserIds) {
            return [];
        }

        $qb = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT IDENTITY(c.user) AS userId')
            ->from(Contract::class, 'c')
            ->where(self::OVERDUE_PREDICATE);
        $this->setOverdueParameters($qb, $now);

        if (null !== $restrictToUserIds) {
            $qb->andWhere('c.user IN (:ids)')->setParameter('ids', $restrictToUserIds);
        }

        /** @var array<int, array{userId: string}> $rows */
        $rows = $qb->getQuery()->getArrayResult();

        return array_map(static fn (array $r): string => (string) $r['userId'], $rows);
    }

    /**
     * RFC-4122 contract UUID strings of contracts that are currently overdue,
     * restricted to the contracts belonging to the given order IDs. Mirrors the
     * WHERE logic of {@see self::findOverdueUserIds()} but keys on the contract
     * itself — lets a paginated order grid badge only the visible page's orders
     * (Contract is OneToOne → Order) without recomputing the full overdue set.
     *
     * @param Uuid[] $orderIds
     *
     * @return list<string>
     */
    public function findOverdueContractIds(\DateTimeImmutable $now, array $orderIds): array
    {
        if ([] === $orderIds) {
            return [];
        }

        $qb = $this->entityManager->createQueryBuilder()
            ->select('c.id AS contractId')
            ->from(Contract::class, 'c')
            ->where(self::OVERDUE_PREDICATE)
            ->andWhere('c.order IN (:orderIds)')
            ->setParameter('orderIds', $orderIds);
        $this->setOverdueParameters($qb, $now);

        /** @var array<int, array{contractId: string}> $rows */
        $rows = $qb->getQuery()->getArrayResult();

        return array_values(array_map(static fn (array $r): string => (string) $r['contractId'], $rows));
    }

    /**
     * Aggregate per-user contract stats keyed by RFC-4122 user UUID string.
     *
     * Stats per user:
     *  - totalCount  — every contract ever (including terminated and expired)
     *  - activeCount — non-terminated contracts whose endDate is null or future
     *  - mrrInHaler  — sum of Order.firstPaymentPrice across active "recurring shape" contracts
     *                  with MONTHLY frequency ("recurring shape" = endDate IS NULL OR
     *                  (endDate - startDate) >= 28 days, matching PriceCalculator::WEEKLY_THRESHOLD_DAYS).
     *                  Yearly contracts are intentionally excluded — their first_payment_price
     *                  is the yearly amount and would inflate MRR by 12×.
     *  - yrrInHaler  — sum of Order.firstPaymentPrice across active YEARLY contracts
     *                  (spec 045). Tracked separately so the operator can see
     *                  yearly cash collection alongside the monthly run-rate.
     *
     * Users with no contracts are absent from the result; callers default to zeros.
     *
     * @param Uuid[] $userIds
     *
     * @return array<string, array{activeCount: int, totalCount: int, mrrInHaler: int, yrrInHaler: int}>
     */
    public function loadCustomerStatsByUserIds(array $userIds, \DateTimeImmutable $now): array
    {
        if ([] === $userIds) {
            return [];
        }

        $idStrings = array_map(static fn (Uuid $id): string => (string) $id, $userIds);

        // COALESCE so per-customer overrides (contract.individual_monthly_amount, spec 025)
        // win over the order's locked-in monthly. Free contracts (override = 0) contribute 0
        // to the MRR sum by construction.
        //
        // MRR predicate gains `payment_frequency != 'yearly'` (spec 045) so yearly
        // contracts don't leak their annual amount into the monthly run-rate.
        // YRR is its own column, summing yearly first_payment_price across the
        // same "active recurring shape" window.
        $rows = $this->entityManager->getConnection()->executeQuery(
            <<<'SQL'
                SELECT
                    c.user_id::text AS user_id,
                    COUNT(*) AS total_count,
                    COUNT(*) FILTER (
                        WHERE c.terminated_at IS NULL
                          AND (c.end_date IS NULL OR c.end_date >= :now)
                    ) AS active_count,
                    COALESCE(SUM(COALESCE(c.individual_monthly_amount, o.total_price)) FILTER (
                        WHERE c.terminated_at IS NULL
                          AND (c.end_date IS NULL OR c.end_date >= :now)
                          AND (c.end_date IS NULL OR (c.end_date - c.start_date) >= 28)
                          AND c.payment_frequency != 'yearly'
                    ), 0) AS mrr,
                    COALESCE(SUM(o.total_price) FILTER (
                        WHERE c.terminated_at IS NULL
                          AND (c.end_date IS NULL OR c.end_date >= :now)
                          AND c.payment_frequency = 'yearly'
                    ), 0) AS yrr
                FROM contract c
                INNER JOIN orders o ON o.id = c.order_id
                WHERE c.user_id IN (:userIds)
                GROUP BY c.user_id
                SQL,
            ['now' => $now, 'userIds' => $idStrings],
            [
                'now' => \Doctrine\DBAL\Types\Types::DATETIME_IMMUTABLE,
                'userIds' => \Doctrine\DBAL\ArrayParameterType::STRING,
            ]
        )->fetchAllAssociative();

        $stats = [];
        foreach ($rows as $row) {
            $stats[(string) $row['user_id']] = [
                'activeCount' => (int) $row['active_count'],
                'totalCount' => (int) $row['total_count'],
                'mrrInHaler' => (int) $row['mrr'],
                'yrrInHaler' => (int) $row['yrr'],
            ];
        }

        return $stats;
    }

    /**
     * RFC-4122 user UUID strings of users with ≥1 active (non-terminated, not-yet-expired)
     * contract. Returns the zero-UUID sentinel when no users qualify — empty arrays
     * in `IN (:ids)` blow up at the DBAL layer (mirrors UserRepository::overdueUserIdsSubquery).
     *
     * @return string[]
     */
    public function findActiveContractUserIdsSubquery(\DateTimeImmutable $now): array
    {
        /** @var array<int, array{userId: string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT IDENTITY(c.user) AS userId')
            ->from(Contract::class, 'c')
            ->where('c.terminatedAt IS NULL')
            ->andWhere('c.endDate IS NULL OR c.endDate >= :now')
            ->setParameter('now', $now)
            ->getQuery()
            ->getArrayResult();

        if ([] === $rows) {
            return ['00000000-0000-0000-0000-000000000000'];
        }

        return array_map(static fn (array $r): string => (string) $r['userId'], $rows);
    }

    /**
     * Externally-prepaid contracts whose paidThroughDate falls within
     * [$rangeStart, $rangeEnd] and which have NOT yet established a GoPay token.
     * Idempotency: skip contracts whose lastAdvanceNoticeSentAt is at or after
     * $rangeStart so a once-per-day cron does not double-send.
     *
     * @return Contract[]
     */
    public function findExternalPrepaymentsEndingInRange(
        \DateTimeImmutable $rangeStart,
        \DateTimeImmutable $rangeEnd,
    ): array {
        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->join('c.order', 'ext_o')
            ->where('c.paidThroughDate IS NOT NULL')
            ->andWhere('c.goPayParentPaymentId IS NULL')
            // A card-started contract whose card was cancelled is not an
            // external prepayment — it must never get "nastavte automatickou
            // platbu" (2026-11-12 sent it to a tenant who had just cancelled).
            ->andWhere('ext_o.paidVia IS NULL OR ext_o.paidVia <> :cardPaid')
            ->setParameter('cardPaid', PaymentMethod::GOPAY)
            ->andWhere('c.terminatedAt IS NULL')
            ->andWhere('c.paidThroughDate BETWEEN :rangeStart AND :rangeEnd')
            ->andWhere('c.lastAdvanceNoticeSentAt IS NULL OR c.lastAdvanceNoticeSentAt < :rangeStart')
            // MANUAL_RECURRING contracts get their own per-cycle payment-request
            // e-mails (spec 036). Sending the "set up auto" notice in parallel
            // would confuse the customer. Upfront ONE_TIME contracts (spec 078
            // tranches) also carry paidThroughDate but are not externally
            // prepaid — exclude them the same way.
            ->andWhere('c.billingMode NOT IN (:nonExternalModes)')
            ->setParameter('rangeStart', $rangeStart)
            ->setParameter('rangeEnd', $rangeEnd)
            ->setParameter('nonExternalModes', [BillingMode::MANUAL_RECURRING->value, BillingMode::ONE_TIME->value])
            ->getQuery()
            ->getResult();
    }

    /**
     * Externally-prepaid contracts whose paidThroughDate lands in the next
     * $days. Used by the admin Operations hub — unlike
     * findExternalPrepaymentsEndingInRange this does not respect cron
     * idempotency (already-noticed contracts still appear in the hub).
     *
     * @return Contract[]
     */
    public function findExternalPrepaymentEndingWithinDays(int $days, \DateTimeImmutable $now): array
    {
        $threshold = $now->modify("+{$days} days");

        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->join('c.order', 'ext_o')
            ->where('c.paidThroughDate IS NOT NULL')
            ->andWhere('c.goPayParentPaymentId IS NULL')
            // A card-started contract whose card was cancelled is not an
            // external prepayment — it must never get "nastavte automatickou
            // platbu" (2026-11-12 sent it to a tenant who had just cancelled).
            ->andWhere('ext_o.paidVia IS NULL OR ext_o.paidVia <> :cardPaid')
            ->setParameter('cardPaid', PaymentMethod::GOPAY)
            ->andWhere('c.terminatedAt IS NULL')
            ->andWhere('c.paidThroughDate BETWEEN :now AND :threshold')
            // Manual-track + upfront-tranche contracts are not externally prepaid.
            ->andWhere('c.billingMode NOT IN (:nonExternalModes)')
            ->setParameter('now', $now)
            ->setParameter('threshold', $threshold)
            ->setParameter('nonExternalModes', [BillingMode::MANUAL_RECURRING->value, BillingMode::ONE_TIME->value])
            ->orderBy('c.paidThroughDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function countExternalPrepaymentEndingWithinDays(int $days, \DateTimeImmutable $now): int
    {
        $threshold = $now->modify("+{$days} days");

        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(c.id)')
            ->from(Contract::class, 'c')
            ->join('c.order', 'ext_o')
            ->where('c.paidThroughDate IS NOT NULL')
            ->andWhere('c.goPayParentPaymentId IS NULL')
            // A card-started contract whose card was cancelled is not an
            // external prepayment — it must never get "nastavte automatickou
            // platbu" (2026-11-12 sent it to a tenant who had just cancelled).
            ->andWhere('ext_o.paidVia IS NULL OR ext_o.paidVia <> :cardPaid')
            ->setParameter('cardPaid', PaymentMethod::GOPAY)
            ->andWhere('c.terminatedAt IS NULL')
            ->andWhere('c.paidThroughDate BETWEEN :now AND :threshold')
            // Manual-track + upfront-tranche contracts are not externally prepaid.
            ->andWhere('c.billingMode NOT IN (:nonExternalModes)')
            ->setParameter('now', $now)
            ->setParameter('threshold', $threshold)
            ->setParameter('nonExternalModes', [BillingMode::MANUAL_RECURRING->value, BillingMode::ONE_TIME->value])
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Wide pre-filter for the manual-billing cron. The per-Order schedule
     * snapshot decides the exact stage day in PHP, so this query is just a
     * coarse "any chance of a reminder today" gate over a ±90-day window
     * (matches PlaceFormData's range constraint).
     *
     * @return Contract[]
     */
    public function findManualBillingCandidates(\DateTimeImmutable $now): array
    {
        $windowStart = $now->modify('-90 days');
        $windowEnd = $now->modify('+90 days');

        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            // Spec 078 tranches: upfront (ONE_TIME) contracts longer than
            // 12 months keep a billing anchor for their outstanding yearly
            // tranches and are requested/chased by the same machinery. The
            // nextBillingDate IS NOT NULL predicate keeps fully-paid and
            // ≤ 12-month upfront contracts out.
            ->where('c.billingMode IN (:manualTrackModes)')
            ->andWhere('c.terminatedAt IS NULL')
            ->andWhere('c.nextBillingDate IS NOT NULL')
            ->andWhere('c.endDate IS NULL OR c.endDate >= :now')
            ->andWhere('c.terminatesAt IS NULL OR c.terminatesAt >= :now')
            ->andWhere('c.nextBillingDate BETWEEN :windowStart AND :windowEnd')
            ->setParameter('manualTrackModes', [BillingMode::MANUAL_RECURRING->value, BillingMode::ONE_TIME->value])
            ->setParameter('now', $now)
            ->setParameter('windowStart', $windowStart)
            ->setParameter('windowEnd', $windowEnd)
            ->getQuery()
            ->getResult();
    }

    /**
     * Webhook lookup for a recurring charge. SELECT ... FOR UPDATE mirrors the
     * card-setup branch below, but guards a different collision: the recurring
     * CRON finalises the very same GoPay payment from its own process and its
     * own transaction. GoPay routinely delivers the notification while
     * {@see \App\Command\ChargeRecurringPaymentHandler} is still polling, so
     * without this lock both sides issue a Fakturoid invoice and both insert a
     * Payment — the loser rolls back on uniq_payment_gopay_payment_id, but the
     * invoice it already created in Fakturoid survives the rollback (external
     * HTTP is not transactional). Locking the contract row serialises the two:
     * whoever wins finalises, the loser sees the Payment row and bails BEFORE
     * touching Fakturoid.
     */
    public function findByGoPayParentPaymentIdForUpdate(string $parentPaymentId): ?Contract
    {
        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->where('c.goPayParentPaymentId = :paymentId')
            ->setParameter('paymentId', $parentPaymentId)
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
     * Take the same PESSIMISTIC_WRITE row lock on an already-loaded contract.
     * The cron side of the race above holds a Contract entity rather than a
     * payment ID, so it locks late — right before it re-checks whether the
     * webhook beat it to the finalisation.
     */
    public function lockForUpdate(Contract $contract): void
    {
        $this->entityManager->lock($contract, LockMode::PESSIMISTIC_WRITE);
    }

    /**
     * Webhook lookup for the spec-077 bank→card switch setup payment.
     * SELECT ... FOR UPDATE mirrors the order first-payment branch: duplicate
     * webhook deliveries serialise on the row instead of double-completing.
     */
    public function findByPendingCardSetupPaymentIdForUpdate(string $paymentId): ?Contract
    {
        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->where('c.pendingCardSetupPaymentId = :paymentId')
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
     * Find LIMITED contracts for a storage type that end after $now and no later than $endsBy.
     * LIMITED contracts have an end date (unlimited contracts have NULL end date).
     *
     * @return Contract[]
     */
    public function findLimitedByStorageTypeEndingBetween(StorageType $storageType, \DateTimeImmutable $now, \DateTimeImmutable $endsBy): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->join('c.storage', 's')
            ->where('s.storageType = :storageType')
            ->andWhere('c.terminatedAt IS NULL')
            ->andWhere('c.endDate IS NOT NULL')
            ->andWhere('c.endDate > :now')
            ->andWhere('c.endDate <= :endsBy')
            ->setParameter('storageType', $storageType)
            ->setParameter('now', $now)
            ->setParameter('endsBy', $endsBy)
            ->orderBy('c.endDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Find contracts with active recurring payments for a landlord's storages.
     *
     * @return Contract[]
     */
    public function findWithActiveRecurringByLandlord(User $landlord): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->join('c.storage', 's')
            ->where('s.owner = :landlord')
            ->andWhere('c.billingMode IN (:recurringModes)')
            ->andWhere('c.terminatedAt IS NULL')
            ->setParameter('landlord', $landlord)
            ->setParameter('recurringModes', self::RECURRING_BILLING_MODES)
            ->orderBy('c.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Sum expected recurring revenue for a landlord (active recurring contracts only).
     *
     * Includes both AUTO and MANUAL recurring tracks (spec 036) so landlord MRR
     * reflects all on-going monthly revenue. Externally-prepaid-not-yet-converted
     * contracts remain excluded because their billingMode is left at the default
     * AUTO but they have no GoPay token — wait, the migration backfills them as
     * recurring too. The semantic gate is now "billing mode = recurring track",
     * irrespective of whether a token has been established.
     */
    public function sumExpectedRecurringByLandlord(User $landlord): int
    {
        // Use COALESCE so per-customer overrides (Contract.individualMonthlyAmount, spec 025)
        // win over Order.firstPaymentPrice. Free contracts (override = 0) contribute 0
        // to the sum by construction.
        $result = $this->entityManager->createQueryBuilder()
            ->select('SUM(COALESCE(c.individualMonthlyAmount, o.firstPaymentPrice))')
            ->from(Contract::class, 'c')
            ->join('c.storage', 's')
            ->join('c.order', 'o')
            ->where('s.owner = :landlord')
            ->andWhere('c.billingMode IN (:recurringModes)')
            ->andWhere('c.terminatedAt IS NULL')
            ->setParameter('landlord', $landlord)
            ->setParameter('recurringModes', self::RECURRING_BILLING_MODES)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) ($result ?? 0);
    }

    /**
     * Sum expected recurring revenue across all landlords.
     */
    public function sumExpectedRecurringAll(): int
    {
        // Use COALESCE so per-customer overrides (Contract.individualMonthlyAmount, spec 025)
        // win over Order.firstPaymentPrice. Free contracts (override = 0) contribute 0
        // to the sum by construction.
        $result = $this->entityManager->createQueryBuilder()
            ->select('SUM(COALESCE(c.individualMonthlyAmount, o.firstPaymentPrice))')
            ->from(Contract::class, 'c')
            ->join('c.order', 'o')
            ->where('c.billingMode IN (:recurringModes)')
            ->andWhere('c.terminatedAt IS NULL')
            ->setParameter('recurringModes', self::RECURRING_BILLING_MODES)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) ($result ?? 0);
    }

    /**
     * Count contracts with active recurring payments for a landlord.
     */
    public function countActiveRecurringByLandlord(User $landlord): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(c.id)')
            ->from(Contract::class, 'c')
            ->join('c.storage', 's')
            ->where('s.owner = :landlord')
            ->andWhere('c.billingMode IN (:recurringModes)')
            ->andWhere('c.terminatedAt IS NULL')
            ->setParameter('landlord', $landlord)
            ->setParameter('recurringModes', self::RECURRING_BILLING_MODES)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Count all contracts with active recurring payments.
     */
    public function countActiveRecurringAll(): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(c.id)')
            ->from(Contract::class, 'c')
            ->where('c.billingMode IN (:recurringModes)')
            ->andWhere('c.terminatedAt IS NULL')
            ->setParameter('recurringModes', self::RECURRING_BILLING_MODES)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Aggregate per-place contract stats keyed by RFC-4122 place UUID string.
     *
     * Mirrors {@see self::countActiveRecurringAtPlace()} +
     * {@see self::sumExpectedRecurringAtPlace()} (admin scope, no owner
     * filter) so the admin places export can pull both numbers in a single
     * DBAL query instead of paying 2 queries per row.
     *
     * Places without active recurring contracts are absent from the result;
     * callers default to zeros.
     *
     * @param Uuid[] $placeIds
     *
     * @return array<string, array{activeRecurring: int, expectedMrrInHaler: int, expectedYrrInHaler: int}>
     */
    public function loadContractStatsByPlaceIds(array $placeIds): array
    {
        if ([] === $placeIds) {
            return [];
        }

        $idStrings = array_map(static fn (Uuid $id): string => (string) $id, $placeIds);

        // COALESCE so per-customer overrides (Contract.individualMonthlyAmount, spec 025)
        // win over Order.firstPaymentPrice — same rule as sumExpectedRecurringAtPlace.
        //
        // MRR excludes YEARLY (yearly first_payment_price is annual amount and
        // would inflate by 12×). YRR sums yearly contracts separately so place
        // dashboards can show "monthly run-rate" + "yearly cash" side by side.
        $rows = $this->entityManager->getConnection()->executeQuery(
            <<<'SQL'
                SELECT
                    s.place_id::text AS place_id,
                    COUNT(*) AS active_recurring,
                    COALESCE(SUM(COALESCE(c.individual_monthly_amount, o.total_price)) FILTER (
                        WHERE c.payment_frequency != 'yearly'
                    ), 0) AS expected_mrr,
                    COALESCE(SUM(o.total_price) FILTER (
                        WHERE c.payment_frequency = 'yearly'
                    ), 0) AS expected_yrr
                FROM contract c
                INNER JOIN storage s ON s.id = c.storage_id
                INNER JOIN orders o ON o.id = c.order_id
                WHERE s.place_id IN (:placeIds)
                  AND c.billing_mode IN (:recurringModes)
                  AND c.terminated_at IS NULL
                GROUP BY s.place_id
                SQL,
            ['placeIds' => $idStrings, 'recurringModes' => self::RECURRING_BILLING_MODES],
            [
                'placeIds' => \Doctrine\DBAL\ArrayParameterType::STRING,
                'recurringModes' => \Doctrine\DBAL\ArrayParameterType::STRING,
            ]
        )->fetchAllAssociative();

        $stats = [];
        foreach ($rows as $row) {
            $stats[(string) $row['place_id']] = [
                'activeRecurring' => (int) $row['active_recurring'],
                'expectedMrrInHaler' => (int) $row['expected_mrr'],
                'expectedYrrInHaler' => (int) $row['expected_yrr'],
            ];
        }

        return $stats;
    }

    public function countActiveRecurringAtPlace(Place $place, ?User $owner): int
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('COUNT(c.id)')
            ->from(Contract::class, 'c')
            ->join('c.storage', 's')
            ->where('s.place = :place')
            ->andWhere('c.billingMode IN (:recurringModes)')
            ->andWhere('c.terminatedAt IS NULL')
            ->setParameter('place', $place)
            ->setParameter('recurringModes', self::RECURRING_BILLING_MODES);

        if (null !== $owner) {
            $qb->andWhere('s.owner = :owner')->setParameter('owner', $owner);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Count all active contracts at a place — non-terminated and either open-ended
     * or with endDate still in the future. Unlike {@see self::countActiveRecurringAtPlace()},
     * this does NOT filter by GoPay token, so fixed-term and externally-prepaid /
     * manually-onboarded contracts are included as well.
     */
    public function countActiveContractsAtPlace(Place $place, ?User $owner, \DateTimeImmutable $now): int
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('COUNT(c.id)')
            ->from(Contract::class, 'c')
            ->join('c.storage', 's')
            ->where('s.place = :place')
            ->andWhere('c.terminatedAt IS NULL')
            ->andWhere('c.endDate IS NULL OR c.endDate > :now')
            ->setParameter('place', $place)
            ->setParameter('now', $now);

        if (null !== $owner) {
            $qb->andWhere('s.owner = :owner')->setParameter('owner', $owner);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    public function sumExpectedRecurringAtPlace(Place $place, ?User $owner): int
    {
        // Use COALESCE so per-customer overrides (Contract.individualMonthlyAmount, spec 025)
        // win over Order.firstPaymentPrice. Free contracts (override = 0) contribute 0
        // to the sum by construction.
        //
        // Yearly contracts are excluded from MRR (spec 045) — their firstPaymentPrice
        // is annual. See {@see self::sumExpectedYearlyAtPlace()} for the YRR pair.
        $qb = $this->entityManager->createQueryBuilder()
            ->select('SUM(COALESCE(c.individualMonthlyAmount, o.firstPaymentPrice))')
            ->from(Contract::class, 'c')
            ->join('c.storage', 's')
            ->join('c.order', 'o')
            ->where('s.place = :place')
            ->andWhere('c.billingMode IN (:recurringModes)')
            ->andWhere('c.terminatedAt IS NULL')
            ->andWhere("c.paymentFrequency != 'yearly'")
            ->setParameter('place', $place)
            ->setParameter('recurringModes', self::RECURRING_BILLING_MODES);

        if (null !== $owner) {
            $qb->andWhere('s.owner = :owner')->setParameter('owner', $owner);
        }

        return (int) ($qb->getQuery()->getSingleScalarResult() ?? 0);
    }

    /**
     * Yearly Recurring Revenue at $place — sum of {@see Order::$firstPaymentPrice}
     * across active YEARLY contracts (spec 045). Sibling of
     * {@see self::sumExpectedRecurringAtPlace()}; yearly contracts are excluded
     * from MRR there and tallied separately here so dashboards can show both
     * cash flows without inflating MRR by 12×.
     */
    public function sumExpectedYearlyAtPlace(Place $place, ?User $owner): int
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('SUM(o.firstPaymentPrice)')
            ->from(Contract::class, 'c')
            ->join('c.storage', 's')
            ->join('c.order', 'o')
            ->where('s.place = :place')
            ->andWhere('c.billingMode IN (:recurringModes)')
            ->andWhere('c.terminatedAt IS NULL')
            ->andWhere("c.paymentFrequency = 'yearly'")
            ->setParameter('place', $place)
            ->setParameter('recurringModes', self::RECURRING_BILLING_MODES);

        if (null !== $owner) {
            $qb->andWhere('s.owner = :owner')->setParameter('owner', $owner);
        }

        return (int) ($qb->getQuery()->getSingleScalarResult() ?? 0);
    }

    /**
     * Active contracts at $place whose endDate falls within $days from $now.
     * Same semantics as findExpiringWithinDays but place-scoped.
     *
     * @return Contract[]
     */
    /**
     * Active (non-terminated) contracts at $place at $now. Mirrors the predicate
     * of {@see self::countActiveContractsAtPlace()} so list rows match the count
     * shown alongside.
     *
     * @return Contract[]
     */
    public function findActiveAtPlace(Place $place, ?User $owner, \DateTimeImmutable $now): array
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->join('c.storage', 's')
            ->where('s.place = :place')
            ->andWhere('c.terminatedAt IS NULL')
            ->andWhere('c.endDate IS NULL OR c.endDate > :now')
            ->setParameter('place', $place)
            ->setParameter('now', $now)
            ->orderBy('c.startDate', 'DESC');

        if (null !== $owner) {
            $qb->andWhere('s.owner = :owner')->setParameter('owner', $owner);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Active contracts at $place whose endDate falls within $days from $now.
     * Same semantics as findExpiringWithinDays but place-scoped.
     *
     * @return Contract[]
     */
    public function findExpiringWithinDaysAtPlace(
        int $days,
        \DateTimeImmutable $now,
        Place $place,
        ?User $owner,
    ): array {
        $futureDate = $now->modify("+{$days} days");

        $qb = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->join('c.storage', 's')
            ->where('s.place = :place')
            ->andWhere('c.terminatedAt IS NULL')
            ->andWhere('c.endDate IS NOT NULL')
            ->andWhere('c.endDate >= :now')
            ->andWhere('c.endDate <= :futureDate')
            ->setParameter('place', $place)
            ->setParameter('now', $now)
            ->setParameter('futureDate', $futureDate)
            ->orderBy('c.endDate', 'ASC');

        if (null !== $owner) {
            $qb->andWhere('s.owner = :owner')->setParameter('owner', $owner);
        }

        return $qb->getQuery()->getResult();
    }
}
