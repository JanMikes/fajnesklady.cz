<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\Admin;

use App\Entity\AuditLog;
use App\Entity\Contract;
use App\Entity\ManualPaymentRequest;
use App\Entity\Order;
use App\Entity\Place;
use App\Entity\Storage;
use App\Entity\StorageType;
use App\Entity\User;
use App\Enum\BillingMode;
use App\Enum\PaymentFrequency;
use App\Repository\ManualPaymentRequestRepository;
use App\Service\Billing\ManualBillingReminderSchedule;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

class AdminOrderSendBillingReminderControllerTest extends WebTestCase
{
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
        [$order] = $this->createManualBillingOrder();
        $this->entityManager->flush();

        $this->client->request('POST', $this->url($order));

        $this->assertResponseRedirects('/login');
    }

    public function testDeniedForNonAdminUser(): void
    {
        [$order] = $this->createManualBillingOrder();
        $this->entityManager->flush();

        $this->client->loginUser($this->findUserByEmail('user@example.com'), 'main');
        $this->client->request('POST', $this->url($order));

        $this->assertResponseStatusCodeSame(403);
    }

    public function testSendPersistsAuditRow(): void
    {
        [$order] = $this->createManualBillingOrder();
        $this->entityManager->flush();
        $orderId = $order->id->toRfc4122();

        $this->client->loginUser($this->findUserByEmail('admin@example.com'), 'main');
        $this->client->request('POST', $this->url($order));

        $this->assertResponseRedirects('/portal/admin/orders/'.$orderId);

        // Regression: the audit row used to be persisted AFTER the event-bus
        // dispatch had already flushed, so it was silently lost every time.
        $auditLog = $this->findManualEmailAuditRow($orderId);
        $this->assertInstanceOf(AuditLog::class, $auditLog);
        $this->assertSame('billing_reminder', $auditLog->payload['email_type']);
    }

    public function testNoAuditRowWithoutPendingPaymentRequest(): void
    {
        [$order] = $this->createManualBillingOrder(withPendingRequest: false);
        $this->entityManager->flush();
        $orderId = $order->id->toRfc4122();

        $this->client->loginUser($this->findUserByEmail('admin@example.com'), 'main');
        $this->client->request('POST', $this->url($order));

        $this->assertResponseRedirects('/portal/admin/orders/'.$orderId);
        $this->assertNull($this->findManualEmailAuditRow($orderId));
    }

    public function testSendsForPastDueRequestWhosePeriodAlreadyEnded(): void
    {
        // E.g. a deadline extended past the period end: the request is still
        // unpaid but no longer the "current cycle" — the customer must still
        // be able to get the payment request again.
        [$order] = $this->createManualBillingOrder(periodStartOffset: '-40 days', periodEndOffset: '-10 days');
        $this->entityManager->flush();
        $orderId = $order->id->toRfc4122();

        $this->client->loginUser($this->findUserByEmail('admin@example.com'), 'main');
        $this->client->request('GET', '/portal/admin/orders/'.$orderId);
        $this->assertSelectorTextContains('body', 'Odeslat výzvu k platbě');

        $this->client->request('POST', $this->url($order));

        $this->assertResponseRedirects('/portal/admin/orders/'.$orderId);
        $auditLog = $this->findManualEmailAuditRow($orderId);
        $this->assertInstanceOf(AuditLog::class, $auditLog);
        $this->assertSame('billing_reminder', $auditLog->payload['email_type']);
    }

    /**
     * 2026-12-07: two rentals activated with their next period already inside
     * the request window, and nothing had requested it. The button said
     * "neexistuje žádná neuhrazená výzva" — the very situation it must fix.
     * With no request yet for the open period, it creates and sends the
     * INITIAL request.
     */
    public function testCreatesAndSendsTheRequestForAnOpenPeriodThatWasNeverRequested(): void
    {
        [$order, $contract] = $this->createManualBillingOrder(withPendingRequest: false);
        $contract->scheduleNextBilling($this->clock->now()->modify('+1 day')->setTime(0, 0), null);
        $this->entityManager->flush();
        $orderId = $order->id->toRfc4122();
        $contractId = $contract->id;

        $this->client->loginUser($this->findUserByEmail('admin@example.com'), 'main');
        $this->client->request('GET', '/portal/admin/orders/'.$orderId);
        $this->assertSelectorTextContains('body', 'Odeslat výzvu k platbě');

        $this->client->request('POST', $this->url($order));

        $this->assertResponseRedirects('/portal/admin/orders/'.$orderId);
        $this->assertInstanceOf(AuditLog::class, $this->findManualEmailAuditRow($orderId));

        $contract = $this->entityManager->find(Contract::class, $contractId);
        \assert($contract instanceof Contract);
        $requests = static::getContainer()->get(ManualPaymentRequestRepository::class)->findAllByContract($contract);
        $this->assertCount(1, $requests);
        $this->assertTrue($requests[0]->hasStageSent(ManualBillingReminderSchedule::STAGE_INITIAL));
    }

    public function testNoButtonAndNoRequestBeforeTheRequestWindowOpens(): void
    {
        [$order, $contract] = $this->createManualBillingOrder(withPendingRequest: false);
        $contract->scheduleNextBilling($this->clock->now()->modify('+20 days')->setTime(0, 0), null);
        $this->entityManager->flush();
        $orderId = $order->id->toRfc4122();

        $this->client->loginUser($this->findUserByEmail('admin@example.com'), 'main');
        $this->client->request('GET', '/portal/admin/orders/'.$orderId);
        $this->assertSelectorTextNotContains('body', 'Odeslat výzvu k platbě');

        $this->client->request('POST', $this->url($order));

        $this->assertResponseRedirects('/portal/admin/orders/'.$orderId);
        $this->assertNull($this->findManualEmailAuditRow($orderId));
    }

    private function url(Order $order): string
    {
        return '/portal/admin/orders/'.$order->id->toRfc4122().'/send-billing-reminder';
    }

    /**
     * @return array{0: Order, 1: Contract}
     */
    private function createManualBillingOrder(
        bool $withPendingRequest = true,
        string $periodStartOffset = '-1 day',
        string $periodEndOffset = '+29 days',
    ): array {
        $now = $this->clock->now();
        $tenant = $this->findUserByEmail('tenant@example.com');

        $place = new Place(
            id: Uuid::v7(),
            name: 'Billing-reminder place',
            address: 'Testovaci 1',
            city: 'Praha',
            postalCode: '110 00',
            description: null,
            createdAt: $now,
        );
        $this->entityManager->persist($place);

        $storageType = new StorageType(
            id: Uuid::v7(),
            place: $place,
            name: 'Billing-reminder type',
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
            number: 'BIL1',
            coordinates: ['x' => 0, 'y' => 0, 'width' => 100, 'height' => 100, 'rotation' => 0],
            storageType: $storageType,
            place: $place,
            createdAt: $now,
        );
        $this->entityManager->persist($storage);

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
        $contract->applyBillingMode(BillingMode::MANUAL_RECURRING);
        $contract->popEvents();
        $this->entityManager->persist($contract);

        if ($withPendingRequest) {
            $request = new ManualPaymentRequest(
                id: Uuid::v7(),
                contract: $contract,
                periodStart: $now->modify($periodStartOffset),
                periodEnd: $now->modify($periodEndOffset),
                amount: 35000,
                createdAt: $now,
            );
            $this->entityManager->persist($request);
        }

        return [$order, $contract];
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
