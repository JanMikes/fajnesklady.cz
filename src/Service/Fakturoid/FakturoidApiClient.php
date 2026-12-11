<?php

declare(strict_types=1);

namespace App\Service\Fakturoid;

use App\Entity\Contract;
use App\Entity\Fine;
use App\Entity\Order;
use App\Entity\SelfBillingInvoice;
use App\Entity\User;
use App\Enum\PaymentMethod;
use App\Value\FakturoidInvoice;
use App\Value\FakturoidSubject;
use Fakturoid\Exception\RequestException;
use Fakturoid\FakturoidManager;
use Psr\Log\LoggerInterface;

final readonly class FakturoidApiClient implements FakturoidClient
{
    public function __construct(
        private FakturoidManager $manager,
        private LoggerInterface $logger,
        private int $vatRate,
    ) {
    }

    public function createSubject(User $user): FakturoidSubject
    {
        $data = [
            'name' => $user->companyName ?? $user->fullName,
            'email' => $user->email,
            'street' => $user->billingStreet,
            'city' => $user->billingCity,
            'zip' => $user->billingPostalCode,
            'registration_no' => $user->companyId,
            'vat_no' => $user->companyVatId,
        ];

        if (null !== $user->bankAccountNumber) {
            $data['bank_account'] = null !== $user->bankCode
                ? $user->bankAccountNumber.'/'.$user->bankCode
                : $user->bankAccountNumber;
        }

        try {
            $response = $this->manager->getSubjectsProvider()->create($data);
        } catch (\Throwable $e) {
            $context = [
                'user_email' => $user->email,
                'exception' => $e,
            ];

            if ($e instanceof RequestException) {
                $body = $e->getResponse()->getBody();
                $body->rewind();
                $context['status'] = $e->getResponse()->getStatusCode();
                $context['body'] = $body->getContents();
            }

            $this->logger->error('Fakturoid subject creation failed', $context);

            throw $e;
        }

        /** @var \stdClass $body */
        $body = $response->getBody();

        return new FakturoidSubject(
            id: (int) $body->id,
            name: (string) $body->name,
        );
    }

    public function updateSubject(int $subjectId, User $user): void
    {
        $data = [
            'name' => $user->companyName ?? $user->fullName,
            'email' => $user->email,
            'street' => $user->billingStreet,
            'city' => $user->billingCity,
            'zip' => $user->billingPostalCode,
            'registration_no' => $user->companyId,
            'vat_no' => $user->companyVatId,
            'bank_account' => null !== $user->bankAccountNumber
                ? (null !== $user->bankCode
                    ? $user->bankAccountNumber.'/'.$user->bankCode
                    : $user->bankAccountNumber)
                : null,
        ];

        try {
            $this->manager->getSubjectsProvider()->update($subjectId, $data);
        } catch (\Throwable $e) {
            $context = [
                'subject_id' => $subjectId,
                'user_email' => $user->email,
                'exception' => $e,
            ];

            if ($e instanceof RequestException) {
                $body = $e->getResponse()->getBody();
                $body->rewind();
                $context['status'] = $e->getResponse()->getStatusCode();
                $context['body'] = $body->getContents();
            }

            $this->logger->error('Fakturoid subject update failed', $context);

            throw $e;
        }
    }

    public function createInvoice(int $subjectId, Order $order, PaymentMethod $paidVia, ?string $goPayPaymentId): FakturoidInvoice
    {
        $storage = $order->storage;
        $storageType = $storage->storageType;
        $place = $storage->getPlace();

        try {
            $response = $this->manager->getInvoicesProvider()->create([
                'subject_id' => $subjectId,
                // Our prices are the final amount the customer pays. Mekmann is not a VAT payer, so
                // $vatRate is 0 (FAKTUROID_VAT_RATE); were it ever registered, the amount must stay
                // gross — Fakturoid back-calculates VAT from it instead of adding it on top.
                'vat_price_mode' => 'from_total_with_vat',
                // Our invoices are tax documents issued AFTER the money arrived. Without
                // these two fields Fakturoid defaults the VS to the invoice number and the
                // PDF shows a due date — customers have paid such invoices a second time,
                // with a VS the bank matcher cannot resolve.
                ...$this->paidDocumentFields($order->variableSymbol, $paidVia, $goPayPaymentId),
                'lines' => [
                    [
                        'name' => sprintf(
                            'Pronájem skladovací jednotky %s - %s (%s)',
                            $storage->number,
                            $storageType->name,
                            $place->name,
                        ),
                        'quantity' => 1,
                        'unit_price' => $order->getFirstPaymentPriceInCzk(),
                        'vat_rate' => $this->vatRate,
                    ],
                ],
            ]);
        } catch (\Throwable $e) {
            $context = [
                'subject_id' => $subjectId,
                'order_id' => $order->id->toRfc4122(),
                'exception' => $e,
            ];

            if ($e instanceof RequestException) {
                $body = $e->getResponse()->getBody();
                $body->rewind();
                $context['status'] = $e->getResponse()->getStatusCode();
                $context['body'] = $body->getContents();
            }

            if ($this->isStaleSubjectError($context)) {
                // Caller (InvoicingService) recreates the subject and retries —
                // log at info so the recovery doesn't pollute the error stream.
                $this->logger->info('Fakturoid subject no longer exists; caller will recreate', $context);

                throw new StaleFakturoidSubjectException($subjectId, $e);
            }

            $this->logger->error('Fakturoid invoice creation failed', $context);

            throw $e;
        }

        /** @var \stdClass $body */
        $body = $response->getBody();

        return new FakturoidInvoice(
            id: (int) $body->id,
            number: (string) $body->number,
            total: (int) round((float) $body->total * 100),
        );
    }

    public function createDebtInvoice(int $subjectId, Order $order, PaymentMethod $paidVia, ?string $goPayPaymentId): FakturoidInvoice
    {
        $place = $order->storage->getPlace();

        try {
            $response = $this->manager->getInvoicesProvider()->create([
                'subject_id' => $subjectId,
                // The debt amount is the final amount paid — same VAT convention as createInvoice().
                'vat_price_mode' => 'from_total_with_vat',
                ...$this->paidDocumentFields($order->variableSymbol, $paidVia, $goPayPaymentId),
                'lines' => [
                    [
                        // The debt is from a previous arrangement — name it generically, tagged by place for the books.
                        'name' => sprintf('Úhrada dluhu z předchozí smlouvy (%s)', $place->name),
                        'quantity' => 1,
                        'unit_price' => $order->getDebtAmountInCzk(),
                        'vat_rate' => $this->vatRate,
                    ],
                ],
            ]);
        } catch (\Throwable $e) {
            $context = [
                'subject_id' => $subjectId,
                'order_id' => $order->id->toRfc4122(),
                'exception' => $e,
            ];

            if ($e instanceof RequestException) {
                $body = $e->getResponse()->getBody();
                $body->rewind();
                $context['status'] = $e->getResponse()->getStatusCode();
                $context['body'] = $body->getContents();
            }

            if ($this->isStaleSubjectError($context)) {
                // Caller (InvoicingService) recreates the subject and retries —
                // log at info so the recovery doesn't pollute the error stream.
                $this->logger->info('Fakturoid subject no longer exists; caller will recreate', $context);

                throw new StaleFakturoidSubjectException($subjectId, $e);
            }

            $this->logger->error('Fakturoid debt invoice creation failed', $context);

            throw $e;
        }

        /** @var \stdClass $body */
        $body = $response->getBody();

        return new FakturoidInvoice(
            id: (int) $body->id,
            number: (string) $body->number,
            total: (int) round((float) $body->total * 100),
        );
    }

    public function createFineInvoice(int $subjectId, Fine $fine, PaymentMethod $paidVia, ?string $goPayPaymentId): FakturoidInvoice
    {
        $place = $fine->contract->storage->getPlace();

        try {
            $response = $this->manager->getInvoicesProvider()->create([
                'subject_id' => $subjectId,
                // Kept for symmetry with the other invoices: were the rate ever
                // flipped to a non-zero one, the gross amount must stay gross.
                'vat_price_mode' => 'from_total_with_vat',
                ...$this->paidDocumentFields($fine->variableSymbol, $paidVia, $goPayPaymentId),
                'lines' => [
                    [
                        'name' => sprintf('Smluvní pokuta — %s (%s)', $fine->type->label(), $place->name),
                        'quantity' => 1,
                        'unit_price' => $fine->getAmountInCzk(),
                        // Smluvní pokuta není předmětem DPH (není úplatou za plnění) — 0 %, ne $this->vatRate.
                        'vat_rate' => 0,
                    ],
                ],
            ]);
        } catch (\Throwable $e) {
            $context = [
                'subject_id' => $subjectId,
                'fine_id' => $fine->id->toRfc4122(),
                'exception' => $e,
            ];

            if ($e instanceof RequestException) {
                $body = $e->getResponse()->getBody();
                $body->rewind();
                $context['status'] = $e->getResponse()->getStatusCode();
                $context['body'] = $body->getContents();
            }

            if ($this->isStaleSubjectError($context)) {
                // Caller (InvoicingService) recreates the subject and retries —
                // log at info so the recovery doesn't pollute the error stream.
                $this->logger->info('Fakturoid subject no longer exists; caller will recreate', $context);

                throw new StaleFakturoidSubjectException($subjectId, $e);
            }

            $this->logger->error('Fakturoid fine invoice creation failed', $context);

            throw $e;
        }

        /** @var \stdClass $body */
        $body = $response->getBody();

        return new FakturoidInvoice(
            id: (int) $body->id,
            number: (string) $body->number,
            total: (int) round((float) $body->total * 100),
        );
    }

    public function createRecurringInvoice(int $subjectId, Contract $contract, int $amount, \DateTimeImmutable $billingDate, PaymentMethod $paidVia, ?string $goPayPaymentId, ?\DateTimeImmutable $periodStart = null, ?\DateTimeImmutable $periodEnd = null): FakturoidInvoice
    {
        $storage = $contract->storage;
        $storageType = $storage->storageType;
        $place = $storage->getPlace();

        // The covered cycle, with exact dates — cycles anchor on the contract
        // start day, so a calendar-month label ("07/2026" = the CHARGE month)
        // misdescribed the period and customers read it as the wrong invoice.
        // Callers without a cycle (debt settlements) fall back to the charge month.
        $periodLabel = null !== $periodStart && null !== $periodEnd
            ? sprintf('období %s – %s', $periodStart->format('d.m.Y'), $periodEnd->format('d.m.Y'))
            : $billingDate->format('m/Y');

        try {
            $response = $this->manager->getInvoicesProvider()->create([
                'subject_id' => $subjectId,
                // Our prices are the final amount the customer pays. Mekmann is not a VAT payer, so
                // $vatRate is 0 (FAKTUROID_VAT_RATE); were it ever registered, the amount must stay
                // gross — Fakturoid back-calculates VAT from it instead of adding it on top.
                'vat_price_mode' => 'from_total_with_vat',
                ...$this->paidDocumentFields($contract->order->variableSymbol, $paidVia, $goPayPaymentId),
                'lines' => [
                    [
                        'name' => sprintf(
                            'Pravidelná platba - %s, box %s (%s) - %s',
                            $storageType->name,
                            $storage->number,
                            $place->name,
                            $periodLabel,
                        ),
                        'quantity' => 1,
                        'unit_price' => $amount / 100,
                        'vat_rate' => $this->vatRate,
                    ],
                ],
            ]);
        } catch (\Throwable $e) {
            $context = [
                'subject_id' => $subjectId,
                'contract_id' => $contract->id->toRfc4122(),
                'exception' => $e,
            ];

            if ($e instanceof RequestException) {
                $body = $e->getResponse()->getBody();
                $body->rewind();
                $context['status'] = $e->getResponse()->getStatusCode();
                $context['body'] = $body->getContents();
            }

            if ($this->isStaleSubjectError($context)) {
                $this->logger->info('Fakturoid subject no longer exists; caller will recreate', $context);

                throw new StaleFakturoidSubjectException($subjectId, $e);
            }

            $this->logger->error('Fakturoid recurring invoice creation failed', $context);

            throw $e;
        }

        /** @var \stdClass $body */
        $body = $response->getBody();

        return new FakturoidInvoice(
            id: (int) $body->id,
            number: (string) $body->number,
            total: (int) round((float) $body->total * 100),
        );
    }

    public function createCreditNote(
        int $subjectId,
        int $correctedInvoiceId,
        int $amount,
        string $lineName,
        PaymentMethod $paidVia,
        ?string $goPayPaymentId,
        ?string $variableSymbol,
    ): FakturoidInvoice {
        try {
            $response = $this->manager->getInvoicesProvider()->create([
                'subject_id' => $subjectId,
                'document_type' => 'correction',
                'correction_id' => $correctedInvoiceId,
                // Same gross convention as the corrected invoice.
                'vat_price_mode' => 'from_total_with_vat',
                // The money already went back to the card — the PDF must not
                // read like something still to be settled.
                ...$this->paidDocumentFields($variableSymbol, $paidVia, $goPayPaymentId),
                'lines' => [
                    [
                        'name' => $lineName,
                        // A correction reverses the original supply: negative
                        // quantity, positive unit price (Fakturoid's own
                        // "opravný doklad" convention).
                        'quantity' => -1,
                        'unit_price' => $amount / 100,
                        'vat_rate' => $this->vatRate,
                    ],
                ],
            ]);
        } catch (\Throwable $e) {
            $context = [
                'subject_id' => $subjectId,
                'corrected_invoice_id' => $correctedInvoiceId,
                'exception' => $e,
            ];

            if ($e instanceof RequestException) {
                $body = $e->getResponse()->getBody();
                $body->rewind();
                $context['status'] = $e->getResponse()->getStatusCode();
                $context['body'] = $body->getContents();
            }

            if ($this->isStaleSubjectError($context)) {
                $this->logger->info('Fakturoid subject no longer exists; caller will recreate', $context);

                throw new StaleFakturoidSubjectException($subjectId, $e);
            }

            $this->logger->error('Fakturoid credit note creation failed', $context);

            throw $e;
        }

        /** @var \stdClass $body */
        $body = $response->getBody();

        return new FakturoidInvoice(
            id: (int) $body->id,
            number: (string) $body->number,
            total: (int) round((float) $body->total * 100),
        );
    }

    public function markInvoiceAsPaid(int $invoiceId, \DateTimeImmutable $paidAt): void
    {
        try {
            // No payment_method here: Fakturoid's payment record has no such
            // attribute (a 'card' sent here was silently ignored for every
            // invoice). The method lives on the invoice — see paidDocumentFields().
            $this->manager->getInvoicesProvider()->createPayment($invoiceId, [
                'paid_on' => $paidAt->format('Y-m-d'),
                'currency' => 'CZK',
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to mark Fakturoid invoice as paid', [
                'invoice_id' => $invoiceId,
                'exception' => $e,
            ]);
        }
    }

    public function updateInvoicePaymentMethod(int $invoiceId, PaymentMethod $paidVia): void
    {
        // Throws on failure (e.g. 403 document_locked) — the backfill command
        // reports each invoice it could not update.
        $this->manager->getInvoicesProvider()->update($invoiceId, $this->paymentMethodFields($paidVia));
    }

    public function updateInvoiceGoPayPaymentId(int $invoiceId, string $goPayPaymentId): void
    {
        // Throws on failure (e.g. 403 document_locked) — the backfill command
        // reports each invoice it could not update.
        $this->manager->getInvoicesProvider()->update($invoiceId, $this->goPayPaymentIdFields($goPayPaymentId));
    }

    public function downloadInvoicePdf(int $invoiceId): string
    {
        // Fakturoid returns 204 (No Content) when PDF is still being generated.
        // Retry up to 3 times with 2s delay.
        for ($attempt = 1; $attempt <= 3; ++$attempt) {
            $response = $this->manager->getInvoicesProvider()->getPdf($invoiceId);
            $body = $response->getBody();

            if (\is_string($body) && '' !== $body) {
                return $body;
            }

            if ($attempt < 3) {
                $this->logger->info('Fakturoid PDF not ready, retrying', [
                    'invoice_id' => $invoiceId,
                    'attempt' => $attempt,
                ]);
                sleep(2);
            }
        }

        throw new \RuntimeException(sprintf('Fakturoid PDF not available after 3 attempts for invoice %d', $invoiceId));
    }

    public function createSelfBillingInvoice(int $subjectId, SelfBillingInvoice $invoice): FakturoidInvoice
    {
        $landlord = $invoice->landlord;

        $response = $this->manager->getInvoicesProvider()->create([
            'subject_id' => $subjectId,
            'number' => $invoice->invoiceNumber,
            'document_type' => 'partial_proforma', // Self-billing uses proforma until payment
            // Same VAT convention as createInvoice(): the amount is final, $vatRate is 0 for a non-payer.
            'vat_price_mode' => 'from_total_with_vat',
            'lines' => [
                [
                    'name' => sprintf(
                        'Provize za pronájem skladů - %02d/%d',
                        $invoice->month,
                        $invoice->year,
                    ),
                    'quantity' => 1,
                    'unit_price' => $invoice->getNetAmountInCzk(),
                    'vat_rate' => $this->vatRate,
                ],
            ],
            'note' => sprintf(
                'Samofakturace za období %02d/%d. Hrubá částka: %s Kč, provize: %s%%.',
                $invoice->month,
                $invoice->year,
                number_format($invoice->getGrossAmountInCzk(), 2, ',', ' '),
                // Cast through float to ensure numeric-string for bcmul
                bcmul((string) (float) $invoice->commissionRate, '100', 0),
            ),
        ]);

        /** @var \stdClass $body */
        $body = $response->getBody();

        return new FakturoidInvoice(
            id: (int) $body->id,
            number: (string) $body->number,
            total: (int) round((float) $body->total * 100),
        );
    }

    /**
     * Fields shared by every customer invoice we create: they are all tax
     * documents for money that has ALREADY arrived (each caller marks the
     * invoice paid right after creation), so the PDF must say "Neplaťte, již
     * uhrazeno" — and carry OUR variable symbol, not Fakturoid's default
     * (the invoice number). A customer who pays from the PDF anyway then
     * sends a VS the bank matcher resolves straight to the order.
     *
     * The payment method is printed on the PDF ("Způsob platby") — it is how
     * the accountant tells a card payment from a bank transfer. A card
     * payment also carries its GoPay payment ID, see goPayPaymentIdFields().
     *
     * NOT used by createSelfBillingInvoice — that one is a proforma we still
     * owe money on.
     *
     * @return array<string, mixed>
     */
    private function paidDocumentFields(?string $variableSymbol, PaymentMethod $paidVia, ?string $goPayPaymentId): array
    {
        $fields = [
            'show_already_paid_note_in_pdf' => true,
            ...$this->paymentMethodFields($paidVia),
        ];

        if (null !== $goPayPaymentId && '' !== $goPayPaymentId) {
            $fields = [...$fields, ...$this->goPayPaymentIdFields($goPayPaymentId)];
        }

        if (null !== $variableSymbol && '' !== $variableSymbol) {
            $fields['variable_symbol'] = $variableSymbol;
        }

        return $fields;
    }

    /**
     * @return array<string, string>
     */
    private function paymentMethodFields(PaymentMethod $paidVia): array
    {
        return ['payment_method' => $paidVia->fakturoidPaymentMethod()];
    }

    /**
     * The paying GoPay payment ID goes to `order_number` ("Číslo objednávky")
     * — the ONLY invoice field Fakturoid exports to ISDOC (as
     * OrderReference/ExternalOrderID; custom_id, tags and private_note are
     * not exported, verified 2026-11-13). Bare ID, no prefix, so the
     * accountant's software can match it against the GoPay statement as is.
     *
     * @return array<string, string>
     */
    private function goPayPaymentIdFields(string $goPayPaymentId): array
    {
        return ['order_number' => $goPayPaymentId];
    }

    /**
     * Detect Fakturoid's "subject_id refers to a contact that no longer
     * exists" 422 response. Body shape: {"errors":{"subject_id":["Kontakt
     * neexistuje."],"client_name":["je povinná položka"]}}.
     *
     * @param array<string, mixed> $context built in the catch block above —
     *                                      carries the parsed 'status' and 'body'
     */
    private function isStaleSubjectError(array $context): bool
    {
        if (422 !== ($context['status'] ?? null)) {
            return false;
        }

        $body = $context['body'] ?? null;
        if (!\is_string($body)) {
            return false;
        }

        $payload = json_decode($body, true);
        if (!\is_array($payload) || !isset($payload['errors']['subject_id']) || !\is_array($payload['errors']['subject_id'])) {
            return false;
        }

        foreach ($payload['errors']['subject_id'] as $message) {
            if (\is_string($message) && str_contains($message, 'Kontakt neexistuje')) {
                return true;
            }
        }

        return false;
    }
}
