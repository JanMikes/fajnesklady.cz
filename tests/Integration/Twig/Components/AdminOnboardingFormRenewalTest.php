<?php

declare(strict_types=1);

namespace App\Tests\Integration\Twig\Components;

use App\Entity\AuditLog;
use App\Entity\Order;
use App\Entity\User;
use App\Tests\Integration\Support\CreatesTerminatedRentals;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The onboarding Live Component in rental-renewal mode: prefilled from the
 * terminated rental, the old unit preselected, and the submit carries the
 * renewal through to the handler and lands on the new order.
 */
final class AdminOnboardingFormRenewalTest extends KernelTestCase
{
    use CreatesTerminatedRentals;
    use InteractsWithLiveComponents;

    private EntityManagerInterface $entityManager;
    private ClockInterface $clock;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get('doctrine')->getManager();
        $this->clock = static::getContainer()->get(ClockInterface::class);
    }

    public function testRenewalSubmitCreatesLinkedOrderOnTheSameUnit(): void
    {
        $contract = $this->createTerminatedRental('form-renew');
        $previousOrderId = $contract->order->id;

        // The termination in setup wrote audit rows with PredictableIdentityProvider
        // ids; the live-component request resets that provider (kernel.reset) and
        // would hand the same ids out again. The setup's audit trail is irrelevant here.
        $this->entityManager->createQueryBuilder()
            ->delete(AuditLog::class, 'a')
            ->getQuery()
            ->execute();

        /** @var KernelBrowser $client */
        $client = static::getContainer()->get('test.client');
        $component = $this->createLiveComponent('AdminOnboardingForm', [
            'renewalOfOrderId' => $previousOrderId->toRfc4122(),
        ], $client)->actingAs($this->admin());
        $client->catchExceptions(true);

        $html = $component->render()->toString();
        self::assertStringContainsString('Obnovení pronájmu z objednávky', $html);
        self::assertStringContainsString('form-renew@test.com', $html);
        self::assertStringContainsString('Obnovit pronájem', $html);
        self::assertSame($contract->storage->id->toRfc4122(), $component->component()->storageId, 'The old unit is preselected.');

        // Form dates validate against the real wall clock (see AdminOnboardingFormSubmitTest).
        $component->submitForm(['admin_onboarding_form' => [
            'email' => 'form-renew@test.com',
            'firstName' => 'Renew',
            'lastName' => 'Tester',
            'phone' => '',
            'birthDate' => '1990-01-01',
            'companyName' => '',
            'companyId' => '',
            'companyVatId' => '',
            'billingStreet' => 'Hlavní 1',
            'billingCity' => 'Praha',
            'billingPostalCode' => '110 00',
            'addressOverride' => '1',
            'startDate' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
            'endDate' => (new \DateTimeImmutable('+60 days'))->format('Y-m-d'),
            'paymentMethod' => 'bank_transfer',
            'paymentFrequency' => 'monthly',
            'monthlyPriceMode' => 'custom',
            'customMonthlyPriceInCzk' => '1500',
            'paidThroughDate' => '',
            'variableSymbol' => '',
            'debtAmountInCzk' => '400',
        ]]);
        $component->call('submit');

        $response = $component->response();
        self::assertTrue($response->isRedirect(), 'Valid renewal must redirect, got: '.$response->getStatusCode());

        $renewal = $this->entityManager->createQueryBuilder()
            ->select('o')
            ->from(Order::class, 'o')
            ->where('o.renewalOf = :previous')
            ->setParameter('previous', $previousOrderId, 'uuid')
            ->getQuery()
            ->getOneOrNullResult();
        self::assertInstanceOf(Order::class, $renewal);
        self::assertSame('/portal/admin/orders/'.$renewal->id->toRfc4122(), $response->headers->get('Location'));
        self::assertSame(self::RENEWAL_DEBT, $renewal->onboardingDebtInHaler);
        self::assertTrue($renewal->storage->id->equals($contract->storage->id));
    }

    private function admin(): User
    {
        $admin = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'admin@example.com']);
        \assert($admin instanceof User);

        return $admin;
    }
}
