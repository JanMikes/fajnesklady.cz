<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Command\AdminOnboardingCommand;
use App\Command\CustomerSignOnboardingCommand;
use App\Command\ProcessIncomingBankTransactionCommand;
use App\Entity\BankTransaction;
use App\Entity\Contract;
use App\Entity\ManualPaymentRequest;
use App\Entity\Order;
use App\Entity\Place;
use App\Entity\Storage;
use App\Entity\StorageType;
use App\Entity\User;
use App\Enum\BankTransactionStatus;
use App\Enum\OrderStatus;
use App\Enum\PaymentFrequency;
use App\Enum\PaymentMethod;
use App\Enum\SigningMethod;
use App\Repository\ContractRepository;
use App\Repository\ManualPaymentRequestRepository;
use App\Service\Billing\ManualBillingReminderSchedule;
use App\Value\FioBankTransaction;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Mime\Email;
use Symfony\Component\Uid\Uuid;

/**
 * Incident 2026-12-07 (orders 01a25004 Pavel, 01a23847 Radim): an admin
 * onboarding prepaid through a date and carrying a "Dluh z předchozí smlouvy".
 * The customer paid EXACTLY the requested debt by bank transfer.
 *
 * What went wrong:
 *  - the transfer was flagged "Neshoda částky" (expected = one month's rent),
 *    and both the admins AND the customer were e-mailed about it;
 *  - the contract activated with its next period already inside the request
 *    window, but no payment request went out — the cron only runs at 06:00,
 *    and for Radim the due date had passed before he even signed, so his
 *    first e-mail would have been an overdue reminder.
 *
 * Expected: debt paid → debt receipt → rental activated → the payment request
 * for the next period right away, and no mismatch anywhere.
 *
 * MockClock: 2025-06-15 12:00 UTC.
 */
final class OnboardingDebtBankTransferTest extends KernelTestCase
{
    private const int MONTHLY = 150_000;
    private const int DEBT = 25_000;

    private EntityManagerInterface $entityManager;
    private MessageBusInterface $commandBus;
    private MockClock $clock;

    /** @var list<Email> */
    private array $sentEmails = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $this->entityManager = $container->get('doctrine')->getManager();
        $this->commandBus = $container->get('test.command.bus');
        $clock = $container->get(ClockInterface::class);
        \assert($clock instanceof MockClock);
        $this->clock = $clock;

        $this->sentEmails = [];
        $container->get('event_dispatcher')->addListener(MessageEvent::class, function (MessageEvent $event): void {
            $message = $event->getMessage();
            if ($message instanceof Email) {
                $this->sentEmails[] = clone $message;
            }
        }, priority: 1024);
    }

    /**
     * Pavel: prepaid through today, next period due tomorrow, 250 Kč debt paid
     * to the haléř.
     */
    public function testExactDebtTransferOnPrepaidOnboardingIsNotAMismatch(): void
    {
        $order = $this->onboardAndSign('pavel', paidThrough: '2025-06-15');

        $tx = $this->pay($order, self::DEBT);

        self::assertSame(BankTransactionStatus::MATCHED, $tx->status, 'Exactly the requested debt — nothing mismatched.');
        self::assertNull($tx->expectedAmountInHaler);
        self::assertSame([], $this->emailsWithSubject('Neshoda'), 'Nobody may be told the amount did not match.');

        $order = $this->reloadOrder($order->id);
        self::assertNotNull($order->debtPaidAt);
        self::assertSame(OrderStatus::COMPLETED, $order->status, 'Debt paid on a prepaid onboarding activates the rental.');
    }

    public function testActivationSendsThePaymentRequestForTheOpenPeriodRightAway(): void
    {
        $order = $this->onboardAndSign('pavel-req', paidThrough: '2025-06-15');

        $this->pay($order, self::DEBT);

        $contract = $this->contractOf($order);
        self::assertSame('2025-06-16', $contract->nextBillingDate?->format('Y-m-d'));

        $request = $this->requestFor($contract, '2025-06-16');
        self::assertNotNull($request, 'The open period must be requested immediately, not at the next 06:00 cron.');
        self::assertTrue($request->hasStageSent(ManualBillingReminderSchedule::STAGE_INITIAL));
        self::assertSame(self::MONTHLY, $request->amount);

        $customer = $order->user->email;
        $requestEmails = $this->emailsTo($customer, 'Vaše platba');
        self::assertCount(1, $requestEmails);
        self::assertStringContainsString('za 1 den', (string) $requestEmails[0]->getSubject());

        // Order of what the customer sees: the debt receipt first, then the request.
        $subjects = array_map(static fn (Email $e): string => (string) $e->getSubject(), $this->emailsTo($customer));
        $debtPaidAt = $this->indexOf($subjects, 'Dluh uhrazen');
        $requestAt = $this->indexOf($subjects, 'Vaše platba');
        self::assertNotNull($debtPaidAt);
        self::assertNotNull($requestAt);
        self::assertLessThan($requestAt, $debtPaidAt);
    }

    /**
     * The request already went out at activation; a cron run later the same
     * day (its own bracket is d_minus_2) must not send a second e-mail.
     */
    public function testCronLaterTheSameDayDoesNotSendASecondReminder(): void
    {
        $order = $this->onboardAndSign('pavel-cron', paidThrough: '2025-06-15');
        $this->pay($order, self::DEBT);
        $customer = $order->user->email;

        $this->clock->modify('2025-06-15 23:00');
        $this->runManualBillingCron();

        self::assertCount(1, $this->emailsTo($customer, 'platb'), 'One payment e-mail per day.');

        // The next morning the ladder continues normally.
        $this->clock->modify('2025-06-16 06:00');
        $this->runManualBillingCron();
        self::assertCount(1, $this->emailsTo($customer, 'Platba je splatná dnes'));
    }

    /**
     * Radim: prepaid through 12.06, signed and paid on 15.06 — the period
     * from 13.06 was due before the contract existed. He gets the request
     * now with 7 days to pay, never an overdue reminder as first contact.
     */
    public function testPeriodAlreadyDueAtActivationGetsSevenDaysGrace(): void
    {
        $order = $this->onboardAndSign('radim', paidThrough: '2025-06-12', startDate: '2025-02-13', endDate: '2026-02-13', debt: 2_400_000);

        $tx = $this->pay($order, 2_400_000);

        self::assertSame(BankTransactionStatus::MATCHED, $tx->status);
        self::assertSame([], $this->emailsWithSubject('Neshoda'));

        $contract = $this->contractOf($order);
        self::assertSame('2025-06-13', $contract->nextBillingDate?->format('Y-m-d'), 'Billing dates themselves never move.');
        self::assertSame('2025-06-22', $contract->paymentGraceUntil?->format('Y-m-d'));

        $request = $this->requestFor($contract, '2025-06-13');
        self::assertNotNull($request);
        self::assertTrue($request->hasStageSent(ManualBillingReminderSchedule::STAGE_INITIAL));

        $requestEmails = $this->emailsTo($order->user->email, 'Vaše platba');
        self::assertCount(1, $requestEmails);
        self::assertStringContainsString('za 7 dní', (string) $requestEmails[0]->getSubject(), 'The e-mail states the extended deadline, not the passed one.');
        self::assertInstanceOf(TemplatedEmail::class, $requestEmails[0]);
        $dueDate = $requestEmails[0]->getContext()['dueDate'] ?? null;
        self::assertInstanceOf(\DateTimeImmutable::class, $dueDate);
        self::assertSame('2025-06-22', $dueDate->format('Y-m-d'));

        // Next morning: d+3 from the original due date — silenced by the grace.
        $this->clock->modify('2025-06-16 06:00');
        $this->runManualBillingCron();
        self::assertCount(0, $this->emailsTo($order->user->email, 'po splatnosti'));
        self::assertSame(0, $this->contractOf($order)->failedBillingAttempts);

        // Still unpaid three days after the extended deadline: the overdue
        // notice counts from 22.06 — the date the customer was given.
        $this->clock->modify('2025-06-25 06:00');
        $this->runManualBillingCron();
        $overdue = $this->emailsTo($order->user->email, 'po splatnosti');
        self::assertCount(1, $overdue);
        self::assertStringContainsString('3 dny po splatnosti', (string) $overdue[0]->getSubject());
    }

    /**
     * Not prepaid: the order still owes its first payment after the debt.
     * A transfer of exactly the debt pays the debt — that is what the
     * customer was asked for — so it is not a mismatch either.
     */
    public function testExactDebtTransferOnOrderStillOwingFirstPaymentIsNotAMismatch(): void
    {
        $order = $this->onboardAndSign('first-pay', paidThrough: null);

        $tx = $this->pay($order, self::DEBT);

        self::assertSame(BankTransactionStatus::MATCHED, $tx->status);
        self::assertSame([], $this->emailsWithSubject('Neshoda'));

        $order = $this->reloadOrder($order->id);
        self::assertNotNull($order->debtPaidAt);
        self::assertTrue($order->canBePaid(), 'The first payment is still due.');
    }

    public function testDebtPlusPartOfTheFirstPaymentIsStillAMismatch(): void
    {
        $order = $this->onboardAndSign('first-pay-part', paidThrough: null);

        $tx = $this->pay($order, self::DEBT + 50_000);

        self::assertSame(BankTransactionStatus::AMOUNT_MISMATCH, $tx->status);
        self::assertSame(self::MONTHLY, $tx->expectedAmountInHaler);
    }

    /**
     * Prepaid order, the customer sends more than the debt. There is no
     * first payment to put it toward and no contract yet to hold credit —
     * it used to be paired as a clean match and the surplus forgotten.
     */
    public function testSurplusOverThePrepaidDebtIsFlaggedAsOverpayment(): void
    {
        $order = $this->onboardAndSign('surplus', paidThrough: '2025-06-15');

        $tx = $this->pay($order, self::DEBT + self::MONTHLY);

        self::assertSame(BankTransactionStatus::AMOUNT_MISMATCH, $tx->status);
        self::assertSame(self::DEBT, $tx->expectedAmountInHaler, 'Expected = what the transfer settled; the rest is an overpayment.');
        self::assertNotNull($this->reloadOrder($order->id)->debtPaidAt, 'The debt is still settled.');
    }

    /**
     * Prepaid without a debt completes at signing — same rule: if the next
     * period is already inside the request window, request it now.
     */
    public function testPrepaidOnboardingWithoutDebtRequestsTheOpenPeriodAtSigning(): void
    {
        $order = $this->onboardAndSign('nodebt', paidThrough: '2025-06-15', debt: null);

        $contract = $this->contractOf($order);
        self::assertNotNull($this->requestFor($contract, '2025-06-16'));
        self::assertCount(1, $this->emailsTo($order->user->email, 'Vaše platba'));
    }

    public function testNothingIsRequestedBeforeTheRequestWindowOpens(): void
    {
        $order = $this->onboardAndSign('far', paidThrough: '2025-07-05', debt: null);

        $contract = $this->contractOf($order);
        self::assertSame('2025-07-06', $contract->nextBillingDate?->format('Y-m-d'));
        self::assertSame([], static::getContainer()->get(ManualPaymentRequestRepository::class)->findAllByContract($contract));
        self::assertCount(0, $this->emailsTo($order->user->email, 'Vaše platba'));
        self::assertNull($contract->paymentGraceUntil);
    }

    private function onboardAndSign(
        string $seed,
        ?string $paidThrough,
        string $startDate = '2025-06-11',
        string $endDate = '2025-12-31',
        ?int $debt = self::DEBT,
    ): Order {
        $storage = $this->createStorage($seed);

        $envelope = $this->commandBus->dispatch(new AdminOnboardingCommand(
            email: $seed.'-onboarding-debt@test.com',
            firstName: 'Dluh',
            lastName: 'Tester',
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
            startDate: new \DateTimeImmutable($startDate),
            endDate: new \DateTimeImmutable($endDate),
            paymentMethod: PaymentMethod::BANK_TRANSFER,
            individualMonthlyAmount: self::MONTHLY,
            paidThroughDate: null !== $paidThrough ? new \DateTimeImmutable($paidThrough) : null,
            createdByAdminId: $this->admin()->id,
            paymentFrequency: PaymentFrequency::MONTHLY,
            debtInHaler: $debt,
        ));
        $order = $envelope->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(Order::class, $order);

        $this->commandBus->dispatch(new CustomerSignOnboardingCommand(
            order: $this->reloadOrder($order->id),
            signatureDataUrl: $this->signature(),
            signingMethod: SigningMethod::DRAW,
            signingPlace: 'Praha',
        ));

        return $this->reloadOrder($order->id);
    }

    private function pay(Order $order, int $amount): BankTransaction
    {
        $variableSymbol = $order->variableSymbol;
        self::assertNotNull($variableSymbol);
        $fioId = 'fio-onb-debt-'.bin2hex(random_bytes(5));

        $this->commandBus->dispatch(new ProcessIncomingBankTransactionCommand(new FioBankTransaction(
            id: $fioId,
            amount: $amount,
            currency: 'CZK',
            variableSymbol: $variableSymbol,
            senderAccountNumber: '1583974193/0800',
            senderName: 'Dluh Tester',
            date: $this->clock->now(),
            comment: null,
        )));

        $this->entityManager->clear();
        $tx = $this->entityManager->getRepository(BankTransaction::class)->findOneBy(['fioTransactionId' => $fioId]);
        self::assertInstanceOf(BankTransaction::class, $tx);

        return $tx;
    }

    private function runManualBillingCron(): void
    {
        $application = new Application(self::$kernel);
        $tester = new CommandTester($application->find('app:send-manual-billing-payment-requests'));
        $tester->execute([]);
    }

    private function createStorage(string $seed): Storage
    {
        $now = $this->clock->now();
        $place = new Place(Uuid::v7(), $seed.' debt place', 'Testovací 123', 'Praha', '110 00', null, $now);
        $this->entityManager->persist($place);

        $storageType = new StorageType(
            id: Uuid::v7(),
            place: $place,
            name: 'Debt Box',
            innerWidth: 100,
            innerHeight: 100,
            innerLength: 100,
            defaultPricePerWeek: 40_000,
            defaultPricePerMonth: self::MONTHLY,
            defaultPricePerMonthLongTerm: self::MONTHLY,
            defaultPricePerYear: self::MONTHLY * 12,
            createdAt: $now,
        );
        $this->entityManager->persist($storageType);

        $storage = new Storage(
            id: Uuid::v7(),
            number: strtoupper(substr($seed, 0, 6)),
            coordinates: ['x' => 0, 'y' => 0, 'width' => 100, 'height' => 100, 'rotation' => 0],
            storageType: $storageType,
            place: $place,
            createdAt: $now,
        );
        $this->entityManager->persist($storage);

        // Test setup outside any bus.
        $this->entityManager->flush();

        return $storage;
    }

    private function contractOf(Order $order): Contract
    {
        $this->entityManager->clear();
        $contract = static::getContainer()->get(ContractRepository::class)->findByOrder($this->reloadOrder($order->id));
        self::assertInstanceOf(Contract::class, $contract, 'The order should have been completed into a contract.');

        return $contract;
    }

    private function requestFor(Contract $contract, string $periodStart): ?ManualPaymentRequest
    {
        return static::getContainer()->get(ManualPaymentRequestRepository::class)
            ->findByContractAndPeriod($contract, new \DateTimeImmutable($periodStart));
    }

    /**
     * @return list<Email>
     */
    private function emailsWithSubject(string $fragment): array
    {
        return array_values(array_filter(
            $this->sentEmails,
            static fn (Email $e): bool => str_contains((string) $e->getSubject(), $fragment),
        ));
    }

    /**
     * @return list<Email>
     */
    private function emailsTo(string $address, ?string $subjectFragment = null): array
    {
        return array_values(array_filter(
            $this->sentEmails,
            static function (Email $e) use ($address, $subjectFragment): bool {
                $to = array_map(static fn ($a): string => $a->getAddress(), $e->getTo());

                return in_array($address, $to, true)
                    && (null === $subjectFragment || str_contains((string) $e->getSubject(), $subjectFragment));
            },
        ));
    }

    /**
     * @param list<string> $subjects
     */
    private function indexOf(array $subjects, string $fragment): ?int
    {
        foreach ($subjects as $i => $subject) {
            if (str_contains($subject, $fragment)) {
                return $i;
            }
        }

        return null;
    }

    private function signature(): string
    {
        $image = imagecreatetruecolor(20, 10);
        \assert(false !== $image);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();

        return 'data:image/png;base64,'.base64_encode($png);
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
}
