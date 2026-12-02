<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\Admin;

use App\Entity\AuditLog;
use App\Entity\Contract;
use App\Entity\Order;
use App\Entity\Place;
use App\Entity\Storage;
use App\Entity\StorageType;
use App\Entity\User;
use App\Enum\PaymentFrequency;
use App\Enum\SigningMethod;
use App\Enum\TerminationReason;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

/**
 * "Odeslat výzvu k úhradě dluhu" — re-sendable payment instructions for the
 * debt left on a terminated contract, and for the onboarding debt.
 */
class AdminOrderSendDebtReminderControllerTest extends WebTestCase
{
    private const string BUTTON_LABEL = 'Odeslat výzvu k úhradě dluhu';

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private ClockInterface $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get('doctrine')->getManager();
        $this->clock = static::getContainer()->get(ClockInterface::class);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        static::ensureKernelShutdown();
    }

    public function testRequiresAuthentication(): void
    {
        [$order] = $this->createTerminatedContractWithDebt(11667);
        $this->entityManager->flush();

        $this->client->request('POST', $this->url($order));

        $this->assertResponseRedirects('/login');
    }

    public function testDeniedForNonAdminUser(): void
    {
        [$order] = $this->createTerminatedContractWithDebt(11667);
        $this->entityManager->flush();

        $this->client->loginUser($this->findUserByEmail('user@example.com'), 'main');
        $this->client->request('POST', $this->url($order));

        $this->assertResponseStatusCodeSame(403);
    }

    public function testSendsContractDebtRequestWithBankDetails(): void
    {
        [$order] = $this->createTerminatedContractWithDebt(11667);
        $this->entityManager->flush();
        $orderId = $order->id->toRfc4122();

        $this->loginAsAdmin();
        $this->client->request('POST', $this->url($order));

        $this->assertResponseRedirects('/portal/admin/orders/'.$orderId);

        $audit = $this->findManualEmailAuditRow($orderId);
        $this->assertInstanceOf(AuditLog::class, $audit);
        $this->assertSame('contract_debt_reminder', $audit->payload['email_type']);
        $this->assertSame(11667, $audit->payload['amount']);

        // A transfer can only be paired by the variable symbol — assigned on demand.
        $reloaded = $this->entityManager->find(Order::class, Uuid::fromString($orderId));
        $this->assertInstanceOf(Order::class, $reloaded);
        $this->assertNotNull($reloaded->variableSymbol);

        $email = $this->findSentEmail('Výzva k úhradě dluhu — 116,67 Kč — Fajnesklady.cz');
        $this->assertInstanceOf(TemplatedEmail::class, $email);
        $this->assertSame('email/contract_debt_payment_request.html.twig', $email->getHtmlTemplate());
        $context = $email->getContext();
        $this->assertSame('116,67', $context['debtAmountCzk']);
        $this->assertSame($reloaded->variableSymbol, $context['variableSymbol']);
        $this->assertNotNull($context['qrCodeDataUri']);

        // The worker renders the template; make sure it renders and says what matters.
        $html = static::getContainer()->get('test.twig')->render((string) $email->getHtmlTemplate(), $context);
        $this->assertStringContainsString('116,67 Kč', $html);
        $this->assertStringContainsString((string) $reloaded->variableSymbol, $html);
        $this->assertStringContainsString('Číslo účtu', $html);
    }

    public function testRepeatedSendUsesCurrentRemainingAmount(): void
    {
        [$order, $contract] = $this->createTerminatedContractWithDebt(50000);
        $contract->reduceOutstandingDebt(20000);
        $this->entityManager->flush();

        $this->loginAsAdmin();

        // The kernel reboots between requests, so each check sees only its own send.
        $this->client->request('POST', $this->url($order));
        $this->assertCount(1, $this->findSentEmails('Výzva k úhradě dluhu — 300,00 Kč — Fajnesklady.cz'));

        $this->client->request('POST', $this->url($order));
        $this->assertCount(1, $this->findSentEmails('Výzva k úhradě dluhu — 300,00 Kč — Fajnesklady.cz'));
    }

    public function testSendsOnboardingDebtRequest(): void
    {
        $order = $this->createSignedOnboardingOrder(1656000);
        // Already has a VS, so the send changes no entity — the e-mail must
        // still go out (a recordThat() on an unchanged entity is dropped).
        $order->assignVariableSymbol('1234567890');
        $this->entityManager->flush();
        $orderId = $order->id->toRfc4122();

        $this->loginAsAdmin();
        $this->client->request('POST', $this->url($order));

        $this->assertResponseRedirects('/portal/admin/orders/'.$orderId);

        $audit = $this->findManualEmailAuditRow($orderId);
        $this->assertInstanceOf(AuditLog::class, $audit);
        $this->assertSame('onboarding_debt_reminder', $audit->payload['email_type']);

        $this->assertInstanceOf(TemplatedEmail::class, $this->findSentEmail('Dluh z předchozí smlouvy — 16 560 Kč'));
    }

    public function testRejectsOrderWithoutDebt(): void
    {
        [$order] = $this->createTerminatedContractWithDebt(0);
        $this->entityManager->flush();
        $orderId = $order->id->toRfc4122();

        $this->loginAsAdmin();
        $this->client->request('POST', $this->url($order));

        $this->assertResponseRedirects('/portal/admin/orders/'.$orderId);
        $this->assertNull($this->findManualEmailAuditRow($orderId));
        $this->assertSame([], $this->findSentEmails('Výzva k úhradě dluhu'));

        $this->client->followRedirect();
        $this->assertSelectorTextContains('body', 'nemá evidovaný dluh');
    }

    public function testDetailPageShowsButtonOnlyWithDebt(): void
    {
        [$withDebt] = $this->createTerminatedContractWithDebt(11667);
        [$withoutDebt] = $this->createTerminatedContractWithDebt(0, 'STL2');
        $this->entityManager->flush();

        $this->loginAsAdmin();

        $this->client->request('GET', '/portal/admin/orders/'.$withDebt->id->toRfc4122());
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', self::BUTTON_LABEL);

        $this->client->request('GET', '/portal/admin/orders/'.$withoutDebt->id->toRfc4122());
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextNotContains('body', self::BUTTON_LABEL);
    }

    private function url(Order $order): string
    {
        return '/portal/admin/orders/'.$order->id->toRfc4122().'/send-debt-reminder';
    }

    private function loginAsAdmin(): void
    {
        $this->client->loginUser($this->findUserByEmail('admin@example.com'), 'main');
    }

    /**
     * @return array{0: Order, 1: Contract}
     */
    private function createTerminatedContractWithDebt(int $debtInHaler, string $storageNumber = 'STL1'): array
    {
        $now = $this->clock->now();
        $tenant = $this->findUserByEmail('tenant@example.com');
        [$storage] = $this->createStorage($storageNumber);

        $order = new Order(
            id: Uuid::v7(),
            user: $tenant,
            storage: $storage,
            paymentFrequency: PaymentFrequency::MONTHLY,
            startDate: $now->modify('-2 months'),
            endDate: $now->modify('-2 months')->modify('+12 months'),
            firstPaymentPrice: 35000,
            expiresAt: $now->modify('+7 days'),
            createdAt: $now->modify('-2 months'),
        );
        $order->popEvents();
        $this->entityManager->persist($order);

        $contract = new Contract(
            id: Uuid::v7(),
            order: $order,
            user: $tenant,
            storage: $storage,
            startDate: $now->modify('-2 months'),
            endDate: $now->modify('-2 months')->modify('+12 months'),
            createdAt: $now->modify('-2 months'),
        );
        if ($debtInHaler > 0) {
            $contract->setOutstandingDebt($debtInHaler);
        }
        $contract->terminate($now, TerminationReason::PAYMENT_FAILURE);
        $contract->popEvents();
        $this->entityManager->persist($contract);

        return [$order, $contract];
    }

    private function createSignedOnboardingOrder(int $debtInHaler): Order
    {
        $now = $this->clock->now();
        [$storage] = $this->createStorage('ODB1');

        $order = new Order(
            id: Uuid::v7(),
            user: $this->findUserByEmail('tenant@example.com'),
            storage: $storage,
            paymentFrequency: PaymentFrequency::MONTHLY,
            startDate: $now->modify('first day of next month')->setTime(0, 0),
            endDate: $now->modify('first day of next month')->modify('+12 months')->modify('-1 day')->setTime(0, 0),
            firstPaymentPrice: 35000,
            expiresAt: $now->modify('+30 days'),
            createdAt: $now->modify('-7 days'),
        );
        $order->markAsAdminCreated();
        $order->setOnboardingBillingTerms(35000, null);
        $order->setOnboardingDebt($debtInHaler);
        $order->attachSignature('signatures/odb.png', SigningMethod::TYPED, 'Jan Novák', null, 'Praha', $now);
        $order->acceptTerms($now);
        $order->reserve($now);
        $order->popEvents();
        $this->entityManager->persist($order);

        return $order;
    }

    /**
     * @return array{0: Storage}
     */
    private function createStorage(string $number): array
    {
        $now = $this->clock->now();

        $place = new Place(
            id: Uuid::v7(),
            name: 'Debt-reminder place '.$number,
            address: 'Testovací 1',
            city: 'Praha',
            postalCode: '110 00',
            description: null,
            createdAt: $now,
        );
        $this->entityManager->persist($place);

        $storageType = new StorageType(
            id: Uuid::v7(),
            place: $place,
            name: 'Debt-reminder type',
            innerWidth: 100,
            innerHeight: 100,
            innerLength: 100,
            defaultPricePerWeek: 10000,
            defaultPricePerMonth: 35000,
            defaultPricePerMonthLongTerm: 35000,
            defaultPricePerYear: 35000 * 12,
            createdAt: $now,
        );
        $this->entityManager->persist($storageType);

        $storage = new Storage(
            id: Uuid::v7(),
            number: $number,
            coordinates: ['x' => 0, 'y' => 0, 'width' => 100, 'height' => 100, 'rotation' => 0],
            storageType: $storageType,
            place: $place,
            createdAt: $now,
        );
        $this->entityManager->persist($storage);

        return [$storage];
    }

    private function findSentEmail(string $subject): ?TemplatedEmail
    {
        return $this->findSentEmails($subject)[0] ?? null;
    }

    /**
     * @return list<TemplatedEmail> e-mails whose subject starts with $subjectPrefix
     */
    private function findSentEmails(string $subjectPrefix): array
    {
        $transport = static::getContainer()->get('test.messenger.transport.async');
        \assert($transport instanceof InMemoryTransport);

        $emails = [];
        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof SendEmailMessage) {
                $email = $message->getMessage();
                if ($email instanceof TemplatedEmail && str_starts_with((string) $email->getSubject(), $subjectPrefix)) {
                    $emails[] = $email;
                }
            }
        }

        return $emails;
    }

    private function findManualEmailAuditRow(string $orderId): ?AuditLog
    {
        $this->entityManager->clear();

        return $this->entityManager->createQueryBuilder()
            ->select('al')
            ->from(AuditLog::class, 'al')
            ->where('al.entityType = :entityType')
            ->andWhere('al.eventType = :eventType')
            ->andWhere('al.entityId = :entityId')
            ->setParameter('entityType', 'order')
            ->setParameter('eventType', 'admin_manual_email_sent')
            ->setParameter('entityId', $orderId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    private function findUserByEmail(string $email): User
    {
        $user = $this->entityManager->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u')
            ->where('u.email = :email')
            ->setParameter('email', $email)
            ->getQuery()
            ->getOneOrNullResult();
        \assert($user instanceof User);

        return $user;
    }
}
