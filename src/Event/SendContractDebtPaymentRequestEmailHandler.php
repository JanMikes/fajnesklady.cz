<?php

declare(strict_types=1);

namespace App\Event;

use App\Repository\ContractRepository;
use App\Service\OrderStatusUrlGenerator;
use App\Service\Payment\QrPaymentGenerator;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;

/**
 * Payment instructions for the debt left on a terminated contract. The
 * termination e-mail (`payment_default_tenant`) only announces the debt; this
 * one carries the bank details. A transfer with the order's variable symbol is
 * allocated to CONTRACT_DEBT by PaymentAllocator, so it clears automatically.
 */
#[AsMessageHandler]
final readonly class SendContractDebtPaymentRequestEmailHandler
{
    public function __construct(
        private ContractRepository $contractRepository,
        private MailerInterface $mailer,
        private OrderStatusUrlGenerator $statusUrlGenerator,
        private QrPaymentGenerator $qrPaymentGenerator,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ContractDebtPaymentRequested $event): void
    {
        $contract = $this->contractRepository->get($event->contractId);

        $debtInHaler = (int) $contract->outstandingDebtAmount;
        if (!$contract->isTerminated() || $debtInHaler <= 0) {
            return;
        }

        $order = $contract->order;
        $user = $contract->user;
        $storage = $contract->storage;
        $place = $storage->getPlace();

        $email = (new TemplatedEmail())
            ->from(new Address('noreply@fajnesklady.cz', 'Fajnesklady.cz'))
            ->to(new Address($user->email, $user->fullName))
            ->subject(sprintf('Výzva k úhradě dluhu — %s Kč — Fajnesklady.cz', number_format($debtInHaler / 100, 2, ',', ' ')))
            ->htmlTemplate('email/contract_debt_payment_request.html.twig')
            ->context([
                'name' => $user->fullName,
                'placeName' => $place->name,
                'storageType' => $storage->storageType->name,
                'storageNumber' => $storage->number,
                'terminatedAt' => $contract->terminatedAt,
                // Exact amount (2 decimals) so the text and the QR always agree.
                'debtAmountCzk' => number_format($debtInHaler / 100, 2, ',', ' '),
                'bankAccount' => $this->qrPaymentGenerator->getBankAccountFormatted(),
                'variableSymbol' => $order->variableSymbol,
                'qrCodeDataUri' => null !== $order->variableSymbol
                    ? $this->qrPaymentGenerator->generateImageUrl($order->variableSymbol, $debtInHaler)
                    : null,
                'statusUrl' => $this->statusUrlGenerator->generate($order),
            ]);

        $email->getHeaders()->addTextHeader('X-Order-Id', $order->id->toRfc4122());

        try {
            $this->mailer->send($email);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to send contract debt payment request email', [
                'contract_id' => $contract->id->toRfc4122(),
                'exception' => $e,
            ]);
        }
    }
}
