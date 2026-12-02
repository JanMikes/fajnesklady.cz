<?php

declare(strict_types=1);

namespace App\Command;

use App\Exception\EmailLogNotResendable;
use App\Service\AuditLogger;
use App\Service\EmailLogger;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

#[AsMessageHandler]
final readonly class ResendLoggedEmailHandler
{
    public function __construct(
        private MailerInterface $mailer,
        private AuditLogger $auditLogger,
    ) {
    }

    public function __invoke(ResendLoggedEmailCommand $command): void
    {
        $log = $command->emailLog;

        if (!$log->canBeResent()) {
            throw EmailLogNotResendable::withId($log->id);
        }

        $email = (new Email())
            ->from(new Address($log->fromEmail, $log->fromName ?? ''))
            ->to(...self::addresses($log->toAddresses))
            ->subject($log->subject);

        if (null !== $log->ccAddresses) {
            $email->cc(...self::addresses($log->ccAddresses));
        }
        if (null !== $log->bccAddresses) {
            $email->bcc(...self::addresses($log->bccAddresses));
        }
        if (null !== $log->replyToAddresses) {
            $email->replyTo(...self::addresses($log->replyToAddresses));
        }
        if (null !== $log->htmlBody) {
            $email->html($log->htmlBody);
        }
        if (null !== $log->textBody) {
            $email->text($log->textBody);
        }

        // Keep the resend on the order's e-mail list and labelled like the
        // original. The template header is internal: EmailLogger strips it
        // before the message leaves.
        if (null !== $log->orderId) {
            $email->getHeaders()->addTextHeader('X-Order-Id', $log->orderId->toRfc4122());
        }
        if (null !== $log->templateName) {
            $email->getHeaders()->addTextHeader(EmailLogger::TEMPLATE_HEADER, $log->templateName);
        }

        // Audit BEFORE the send: this handler's transaction is the only flush.
        $this->auditLogger->log(
            entityType: null !== $log->orderId ? 'order' : 'email_log',
            entityId: null !== $log->orderId ? $log->orderId->toRfc4122() : $log->id->toRfc4122(),
            eventType: null !== $log->orderId ? 'admin_manual_email_sent' : 'resent',
            payload: [
                'email_type' => 'resend',
                'email_log_id' => $log->id->toRfc4122(),
                'template' => $log->templateName,
                'original_attempted_at' => $log->attemptedAt->format(\DATE_ATOM),
            ],
            orderId: $log->orderId,
        );

        $this->mailer->send($email);
    }

    /**
     * @param list<array{email: string, name: ?string}> $addresses
     *
     * @return list<Address>
     */
    private static function addresses(array $addresses): array
    {
        return array_map(
            static fn (array $address): Address => new Address($address['email'], $address['name'] ?? ''),
            $addresses,
        );
    }
}
