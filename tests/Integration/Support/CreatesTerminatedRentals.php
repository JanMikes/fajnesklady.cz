<?php

declare(strict_types=1);

namespace App\Tests\Integration\Support;

use App\Entity\Contract;
use App\Entity\Order;
use App\Entity\Place;
use App\Entity\Storage;
use App\Entity\StorageType;
use App\Entity\User;
use App\Enum\BillingMode;
use App\Enum\PaymentFrequency;
use App\Enum\PaymentMethod;
use App\Enum\TerminationReason;
use App\Service\ContractService;
use Symfony\Component\Uid\Uuid;

/**
 * A bank-transfer rental (1 500 Kč/month) on its own place + unit, terminated
 * through the real ContractService — so it carries the vacate hold and,
 * by default, a 400 Kč post-termination debt. For KernelTestCase classes
 * with $entityManager and $clock properties.
 */
trait CreatesTerminatedRentals
{
    protected const int RENEWAL_DEBT = 40000;

    private function createTerminatedRental(string $seed, TerminationReason $reason = TerminationReason::PAYMENT_FAILURE, int $debt = self::RENEWAL_DEBT): Contract
    {
        $now = $this->clock->now();

        $user = new User(Uuid::v7(), $seed.'@test.com', 'password', 'Renew', 'Tester', $now);
        $user->popEvents();
        $this->entityManager->persist($user);

        $place = new Place(Uuid::v7(), $seed.' place', 'Testovací 123', 'Praha', '110 00', null, $now);
        $this->entityManager->persist($place);

        $storageType = new StorageType(
            id: Uuid::v7(),
            place: $place,
            name: 'Renew Box',
            innerWidth: 100,
            innerHeight: 100,
            innerLength: 100,
            defaultPricePerWeek: 40000,
            defaultPricePerMonth: 150000,
            defaultPricePerMonthLongTerm: 150000,
            defaultPricePerYear: 150000 * 12,
            createdAt: $now,
        );
        $this->entityManager->persist($storageType);

        $storage = $this->createStorage($storageType, strtoupper(substr($seed, -4)));
        $storage->occupy($now);

        $startDate = $now->modify('-90 days')->setTime(0, 0);
        $endDate = $startDate->modify('+12 months');

        $order = new Order(
            id: Uuid::v7(),
            user: $user,
            storage: $storage,
            paymentFrequency: PaymentFrequency::MONTHLY,
            startDate: $startDate,
            endDate: $endDate,
            firstPaymentPrice: 150000,
            expiresAt: $startDate->modify('+7 days'),
            createdAt: $startDate,
        );
        $order->setPaymentMethod(PaymentMethod::BANK_TRANSFER);
        $order->assignVariableSymbol((string) random_int(1000000000, 1999999999));
        $this->entityManager->persist($order);

        $contract = new Contract(
            id: Uuid::v7(),
            order: $order,
            user: $user,
            storage: $storage,
            startDate: $startDate,
            endDate: $endDate,
            createdAt: $startDate,
        );
        $contract->sign($startDate);
        $contract->applyBillingMode(BillingMode::MANUAL_RECURRING);
        $this->entityManager->persist($contract);
        $order->complete($contract->id, $startDate);
        $order->popEvents();

        if ($debt > 0) {
            $contract->setOutstandingDebt($debt);
        }

        static::getContainer()->get(ContractService::class)->terminateContract($contract, $now, $reason);

        // Test setup outside any bus: persist the fixture rental ourselves.
        $this->entityManager->flush();

        return $contract;
    }

    private function createStorage(StorageType $storageType, string $number): Storage
    {
        $storage = new Storage(
            id: Uuid::v7(),
            number: $number,
            coordinates: ['x' => 0, 'y' => 0, 'width' => 100, 'height' => 100, 'rotation' => 0],
            storageType: $storageType,
            place: $storageType->place,
            createdAt: $this->clock->now(),
        );
        $this->entityManager->persist($storage);

        return $storage;
    }
}
