<?php

declare(strict_types=1);

namespace App\Event;

use App\Enum\BillingMode;
use App\Enum\UserRole;
use App\Repository\ContractRepository;
use App\Repository\UserRepository;
use App\Service\ContractService;
use App\Service\OrderStatusUrlGenerator;
use App\Service\Payment\QrPaymentGenerator;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;

#[AsMessageHandler]
final readonly class SendPaymentDefaultEmailHandler
{
    public function __construct(
        private ContractRepository $contractRepository,
        private UserRepository $userRepository,
        private MailerInterface $mailer,
        private OrderStatusUrlGenerator $statusUrlGenerator,
        private QrPaymentGenerator $qrPaymentGenerator,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ContractTerminatedDueToPaymentFailure $event): void
    {
        $contract = $this->contractRepository->get($event->contractId);
        $tenant = $contract->user;
        $storage = $contract->storage;
        $storageType = $storage->storageType;
        $place = $storage->getPlace();
        $debtCzk = $event->outstandingDebtAmount / 100;
        $isCardPayment = BillingMode::AUTO_RECURRING === $contract->billingMode;
        // ContractService::terminateContract assigns a VS whenever a debt is recorded.
        $variableSymbol = $contract->order->variableSymbol;

        // Email to tenant
        $tenantEmail = (new TemplatedEmail())
            ->from(new Address('noreply@fajnesklady.cz', 'Fajnesklady.cz'))
            ->to(new Address($tenant->email, $tenant->fullName))
            ->subject('Smlouva ukončena z důvodu neuhrazení platby - Fajnesklady.cz')
            ->htmlTemplate('email/payment_default_tenant.html.twig')
            ->context([
                'name' => $tenant->fullName,
                'placeName' => $place->name,
                'storageType' => $storageType->name,
                'storageNumber' => $storage->number,
                'outstandingDebt' => $debtCzk,
                'hasDebt' => $event->outstandingDebtAmount > 0,
                'isCardPayment' => $isCardPayment,
                // Exact amount (2 decimals) so the text and the QR always agree.
                'debtAmountCzk' => number_format($event->outstandingDebtAmount / 100, 2, ',', ' '),
                'bankAccount' => $this->qrPaymentGenerator->getBankAccountFormatted(),
                'variableSymbol' => $variableSymbol,
                'qrCodeDataUri' => null !== $variableSymbol && $event->outstandingDebtAmount > 0
                    ? $this->qrPaymentGenerator->generateImageUrl($variableSymbol, $event->outstandingDebtAmount)
                    : null,
                'terminatedAt' => $contract->terminatedAt,
                'vacateDays' => ContractService::VACATE_PERIOD_DAYS,
                'statusUrl' => $this->statusUrlGenerator->generate($contract->order),
            ]);

        $tenantEmail->getHeaders()->addTextHeader('X-Order-Id', $contract->order->id->toRfc4122());

        try {
            $this->mailer->send($tenantEmail);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to send payment default email to tenant', [
                'contract_id' => $event->contractId->toRfc4122(),
                'exception' => $e,
            ]);
        }

        // Email to all admins
        $admins = $this->userRepository->findByRole(UserRole::ADMIN);

        foreach ($admins as $admin) {
            $adminEmail = (new TemplatedEmail())
                ->from(new Address('noreply@fajnesklady.cz', 'Fajnesklady.cz'))
                ->to(new Address($admin->email, $admin->fullName))
                ->subject(sprintf('DLUH: Smlouva ukončena - %s, dluh %.2f Kč', $tenant->fullName, $debtCzk))
                ->htmlTemplate('email/payment_default_admin.html.twig')
                ->context([
                    'adminName' => $admin->fullName,
                    'tenantName' => $tenant->fullName,
                    'tenantEmail' => $tenant->email,
                    'tenantPhone' => $tenant->phone,
                    'placeName' => $place->name,
                    'storageType' => $storageType->name,
                    'storageNumber' => $storage->number,
                    'outstandingDebt' => $debtCzk,
                    'hasDebt' => $event->outstandingDebtAmount > 0,
                    'isCardPayment' => $isCardPayment,
                    // Last paid day, not the raw (first-unpaid-day) value.
                    'paidThroughDate' => $contract->displayPaidUntil() ?? $contract->paidThroughDate,
                    'terminatedAt' => $contract->terminatedAt,
                ]);

            $adminEmail->getHeaders()->addTextHeader('X-Order-Id', $contract->order->id->toRfc4122());

            try {
                $this->mailer->send($adminEmail);
            } catch (\Throwable $e) {
                $this->logger->error('Failed to send payment default email to admin', [
                    'contract_id' => $event->contractId->toRfc4122(),
                    'admin_email' => $admin->email,
                    'exception' => $e,
                ]);
            }
        }
    }
}
