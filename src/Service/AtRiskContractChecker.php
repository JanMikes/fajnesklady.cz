<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Contract;
use App\Entity\StorageType;
use App\Repository\ContractRepository;
use App\Service\Billing\BillingCalendar;

/**
 * Service for identifying contracts that are "at risk" when storage availability decreases.
 *
 * A contract is considered "at risk" when:
 * - It is a LIMITED contract (has an end date)
 * - It ends within the next MAX_MONTHS_BEFORE_END months (a tenant whose
 *   rental ends in years has nothing to act on yet)
 * - It was ordered for at least MIN_RENTAL_DAYS days (short-term rentals
 *   are not worth a "consider extending" nudge)
 * - At the contract's end date, only the contract holder's storage would be available
 * - This means if they don't extend, someone else might book their storage
 */
readonly class AtRiskContractChecker
{
    public const int MAX_MONTHS_BEFORE_END = 2;
    public const int MIN_RENTAL_DAYS = 28;

    public function __construct(
        private ContractRepository $contractRepository,
        private StorageAssignment $storageAssignment,
    ) {
    }

    /**
     * Find LIMITED contracts ending soon where the user would have no
     * alternative storage available when their contract ends.
     *
     * @return Contract[]
     */
    public function findAtRiskContracts(StorageType $storageType, \DateTimeImmutable $now): array
    {
        $limitedContracts = $this->contractRepository->findLimitedByStorageTypeEndingBetween(
            $storageType,
            $now,
            BillingCalendar::addMonths($now, self::MAX_MONTHS_BEFORE_END),
        );

        $atRiskContracts = [];

        foreach ($limitedContracts as $contract) {
            $endDate = $contract->endDate;

            if ((int) $contract->startDate->diff($endDate)->days < self::MIN_RENTAL_DAYS) {
                continue;
            }

            // Get the place from the contract's storage
            $place = $contract->storage->place;

            // Count how many storages would be available AFTER the contract ends
            // (endDate is inclusive, so we check the day after)
            // If only 1 is available, it's the contract holder's own storage becoming free
            $dayAfterEnd = $endDate->modify('+1 day');
            $availableCount = $this->storageAssignment->countAvailableStorages(
                $storageType,
                $place,
                $dayAfterEnd,
                $dayAfterEnd,
            );

            if (1 === $availableCount) {
                $atRiskContracts[] = $contract;
            }
        }

        return $atRiskContracts;
    }
}
