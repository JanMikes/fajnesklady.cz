<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Command\AdminOnboardingCommand;
use App\Command\CancelOrderCommand;
use App\Command\ExpireOrderCommand;
use App\Command\ProcessIncomingBankTransactionCommand;
use App\Entity\Contract;
use App\Entity\Order;
use App\Entity\Storage;
use App\Entity\StorageUnavailability;
use App\Entity\User;
use App\Enum\PaymentFrequency;
use App\Enum\PaymentMethod;
use App\Enum\StorageStatus;
use App\Enum\TerminationReason;
use App\Repository\StorageUnavailabilityRepository;
use App\Service\Messenger\HandlerFailureUnwrap;
use App\Service\Order\RentalRenewalResolver;
use App\Tests\Integration\Support\CreatesTerminatedRentals;
use App\Value\FioBankTransaction;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Uid\Uuid;

/**
 * Renewal of a rental that ended without notice: a new admin-onboarding order
 * for the same customer that takes over the unit's vacate hold and the old
 * contract's debt (2026-12: Pavel missed a payment while ill and wanted to
 * keep his unit).
 */
final class RentalRenewalTest extends KernelTestCase
{
    use CreatesTerminatedRentals;


    private EntityManagerInterface $entityManager;
    private MessageBusInterface $commandBus;
    private ClockInterface $clock;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $this->entityManager = $container->get('doctrine')->getManager();
        $this->commandBus = $container->get('test.command.bus');
        $this->clock = $container->get(ClockInterface::class);
    }

    public function testRenewalTakesOverTheUnitAndTheDebt(): void
    {
        $contract = $this->createTerminatedRental('renew-ok');
        self::assertCount(1, $this->holdsOn($contract->storage), 'Precondition: termination put a vacate hold on the unit.');

        $renewal = $this->renew($contract);

        $this->entityManager->clear();
        $renewal = $this->reloadOrder($renewal->id);
        $old = $this->reloadContract($contract->id);

        self::assertNotNull($renewal->renewalOf);
        self::assertTrue($renewal->renewalOf->id->equals($old->order->id));
        self::assertSame(self::RENEWAL_DEBT, $renewal->onboardingDebtInHaler);
        self::assertSame(self::RENEWAL_DEBT, $renewal->renewalTransferredDebtInHaler);
        self::assertTrue($renewal->storage->id->equals($old->storage->id), 'The customer keeps the same unit.');
        self::assertNotNull($renewal->signingToken);

        self::assertFalse($old->hasOutstandingDebt(), 'The debt lives in one place only: the renewal order.');
        self::assertSame([], $this->holdsOn($old->storage), 'The renewal lifts the vacate hold.');
        self::assertNotSame(StorageStatus::MANUALLY_UNAVAILABLE, $old->storage->status);
    }

    public function testRenewalIntoAnotherUnitKeepsTheVacateHold(): void
    {
        $contract = $this->createTerminatedRental('renew-move');
        $otherUnit = $this->createStorage($contract->storage->storageType, 'MOVE');
        $this->entityManager->flush();

        $this->renew($contract, storage: $otherUnit);

        $this->entityManager->clear();
        self::assertCount(1, $this->holdsOn($this->reloadContract($contract->id)->storage), 'The customer still has to move their things out.');
    }

    public function testRenewalForAnotherCustomerIsRefused(): void
    {
        $contract = $this->createTerminatedRental('renew-other');

        $this->assertRefused(
            fn () => $this->renew($contract, email: 'someone-else-renew@test.com'),
            'Obnovení musí být na stejného zákazníka',
        );
    }

    public function testDebtLowerThanTheOldDebtIsRefused(): void
    {
        $contract = $this->createTerminatedRental('renew-floor');

        $this->assertRefused(
            fn () => $this->renew($contract, debt: self::RENEWAL_DEBT - 100),
            'nesmí být nižší než dluh z ukončené smlouvy',
        );
    }

    public function testExtraDaysOnTopOfTheDebtAreAccepted(): void
    {
        $contract = $this->createTerminatedRental('renew-extra');

        $renewal = $this->renew($contract, debt: self::RENEWAL_DEBT + 15000);

        self::assertSame(self::RENEWAL_DEBT + 15000, $renewal->onboardingDebtInHaler);
        self::assertSame(self::RENEWAL_DEBT, $renewal->renewalTransferredDebtInHaler);
    }

    public function testASecondRenewalIsRefused(): void
    {
        $contract = $this->createTerminatedRental('renew-twice');
        $this->renew($contract);

        $this->assertRefused(
            fn () => $this->renew($this->reloadContract($contract->id), debt: 0),
            'Pronájem už byl obnoven',
        );
    }

    public function testRentalThatEndedAtItsTermCannotBeRenewed(): void
    {
        $contract = $this->createTerminatedRental('renew-expired', TerminationReason::EXPIRED, debt: 0);

        $this->assertRefused(
            fn () => $this->renew($contract, debt: 0),
            'Tento pronájem nelze obnovit',
        );
    }

    public function testCancelledRenewalReturnsTheDebtToTheOldContract(): void
    {
        $contract = $this->createTerminatedRental('renew-cancel');
        $renewal = $this->renew($contract, debt: self::RENEWAL_DEBT + 15000);

        $this->commandBus->dispatch(new CancelOrderCommand($this->reloadOrder($renewal->id)));

        $this->entityManager->clear();
        // Only the transferred part comes back — the extra days were never owed under the old contract.
        self::assertSame(self::RENEWAL_DEBT, $this->reloadContract($contract->id)->outstandingDebtAmount);
    }

    public function testPaymentToTheOldVariableSymbolSettlesTheRenewalDebt(): void
    {
        $contract = $this->createTerminatedRental('renew-oldvs');
        $oldVariableSymbol = $contract->order->variableSymbol;
        self::assertNotNull($oldVariableSymbol);
        $renewal = $this->renew($contract);

        $this->commandBus->dispatch(new ProcessIncomingBankTransactionCommand(new FioBankTransaction(
            id: 'fio-renewal-old-vs',
            amount: self::RENEWAL_DEBT,
            currency: 'CZK',
            variableSymbol: $oldVariableSymbol,
            senderAccountNumber: '123456789/0800',
            senderName: 'Sweep Tester',
            date: $this->clock->now(),
            comment: null,
        )));

        $this->entityManager->clear();
        self::assertNotNull($this->reloadOrder($renewal->id)->debtPaidAt, 'Money sent to the old VS must reach the renewal.');
        self::assertSame(0, $this->reloadContract($contract->id)->creditBalance, 'Nothing may be parked as credit on the dead contract.');
    }

    public function testAdminMadeVacateHoldIsLiftedToo(): void
    {
        // Pavel's case: terminated before the system hold existed (shipped
        // 2026-12-04), so an admin blocked the unit by hand a day later.
        $contract = $this->createTerminatedRental('renew-manual');
        $this->replaceHoldsWith($contract->storage, $this->admin(), startInDays: 1, endInDays: 15, reason: 'Lhůta k vyklizení – ručně');

        $renewal = $this->renew($contract);

        $this->entityManager->clear();
        self::assertSame([], $this->holdsOn($this->reloadContract($contract->id)->storage));
        self::assertTrue($this->reloadOrder($renewal->id)->storage->id->equals($contract->storage->id));
    }

    public function testLongMaintenanceBlockIsNeverMistakenForTheVacateHold(): void
    {
        $contract = $this->createTerminatedRental('renew-maint');
        $this->replaceHoldsWith($contract->storage, $this->admin(), startInDays: 0, endInDays: 120, reason: 'Oprava střechy');

        $resolved = static::getContainer()->get(RentalRenewalResolver::class)->resolve($contract->order, $this->clock->now());

        self::assertNotNull($resolved);
        self::assertNull($resolved->vacateHold);
        self::assertFalse($resolved->sameUnitAvailable, 'The unit is genuinely blocked; the admin must pick another or clear the block.');
    }

    public function testCancelledRenewalPutsTheVacateHoldBack(): void
    {
        $contract = $this->createTerminatedRental('renew-rehold');
        $renewal = $this->renew($contract);

        $this->commandBus->dispatch(new CancelOrderCommand($this->reloadOrder($renewal->id)));

        $this->entityManager->clear();
        $storage = $this->reloadContract($contract->id)->storage;
        self::assertCount(1, $this->holdsOn($storage), 'The customer\'s things are still inside — the unit must not turn available.');
        self::assertSame(StorageStatus::MANUALLY_UNAVAILABLE, $storage->status);
    }

    public function testExpiredRenewalReturnsTheDebt(): void
    {
        $contract = $this->createTerminatedRental('renew-expire');
        $renewal = $this->renew($contract);

        $order = $this->reloadOrder($renewal->id);
        $order->extendExpiration($this->clock->now()->modify('-1 minute'));
        $this->entityManager->flush();
        $this->commandBus->dispatch(new ExpireOrderCommand($order));

        $this->entityManager->clear();
        self::assertSame(self::RENEWAL_DEBT, $this->reloadContract($contract->id)->outstandingDebtAmount);
    }

    public function testDebtPlusRentToTheOldVariableSymbolPaysTheDebtFirst(): void
    {
        $contract = $this->createTerminatedRental('renew-oldvs-more');
        $oldVariableSymbol = $contract->order->variableSymbol;
        self::assertNotNull($oldVariableSymbol);
        $renewal = $this->renew($contract);

        $this->commandBus->dispatch(new ProcessIncomingBankTransactionCommand(new FioBankTransaction(
            id: 'fio-renewal-old-vs-more',
            amount: self::RENEWAL_DEBT + 150000,
            currency: 'CZK',
            variableSymbol: $oldVariableSymbol,
            senderAccountNumber: '123456789/0800',
            senderName: 'Renew Tester',
            date: $this->clock->now(),
            comment: null,
        )));

        $this->entityManager->clear();
        self::assertNotNull($this->reloadOrder($renewal->id)->debtPaidAt);
        self::assertSame(0, $this->reloadContract($contract->id)->creditBalance, 'Nothing may be parked as credit on the dead contract.');
    }

    private function renew(Contract $contract, ?int $debt = self::RENEWAL_DEBT, ?string $email = null, ?Storage $storage = null): Order
    {
        $now = $this->clock->now();
        $storage ??= $contract->storage;
        $user = $contract->user;

        $envelope = $this->commandBus->dispatch(new AdminOnboardingCommand(
            email: $email ?? $user->email,
            firstName: $user->firstName,
            lastName: $user->lastName,
            phone: null,
            birthDate: null,
            companyName: null,
            companyId: null,
            companyVatId: null,
            billingStreet: 'Hlavní 1',
            billingCity: 'Praha',
            billingPostalCode: '110 00',
            storage: $storage,
            storageType: $storage->storageType,
            place: $storage->place,
            startDate: $now->setTime(0, 0),
            endDate: $now->setTime(0, 0)->modify('+6 months'),
            paymentMethod: PaymentMethod::BANK_TRANSFER,
            individualMonthlyAmount: 150000,
            paidThroughDate: null,
            createdByAdminId: $this->admin()->id,
            paymentFrequency: PaymentFrequency::MONTHLY,
            debtInHaler: $debt,
            renewalOfOrderId: $contract->order->id,
        ));

        $order = $envelope->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(Order::class, $order);

        return $order;
    }

    private function assertRefused(callable $renew, string $messageFragment): void
    {
        try {
            $renew();
        } catch (\Throwable $e) {
            $cause = HandlerFailureUnwrap::unwrap($e);
            self::assertInstanceOf(\DomainException::class, $cause);
            self::assertStringContainsString($messageFragment, $cause->getMessage());

            return;
        }

        self::fail('The renewal should have been refused.');
    }

    private function replaceHoldsWith(Storage $storage, User $createdBy, int $startInDays, int $endInDays, string $reason): void
    {
        foreach ($this->holdsOn($storage) as $hold) {
            $this->entityManager->remove($hold);
        }
        $today = $this->clock->now()->setTime(0, 0);
        $this->entityManager->persist(new StorageUnavailability(
            id: Uuid::v7(),
            storage: $storage,
            startDate: $today->modify(sprintf('+%d days', $startInDays)),
            endDate: $today->modify(sprintf('+%d days', $endInDays)),
            reason: $reason,
            createdBy: $createdBy,
            createdAt: $this->clock->now(),
        ));
        // Test setup outside any bus.
        $this->entityManager->flush();
    }

    /**
     * @return list<StorageUnavailability>
     */
    private function holdsOn(Storage $storage): array
    {
        return array_values(static::getContainer()->get(StorageUnavailabilityRepository::class)->findByStorage($storage));
    }

    private function admin(): User
    {
        $admin = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'admin@example.com']);
        \assert($admin instanceof User);

        return $admin;
    }

    private function reloadOrder(Uuid $id): Order
    {
        $order = $this->entityManager->find(Order::class, $id);
        \assert($order instanceof Order);

        return $order;
    }

    private function reloadContract(Uuid $id): Contract
    {
        $contract = $this->entityManager->find(Contract::class, $id);
        \assert($contract instanceof Contract);

        return $contract;
    }
}
