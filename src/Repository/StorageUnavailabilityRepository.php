<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Storage;
use App\Entity\StorageUnavailability;
use App\Exception\StorageUnavailabilityNotFound;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

class StorageUnavailabilityRepository
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function save(StorageUnavailability $unavailability): void
    {
        $this->entityManager->persist($unavailability);
    }

    public function delete(StorageUnavailability $unavailability): void
    {
        $this->entityManager->remove($unavailability);
    }

    public function find(Uuid $id): ?StorageUnavailability
    {
        return $this->entityManager->find(StorageUnavailability::class, $id);
    }

    /**
     * @return StorageUnavailability[]
     */
    public function findByStorage(Storage $storage): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('su')
            ->from(StorageUnavailability::class, 'su')
            ->where('su.storage = :storage')
            ->setParameter('storage', $storage)
            ->orderBy('su.startDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Find unavailability records that are active on a given date.
     *
     * @return StorageUnavailability[]
     */
    public function findActiveByStorageOnDate(Storage $storage, \DateTimeImmutable $date): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('su')
            ->from(StorageUnavailability::class, 'su')
            ->where('su.storage = :storage')
            ->andWhere('su.startDate <= :date')
            ->andWhere('su.endDate IS NULL OR su.endDate >= :date')
            ->setParameter('storage', $storage)
            ->setParameter('date', $date)
            ->orderBy('su.startDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * The vacate-period block put on a unit after a no-notice termination
     * (VOP čl. X) that has not lapsed yet. Created by the system since
     * 2026-12-04 ({@see \App\Service\ContractService}); before that, and
     * whenever an admin does it by hand, it is an admin block — so match by
     * shape, not only by the missing creator: a bounded block on that unit
     * starting around the termination day and no longer than the vacate
     * period. System blocks win; a long maintenance block never matches.
     */
    public function findVacateHold(Storage $storage, \DateTimeImmutable $terminationDay, \DateTimeImmutable $today, int $vacatePeriodDays): ?StorageUnavailability
    {
        $day = $terminationDay->setTime(0, 0);

        return $this->entityManager->createQueryBuilder()
            ->select('su')
            ->addSelect('CASE WHEN su.createdBy IS NULL THEN 0 ELSE 1 END AS HIDDEN systemFirst')
            ->from(StorageUnavailability::class, 'su')
            ->where('su.storage = :storage')
            ->andWhere('su.endDate IS NOT NULL')
            ->andWhere('su.endDate >= :today')
            ->andWhere('su.startDate >= :earliestStart')
            ->andWhere('su.startDate <= :latestStart')
            ->andWhere('su.endDate <= :latestEnd')
            ->setParameter('storage', $storage)
            ->setParameter('today', $today->setTime(0, 0))
            ->setParameter('earliestStart', $day->modify('-1 day'))
            ->setParameter('latestStart', $day->modify('+3 days'))
            ->setParameter('latestEnd', $day->modify(sprintf('+%d days', $vacatePeriodDays + 3)))
            ->orderBy('systemFirst', 'ASC')
            ->addOrderBy('su.startDate', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Find unavailability records that overlap with a given period.
     *
     * @return StorageUnavailability[]
     */
    public function findOverlappingByStorage(
        Storage $storage,
        \DateTimeImmutable $startDate,
        ?\DateTimeImmutable $endDate,
    ): array {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('su')
            ->from(StorageUnavailability::class, 'su')
            ->where('su.storage = :storage')
            ->setParameter('storage', $storage);

        if (null === $endDate) {
            // Requested period is indefinite - any record starting before or ending after start date overlaps
            $qb->andWhere('su.endDate IS NULL OR su.endDate >= :startDate')
                ->setParameter('startDate', $startDate);
        } else {
            // Standard overlap: startA <= endB AND startB <= endA
            $qb->andWhere('su.startDate <= :endDate')
                ->andWhere('su.endDate IS NULL OR su.endDate >= :startDate')
                ->setParameter('startDate', $startDate)
                ->setParameter('endDate', $endDate);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Find unavailability records for a storage type that overlap with a date range.
     *
     * @return StorageUnavailability[]
     */
    public function findByStorageTypeInDateRange(
        \App\Entity\StorageType $storageType,
        \DateTimeImmutable $startDate,
        \DateTimeImmutable $endDate,
    ): array {
        return $this->entityManager->createQueryBuilder()
            ->select('su')
            ->from(StorageUnavailability::class, 'su')
            ->join('su.storage', 's')
            ->where('s.storageType = :storageType')
            ->andWhere('su.startDate <= :endDate')
            ->andWhere('su.endDate IS NULL OR su.endDate >= :startDate')
            ->setParameter('storageType', $storageType)
            ->setParameter('startDate', $startDate)
            ->setParameter('endDate', $endDate)
            ->orderBy('su.startDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Find unavailability records for specific storages that overlap with a date range.
     *
     * @param Storage[] $storages
     *
     * @return StorageUnavailability[]
     */
    public function findByStoragesInDateRange(
        array $storages,
        \DateTimeImmutable $startDate,
        \DateTimeImmutable $endDate,
    ): array {
        if ([] === $storages) {
            return [];
        }

        return $this->entityManager->createQueryBuilder()
            ->select('su')
            ->from(StorageUnavailability::class, 'su')
            ->where('su.storage IN (:storages)')
            ->andWhere('su.startDate <= :endDate')
            ->andWhere('su.endDate IS NULL OR su.endDate >= :startDate')
            ->setParameter('storages', $storages)
            ->setParameter('startDate', $startDate)
            ->setParameter('endDate', $endDate)
            ->orderBy('su.startDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Bulk variant of {@see self::findOverlappingByStorage()} — manual blocks
     * overlapping [$startDate, $endDate] for a set of storages in one query.
     * Unlike {@see self::findByStoragesInDateRange()}, $endDate is nullable so an
     * open-ended (UNLIMITED) requested window is supported. Used to compute the
     * availability map without an N+1 per storage.
     *
     * @param Storage[] $storages
     *
     * @return StorageUnavailability[]
     */
    public function findOverlappingByStorages(
        array $storages,
        \DateTimeImmutable $startDate,
        ?\DateTimeImmutable $endDate,
    ): array {
        if ([] === $storages) {
            return [];
        }

        $qb = $this->entityManager->createQueryBuilder()
            ->select('su')
            ->from(StorageUnavailability::class, 'su')
            ->where('su.storage IN (:storages)')
            ->setParameter('storages', $storages);

        if (null === $endDate) {
            $qb->andWhere('su.endDate IS NULL OR su.endDate >= :startDate')
                ->setParameter('startDate', $startDate);
        } else {
            $qb->andWhere('su.startDate <= :endDate')
                ->andWhere('su.endDate IS NULL OR su.endDate >= :startDate')
                ->setParameter('startDate', $startDate)
                ->setParameter('endDate', $endDate);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Find all unavailability records for storages owned by a user.
     *
     * @return StorageUnavailability[]
     */
    public function findByOwner(\App\Entity\User $owner): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('su')
            ->from(StorageUnavailability::class, 'su')
            ->join('su.storage', 's')
            ->where('s.owner = :owner')
            ->setParameter('owner', $owner)
            ->orderBy('su.startDate', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Find all unavailability records.
     *
     * @return StorageUnavailability[]
     */
    public function findAll(): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('su')
            ->from(StorageUnavailability::class, 'su')
            ->orderBy('su.startDate', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function get(Uuid $id): StorageUnavailability
    {
        return $this->find($id) ?? throw StorageUnavailabilityNotFound::withId($id);
    }
}
