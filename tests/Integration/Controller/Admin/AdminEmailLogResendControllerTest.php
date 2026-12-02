<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\Admin;

use App\Entity\AuditLog;
use App\Entity\EmailLog;
use App\Entity\User;
use App\Enum\EmailLogStatus;
use App\Service\EmailLogger;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Mime\Email;
use Symfony\Component\Uid\Uuid;

class AdminEmailLogResendControllerTest extends WebTestCase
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
        $log = $this->createLog();

        $this->client->request('POST', $this->url($log));

        $this->assertResponseRedirects('/login');
    }

    public function testDeniedForNonAdminUser(): void
    {
        $log = $this->createLog();

        $this->client->loginUser($this->findUserByEmail('user@example.com'), 'main');
        $this->client->request('POST', $this->url($log));

        $this->assertResponseStatusCodeSame(403);
    }

    public function testDeniedForLandlord(): void
    {
        $log = $this->createLog();

        $this->client->loginUser($this->findUserByEmail('landlord@example.com'), 'main');
        $this->client->request('POST', $this->url($log));

        $this->assertResponseStatusCodeSame(403);
    }

    public function testReturns404ForUnknownLog(): void
    {
        $this->loginAsAdmin();
        $this->client->request('POST', '/portal/admin/email-log/'.Uuid::v7()->toRfc4122().'/resend');

        $this->assertResponseStatusCodeSame(404);
    }

    public function testResendsVerbatimCopyToOriginalRecipients(): void
    {
        $orderId = Uuid::v7();
        $log = $this->createLog(orderId: $orderId);
        $logId = $log->id->toRfc4122();

        $this->loginAsAdmin();
        $this->client->request('POST', $this->url($log));

        $this->assertResponseRedirects('/portal/admin/email-log/'.$logId);

        $emails = $this->queuedEmails();
        $this->assertCount(1, $emails);
        $email = $emails[0];
        $this->assertSame('Platba je po splatnosti — Fajnesklady.cz', $email->getSubject());
        $this->assertSame('<p>Zaplaťte prosím 117 Kč</p>', $email->getHtmlBody());
        $this->assertSame('veronika@example.com', $email->getTo()[0]->getAddress());
        $this->assertSame('Veronika', $email->getTo()[0]->getName());
        $this->assertSame('noreply@fajnesklady.cz', $email->getFrom()[0]->getAddress());
        // Linked to the order and labelled like the original once the worker logs it.
        $this->assertSame($orderId->toRfc4122(), $email->getHeaders()->get('X-Order-Id')?->getBodyAsString());
        $this->assertSame('email/manual_billing_payment_due_today', $email->getHeaders()->get(EmailLogger::TEMPLATE_HEADER)?->getBodyAsString());

        $audit = $this->findResendAuditRow($orderId);
        $this->assertInstanceOf(AuditLog::class, $audit);
        $this->assertSame('resend', $audit->payload['email_type']);
        $this->assertSame($logId, $audit->payload['email_log_id']);
        $this->assertSame('email/manual_billing_payment_due_today', $audit->payload['template']);
    }

    public function testRefusesLogWithAttachments(): void
    {
        $log = $this->createLog(attachments: [
            ['name' => 'faktura.pdf', 'sizeBytes' => 1234, 'mimeType' => 'application/pdf'],
        ]);

        $this->loginAsAdmin();
        $this->client->request('POST', $this->url($log));

        $this->assertResponseRedirects('/portal/admin/email-log/'.$log->id->toRfc4122());
        $this->assertSame([], $this->queuedEmails());

        $this->client->followRedirect();
        $this->assertSelectorTextContains('body', 'nelze znovu odeslat');
        $this->assertSelectorNotExists('form[action$="/resend"]');
    }

    public function testDetailPageOffersResend(): void
    {
        $log = $this->createLog(orderId: Uuid::v7());

        $this->loginAsAdmin();
        $this->client->request('GET', '/portal/admin/email-log/'.$log->id->toRfc4122());

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('form[action="'.$this->url($log).'"]');
        $this->assertSelectorTextContains('body', 'detailu objednávky');
    }

    private function url(EmailLog $log): string
    {
        return '/portal/admin/email-log/'.$log->id->toRfc4122().'/resend';
    }

    private function loginAsAdmin(): void
    {
        $this->client->loginUser($this->findUserByEmail('admin@example.com'), 'main');
    }

    /**
     * @param ?list<array{name: string, sizeBytes: int, mimeType: string}> $attachments
     */
    private function createLog(?Uuid $orderId = null, ?array $attachments = null): EmailLog
    {
        $log = new EmailLog(
            id: Uuid::v7(),
            attemptedAt: $this->clock->now()->modify('-5 days'),
            status: EmailLogStatus::SENT,
            errorMessage: null,
            fromEmail: 'noreply@fajnesklady.cz',
            fromName: 'Fajnesklady.cz',
            toAddresses: [['email' => 'veronika@example.com', 'name' => 'Veronika']],
            ccAddresses: null,
            bccAddresses: null,
            replyToAddresses: null,
            subject: 'Platba je po splatnosti — Fajnesklady.cz',
            htmlBody: '<p>Zaplaťte prosím 117 Kč</p>',
            textBody: null,
            templateName: 'email/manual_billing_payment_due_today',
            attachments: $attachments,
            messageId: null,
            orderId: $orderId,
        );

        $this->entityManager->persist($log);
        $this->entityManager->flush();

        return $log;
    }

    /**
     * @return list<Email>
     */
    private function queuedEmails(): array
    {
        $transport = static::getContainer()->get('test.messenger.transport.async');
        \assert($transport instanceof InMemoryTransport);

        $emails = [];
        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof SendEmailMessage && $message->getMessage() instanceof Email) {
                $emails[] = $message->getMessage();
            }
        }

        return $emails;
    }

    private function findResendAuditRow(Uuid $orderId): ?AuditLog
    {
        $this->entityManager->clear();

        return $this->entityManager->createQueryBuilder()
            ->select('al')
            ->from(AuditLog::class, 'al')
            ->where('al.orderId = :orderId')
            ->andWhere('al.eventType = :eventType')
            ->setParameter('orderId', $orderId)
            ->setParameter('eventType', 'admin_manual_email_sent')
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
