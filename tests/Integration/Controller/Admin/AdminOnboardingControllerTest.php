<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\Admin;

use App\Entity\Contract;
use App\Entity\User;
use App\Enum\TerminationReason;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Access control for the admin onboarding page (which renders the
 * AdminOnboardingForm Live Component + its availability map, spec 071). The page
 * is ROLE_ADMIN only; everyone else is rejected.
 */
final class AdminOnboardingControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get('doctrine')->getManager();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        static::ensureKernelShutdown();
    }

    public function testAnonymousIsRedirectedToLogin(): void
    {
        $this->client->request('GET', '/portal/admin/onboarding');

        $this->assertResponseRedirects('/login');
    }

    public function testRegularUserIsForbidden(): void
    {
        $this->client->loginUser($this->findUserByEmail('user@example.com'), 'main');

        $this->client->request('GET', '/portal/admin/onboarding');

        $this->assertResponseStatusCodeSame(403);
    }

    public function testLandlordIsForbidden(): void
    {
        $this->client->loginUser($this->findUserByEmail('landlord@example.com'), 'main');

        $this->client->request('GET', '/portal/admin/onboarding');

        $this->assertResponseStatusCodeSame(403);
    }

    public function testAdminCanLoad(): void
    {
        $this->client->loginUser($this->findUserByEmail('admin@example.com'), 'main');

        $this->client->request('GET', '/portal/admin/onboarding');

        $this->assertResponseIsSuccessful();
        // The map itself only renders after a place + type are picked; the live
        // component root is always present.
        self::assertSelectorExists('[data-controller~="admin-onboarding-bridge"]');
    }

    public function testRenewalModeIsPrefilledFromTheTerminatedRental(): void
    {
        $this->client->loginUser($this->findUserByEmail('admin@example.com'), 'main');
        $contract = $this->findPaymentFailureContract();

        $this->client->request('GET', '/portal/admin/onboarding?obnovit='.$contract->order->id->toRfc4122());

        $this->assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Obnovení pronájmu');
        self::assertSelectorExists('[data-renewal-banner]');
        self::assertSelectorTextContains('[data-renewal-banner]', '3 500 Kč');
        self::assertInputValueSame('admin_onboarding_form[email]', $contract->user->email);
        self::assertInputValueSame('admin_onboarding_form[debtAmountInCzk]', '3500');
    }

    public function testLandlordCannotOpenRenewal(): void
    {
        $this->client->loginUser($this->findUserByEmail('landlord@example.com'), 'main');

        $this->client->request('GET', '/portal/admin/onboarding?obnovit='.$this->findPaymentFailureContract()->order->id->toRfc4122());

        $this->assertResponseStatusCodeSame(403);
    }

    public function testRenewalOfUnknownOrderIs404(): void
    {
        $this->client->loginUser($this->findUserByEmail('admin@example.com'), 'main');

        $this->client->request('GET', '/portal/admin/onboarding?obnovit='.Uuid::v7()->toRfc4122());

        $this->assertResponseStatusCodeSame(404);
    }

    public function testRenewalOfARunningRentalRedirectsBackWithError(): void
    {
        $this->client->loginUser($this->findUserByEmail('admin@example.com'), 'main');
        $running = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->where('c.terminatedAt IS NULL')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        \assert($running instanceof Contract);
        $orderId = $running->order->id->toRfc4122();

        $this->client->request('GET', '/portal/admin/onboarding?obnovit='.$orderId);

        $this->assertResponseRedirects('/portal/admin/orders/'.$orderId);
    }

    private function findPaymentFailureContract(): Contract
    {
        $contract = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(Contract::class, 'c')
            ->where('c.terminationReason = :reason')
            ->setParameter('reason', TerminationReason::PAYMENT_FAILURE)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        \assert($contract instanceof Contract, 'Fixtures carry a contract terminated for non-payment.');

        return $contract;
    }

    private function findUserByEmail(string $email): User
    {
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
        \assert($user instanceof User, sprintf('User with email "%s" not found in fixtures', $email));

        return $user;
    }
}
