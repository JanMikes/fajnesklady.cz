<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\Portal;

use App\Entity\BankTransaction;
use App\Entity\Order;
use App\Entity\User;
use App\Repository\ContractRepository;
use App\Service\Order\OrderStatusBadge;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class GlobalSearchControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get('doctrine')->getManager();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        static::ensureKernelShutdown();
    }

    public function testUnauthenticatedIsRedirectedToLogin(): void
    {
        $this->client->request('GET', '/portal/hledat?q=A1');

        $this->assertResponseRedirects();
        $this->assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testTenantIsDenied(): void
    {
        $this->loginAs('tenant@example.com');

        $this->client->request('GET', '/portal/hledat?q=A1');

        $this->assertResponseStatusCodeSame(403);
    }

    public function testTooShortQueryReturnsNoGroups(): void
    {
        $this->loginAs('admin@example.com');

        $data = $this->search('a');

        $this->assertSame([], $data['groups']);
        $this->assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    public function testExactStorageNumberLeadsTheResults(): void
    {
        $this->loginAs('landlord@example.com');

        $data = $this->search('a1');

        $this->assertSame('storages', $data['groups'][0]['key']);
        $first = $data['groups'][0]['hits'][0];
        $this->assertSame('Jednotka A1', $first['title']);
        // Free unit → opens the unit itself.
        $this->assertMatchesRegularExpression('#^/portal/storages/[0-9a-f-]{36}/edit$#', $first['url']);
    }

    public function testOccupiedStorageOpensItsRunningOrder(): void
    {
        $this->loginAs('landlord@example.com');

        $hit = $this->findHit($this->search('B3'), 'storages', 'Jednotka B3');

        $this->assertNotNull($hit);
        $this->assertMatchesRegularExpression('#^/portal/landlord/orders/[0-9a-f-]{36}$#', $hit['url']);
        $this->assertStringContainsString('Nájemce:', (string) $hit['meta']);
    }

    public function testStorageBadgeFollowsTheEffectiveOccupancy(): void
    {
        $this->loginAs('landlord@example.com');

        $expected = [
            'A4' => 'Blokovaná', // maintenance window around MockClock
            'B1' => 'Volná',     // free today, reservation starts in +7 days
            'B3' => 'Obsazená',  // active contract
            'D1' => 'Volná',     // only cancelled history
        ];
        foreach ($expected as $number => $badge) {
            $hit = $this->findHit($this->search($number), 'storages', 'Jednotka '.$number);
            $this->assertNotNull($hit, $number);
            $this->assertSame($badge, $hit['badge'], $number);
        }

        $upcoming = $this->findHit($this->search('B1'), 'storages', 'Jednotka B1');
        \assert(null !== $upcoming);
        $this->assertStringStartsWith('Rezervováno od ', (string) $upcoming['meta']);
    }

    public function testLandlordDoesNotSeeAnotherLandlordsStorageEvenAtTheSamePlace(): void
    {
        // Z1 sits at landlord's Praha Centrum but is owned by landlord2.
        $this->loginAs('landlord@example.com');
        $this->assertNull($this->findHit($this->search('Z1'), 'storages', 'Jednotka Z1'));
        $this->assertNull($this->findHit($this->search('O2'), 'storages', 'Jednotka O2'));

        $this->loginAs('landlord2@example.com');
        $this->assertNotNull($this->findHit($this->search('Z1'), 'storages', 'Jednotka Z1'));

        $this->loginAs('admin@example.com');
        $this->assertNotNull($this->findHit($this->search('O2'), 'storages', 'Jednotka O2'));
    }

    public function testLandlordOnlyFindsCustomersWithOrdersOnTheirStorages(): void
    {
        // user@example.com only rents from landlord (B3, C1, E1).
        $this->loginAs('landlord2@example.com');
        $data = $this->search('user@example.com');
        $this->assertSame([], $this->groupHits($data, 'customers'));
        $this->assertSame([], $this->groupHits($data, 'orders'));

        $this->loginAs('landlord@example.com');
        $customers = $this->groupHits($this->search('user@example.com'), 'customers');
        $this->assertCount(1, $customers);
        // Landlords have no customer page — the hit opens the customer's newest order.
        $this->assertMatchesRegularExpression('#^/portal/landlord/orders/[0-9a-f-]{36}$#', $customers[0]['url']);
    }

    public function testAdminCustomerHitOpensTheUserPage(): void
    {
        $this->loginAs('admin@example.com');

        $customers = $this->groupHits($this->search('user@example.com'), 'customers');

        $this->assertNotEmpty($customers);
        $this->assertMatchesRegularExpression('#^/portal/users/[0-9a-f-]{36}$#', $customers[0]['url']);
    }

    public function testVariableSymbolFindsTheOrderWithRoleSpecificLink(): void
    {
        $this->loginAs('admin@example.com');
        $data = $this->search('7800000001');
        $this->assertSame('orders', $data['groups'][0]['key']);
        $this->assertMatchesRegularExpression('#^/portal/admin/orders/[0-9a-f-]{36}$#', $data['groups'][0]['hits'][0]['url']);
        $this->assertStringContainsString('VS 7800000001', (string) $data['groups'][0]['hits'][0]['meta']);

        $this->loginAs('landlord@example.com');
        $data = $this->search('7800000001');
        $this->assertSame('orders', $data['groups'][0]['key']);
        $this->assertMatchesRegularExpression('#^/portal/landlord/orders/[0-9a-f-]{36}$#', $data['groups'][0]['hits'][0]['url']);

        $this->loginAs('landlord2@example.com');
        $this->assertSame([], $this->groupHits($this->search('7800000001'), 'orders'));
    }

    public function testOrderNumberPrefixFindsTheOrder(): void
    {
        $this->loginAs('admin@example.com');
        $orders = $this->groupHits($this->search('7800000001'), 'orders');
        \assert([] !== $orders);
        $shortId = strtolower(substr($orders[0]['id'], 0, 8));

        // The displayed number is the UUIDv7 time prefix, so orders created
        // within the same ~65 s (all fixtures) share it: every hit carries it…
        $byNumber = $this->groupHits($this->search(strtoupper($shortId)), 'orders');
        $this->assertNotEmpty($byNumber);
        foreach ($byNumber as $hit) {
            $this->assertStringContainsString('Č. '.strtoupper($shortId), (string) $hit['meta']);
        }

        // …and a second token (here the storage number) narrows it down.
        $narrowed = $this->groupHits($this->search(strtoupper($shortId).' X2'), 'orders');
        $this->assertSame([$orders[0]['id']], array_column($narrowed, 'id'));
    }

    public function testPastedOrderLinkOpensThatOrderFirst(): void
    {
        $this->loginAs('admin@example.com');
        $order = $this->groupHits($this->search('7800000001'), 'orders')[0] ?? null;
        \assert(null !== $order);

        $data = $this->search('http://localhost/portal/admin/orders/'.$order['id']);

        $this->assertSame('orders', $data['groups'][0]['key']);
        $this->assertSame($order['id'], $data['groups'][0]['hits'][0]['id']);
    }

    public function testContractNumberFindsItsOrder(): void
    {
        $this->loginAs('admin@example.com');
        $order = $this->groupHits($this->search('7800000001'), 'orders')[0] ?? null;
        \assert(null !== $order);
        $contractId = (string) $this->entityManager->getConnection()->fetchOne(
            'SELECT id::text FROM contract WHERE order_id = :id',
            ['id' => $order['id']],
        );

        $data = $this->search(strtoupper($contractId));

        $this->assertSame($order['id'], $data['groups'][0]['hits'][0]['id']);
        $this->assertStringContainsString('Smlouva '.strtoupper(substr($contractId, 0, 8)), (string) $data['groups'][0]['hits'][0]['meta']);
    }

    public function testPastedIdsRespectLandlordScope(): void
    {
        $storageId = (string) $this->entityManager->getConnection()->fetchOne("SELECT id::text FROM storage WHERE number = 'Z1'");
        $userId = (string) $this->entityManager->getConnection()->fetchOne("SELECT id::text FROM users WHERE email = 'user@example.com'");

        $this->loginAs('landlord@example.com');
        $this->assertSame([], $this->search($storageId)['groups']);
        $customers = $this->groupHits($this->search($userId), 'customers');
        $this->assertCount(1, $customers);
        $this->assertSame($userId, $customers[0]['id']);

        $this->loginAs('landlord2@example.com');
        $this->assertSame('Jednotka Z1', $this->search($storageId)['groups'][0]['hits'][0]['title']);
        $this->assertSame([], $this->search($userId)['groups']);
    }

    public function testPhoneTypedWithSpacesMatchesAsOneNumber(): void
    {
        // landlord@example.com has phone +420777123456.
        $this->loginAs('admin@example.com');

        $customers = $this->groupHits($this->search('777 123 456'), 'customers');

        $subtitles = implode("\n", array_map(static fn (array $hit): string => (string) $hit['subtitle'], $customers));
        $this->assertStringContainsString('landlord@example.com', $subtitles);
    }

    public function testCompanyCustomerIsFoundByPartialCaseInsensitiveName(): void
    {
        // tenant@example.com orders as "Skladová Eva s.r.o.".
        foreach (['admin@example.com', 'landlord@example.com'] as $viewer) {
            $this->loginAs($viewer);

            foreach (['skladov', 'SKLADOVA', 'Skladová Ev'] as $query) {
                $customers = $this->groupHits($this->search($query), 'customers');
                $this->assertContains('Skladová Eva s.r.o.', array_column($customers, 'title'), $viewer.' / '.$query);
            }
        }
    }

    public function testAdminFindsBankTransactionsBySenderVsAndAmount(): void
    {
        $this->persistBankTransaction('Jaroslav Převodník', '5550001', 123400);

        $this->loginAs('admin@example.com');

        foreach (['prevodnik', '5550001', '1 234', '1234 Kč'] as $query) {
            $bank = $this->groupHits($this->search($query), 'bank');
            $this->assertNotEmpty($bank, $query);
            $this->assertSame('1 234 Kč · Jaroslav Převodník', $bank[0]['title'], $query);
            $this->assertSame('Nespárováno', $bank[0]['badge']);
            $this->assertMatchesRegularExpression('~^/portal/admin/bankovni-platby#tx-[0-9a-f-]{36}$~', (string) $bank[0]['url']);
        }
    }

    public function testLandlordNeverSeesBankTransactions(): void
    {
        $this->persistBankTransaction('Jaroslav Převodník', '5550001', 123400);

        $this->loginAs('landlord@example.com');

        $this->assertSame([], $this->groupHits($this->search('prevodnik'), 'bank'));
        $this->assertSame([], $this->groupHits($this->search('5550001'), 'bank'));
    }

    public function testStaffAccountsCarryARoleBadge(): void
    {
        $this->loginAs('admin@example.com');

        $hit = $this->groupHits($this->search('landlord2@example.com'), 'customers')[0] ?? null;
        $this->assertNotNull($hit);
        $this->assertStringContainsString('landlord2@example.com', (string) $hit['subtitle']);
        $this->assertSame('Pronajímatel', $hit['badge']);
        $this->assertStringNotContainsString('0 objednávek', (string) $hit['meta']);
    }

    public function testCappedGroupsReportTotalsAndListLinkForAdminOnly(): void
    {
        $this->loginAs('admin@example.com');
        $data = $this->search('example.com');
        $customers = $this->group($data, 'customers');
        $this->assertNotNull($customers);
        $this->assertGreaterThan(count($customers['hits']), $customers['total']);
        $this->assertSame('/portal/users?q=example.com', $customers['moreUrl']);

        // Landlords have no searchable list pages.
        $this->loginAs('landlord@example.com');
        $orders = $this->group($this->search('praha'), 'orders');
        $this->assertNotNull($orders);
        $this->assertNull($orders['moreUrl']);
    }

    public function testOrderBadgeIsTheContractStateLikeTheOrderList(): void
    {
        $this->loginAs('admin@example.com');
        $hits = $this->groupHits($this->search('example'), 'orders');
        $this->assertNotEmpty($hits);

        $em = $this->entityManager;
        $badges = static::getContainer()->get(OrderStatusBadge::class);
        $contracts = static::getContainer()->get(ContractRepository::class);
        foreach ($hits as $hit) {
            $order = $em->find(Order::class, $hit['id']);
            $this->assertNotNull($order);
            $expected = $badges->resolve($order);
            $this->assertSame($expected['label'], $hit['badge'], $hit['id']);

            // A completed order with a running contract never reads "Dokončeno".
            $contract = $contracts->findByOrder($order);
            if (null !== $contract && !$contract->isTerminated()) {
                $this->assertNotSame('Dokončeno', $hit['badge'], $hit['id']);
            }
            // Debt is flagged like in the admin order list.
            if (null !== $contract && ($contract->outstandingDebtAmount ?? 0) > 0) {
                $this->assertContains('red', array_column($hit['flags'], 'tone'), $hit['id']);
            }
        }
    }

    public function testSearchIsDiacriticsInsensitiveAndTokensAreAnded(): void
    {
        $this->loginAs('landlord@example.com');

        // Place "Sklad Praha - Jiznimesto" is found by the accented "Jižní".
        $places = $this->groupHits($this->search('Jižní'), 'places');
        $this->assertNotEmpty($places);
        $this->assertSame('Sklad Praha - Jiznimesto', $places[0]['title']);

        // Both tokens must match: no place is in both Praha and Ostrava.
        $this->assertSame([], $this->groupHits($this->search('praha ostrava'), 'places'));
    }

    public function testLandlordOnlySeesPlacesTheyOperate(): void
    {
        $this->loginAs('landlord@example.com');
        $this->assertSame([], $this->groupHits($this->search('Ostrava'), 'places'));

        $this->loginAs('admin@example.com');
        $this->assertNotEmpty($this->groupHits($this->search('Ostrava'), 'places'));
    }

    public function testLikeWildcardsAreTreatedLiterally(): void
    {
        $this->loginAs('admin@example.com');

        $data = $this->search('%%');

        $this->assertResponseIsSuccessful();
        $this->assertSame([], $data['groups']);
    }

    public function testPaletteIsRenderedForLandlordAndAdminButNotForTenant(): void
    {
        $this->loginAs('landlord@example.com');
        $this->client->request('GET', '/portal/dashboard');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('data-controller="global-search"', (string) $this->client->getResponse()->getContent());

        $this->loginAs('admin@example.com');
        $this->client->request('GET', '/portal/dashboard');
        $body = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('data-controller="global-search"', $body);
        // Admin gets admin-only navigation shortcuts in the palette.
        $this->assertStringContainsString('Po splatnosti', $body);

        $this->loginAs('tenant@example.com');
        $this->client->request('GET', '/portal/objednavky');
        $this->assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        $this->assertStringNotContainsString('data-controller="global-search"', $body);
        $this->assertStringNotContainsString('fs:global-search', $body);
    }

    /**
     * @return array{query: string, groups: list<array{key: string, label: string, hits: list<array<string, string|null>>}>}
     */
    private function search(string $query): array
    {
        $this->client->request('GET', '/portal/hledat', ['q' => $query]);
        $this->assertResponseIsSuccessful();

        /* @var array{query: string, groups: list<array{key: string, label: string, hits: list<array<string, string|null>>}>} */
        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array{groups: list<array{key: string, hits: list<array<string, string|null>>}>} $data
     *
     * @return list<array<string, string|null>>
     */
    private function groupHits(array $data, string $key): array
    {
        foreach ($data['groups'] as $group) {
            if ($group['key'] === $key) {
                return $group['hits'];
            }
        }

        return [];
    }

    /**
     * @param array{groups: list<array{key: string, hits: list<array<string, string|null>>}>} $data
     *
     * @return array<string, string|null>|null
     */
    private function findHit(array $data, string $key, string $title): ?array
    {
        foreach ($this->groupHits($data, $key) as $hit) {
            if ($hit['title'] === $title) {
                return $hit;
            }
        }

        return null;
    }

    /**
     * @param array{groups: list<array{key: string, hits: list<array<string, string|null>>, total?: int, moreUrl?: string|null}>} $data
     *
     * @return array{key: string, hits: list<array<string, string|null>>, total?: int, moreUrl?: string|null}|null
     */
    private function group(array $data, string $key): ?array
    {
        foreach ($data['groups'] as $group) {
            if ($group['key'] === $key) {
                return $group;
            }
        }

        return null;
    }

    private function persistBankTransaction(string $sender, string $variableSymbol, int $amountInHaler): void
    {
        $now = new \DateTimeImmutable('2025-06-14 10:00:00');
        $this->entityManager->persist(new BankTransaction(
            id: \Symfony\Component\Uid\Uuid::v7(),
            fioTransactionId: 'test-'.$variableSymbol,
            amount: $amountInHaler,
            currency: 'CZK',
            variableSymbol: $variableSymbol,
            senderAccountNumber: '123456789/0800',
            senderName: $sender,
            transactionDate: $now,
            comment: null,
            createdAt: $now,
        ));
        $this->entityManager->flush();
    }

    private function loginAs(string $email): void
    {
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
        \assert($user instanceof User);
        $this->client->loginUser($user, 'main');
    }
}
