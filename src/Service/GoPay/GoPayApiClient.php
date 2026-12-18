<?php

declare(strict_types=1);

namespace App\Service\GoPay;

use App\Entity\Order;
use App\Value\GoPayPayment;
use App\Value\GoPayPaymentStatus;
use App\Value\GoPayRefundHistoryEntry;
use GoPay\Definition\Language;
use GoPay\Definition\Payment\Currency;
use GoPay\Definition\Payment\Recurrence;
use GoPay\Http\Response;
use GoPay\Payments;

final readonly class GoPayApiClient implements GoPayClient
{
    public function __construct(
        private Payments $gopay,
    ) {
    }

    public function createOneTimeCharge(
        int $amount,
        string $orderNumber,
        string $orderDescription,
        string $payerEmail,
        string $returnUrl,
        string $notificationUrl,
    ): GoPayPayment {
        $response = $this->gopay->createPayment($this->buildOneTimeChargeData(
            $amount,
            $orderNumber,
            $orderDescription,
            $payerEmail,
            $returnUrl,
            $notificationUrl,
        ));

        $json = $this->successJson($response);

        return new GoPayPayment(
            id: (string) $json['id'],
            gwUrl: $json['gw_url'],
            state: $json['state'],
        );
    }

    public function createRecurringPayment(Order $order, string $returnUrl, string $notificationUrl): GoPayPayment
    {
        $storage = $order->storage;
        $storageType = $storage->storageType;
        $place = $storage->getPlace();

        return $this->createRecurringCharge(
            amount: $order->firstPaymentPrice,
            orderNumber: $order->id->toRfc4122(),
            orderDescription: sprintf(
                'Pronájem skladu %s - %s (%s)',
                $storage->number,
                $storageType->name,
                $place->name,
            ),
            payerEmail: $order->user->email,
            returnUrl: $returnUrl,
            notificationUrl: $notificationUrl,
        );
    }

    public function createRecurringCharge(
        int $amount,
        string $orderNumber,
        string $orderDescription,
        string $payerEmail,
        string $returnUrl,
        string $notificationUrl,
    ): GoPayPayment {
        $paymentData = $this->buildOneTimeChargeData(
            $amount,
            $orderNumber,
            $orderDescription,
            $payerEmail,
            $returnUrl,
            $notificationUrl,
        );
        $paymentData['recurrence'] = [
            'recurrence_cycle' => Recurrence::ON_DEMAND,
            'recurrence_date_to' => '2099-12-31',
        ];

        $response = $this->gopay->createPayment($paymentData);

        $json = $this->successJson($response);

        return new GoPayPayment(
            id: (string) $json['id'],
            gwUrl: $json['gw_url'],
            state: $json['state'],
        );
    }

    public function createRecurrence(string $parentPaymentId, int $amount, string $orderNumber, string $description): GoPayPayment
    {
        $response = $this->gopay->createRecurrence($parentPaymentId, [
            'amount' => $amount,
            'currency' => Currency::CZECH_CROWNS,
            'order_number' => $orderNumber,
            'order_description' => $description,
        ]);

        $json = $this->successJson($response);

        return new GoPayPayment(
            id: (string) $json['id'],
            gwUrl: $json['gw_url'] ?? '',
            state: $json['state'],
        );
    }

    public function voidRecurrence(string $paymentId): void
    {
        $response = $this->gopay->voidRecurrence($paymentId);
        $this->assertSuccess($response);
    }

    public function getStatus(string $paymentId): GoPayPaymentStatus
    {
        $response = $this->gopay->getStatus($paymentId);
        $json = $this->successJson($response);

        return new GoPayPaymentStatus(
            id: (string) $json['id'],
            state: $json['state'],
            parentId: isset($json['parent_id']) ? (string) $json['parent_id'] : null,
            amount: isset($json['amount']) ? (int) $json['amount'] : null,
        );
    }

    public function refundPayment(string $paymentId, int $amount): string
    {
        // An int $data makes the SDK send the plain form refund
        // (amount=…); an array would route to the EET variant.
        $response = $this->gopay->refundPayment($paymentId, $amount);
        $this->assertSuccess($response);

        $result = $response->json['result'] ?? null;
        if (!\is_string($result)) {
            throw new GoPayException(sprintf('GoPay refund returned no result: %s', json_encode($response->json, JSON_THROW_ON_ERROR)), (int) $response->statusCode);
        }

        return $result;
    }

    public function getRefundHistory(string $paymentId): array
    {
        $response = $this->gopay->getHistoryRefunds($paymentId);
        $this->assertSuccess($response);

        $rows = $response->json;
        if (!\is_array($rows)) {
            return [];
        }

        $entries = [];
        foreach ($rows as $row) {
            if (!\is_array($row) || !isset($row['state'], $row['amount'])) {
                continue;
            }

            $requestedOn = isset($row['date_requested']) && \is_string($row['date_requested'])
                ? (\DateTimeImmutable::createFromFormat('!Y-m-d', $row['date_requested']) ?: null)
                : null;

            $entries[] = new GoPayRefundHistoryEntry(
                state: (string) $row['state'],
                amount: (int) $row['amount'],
                requestedOn: $requestedOn,
            );
        }

        return $entries;
    }

    public function getEmbedJsUrl(): string
    {
        return $this->gopay->urlToEmbedJs();
    }

    /**
     * @return array<string, mixed>
     */
    private function buildOneTimeChargeData(
        int $amount,
        string $orderNumber,
        string $orderDescription,
        string $payerEmail,
        string $returnUrl,
        string $notificationUrl,
    ): array {
        return [
            'payer' => [
                'contact' => [
                    'email' => $payerEmail,
                ],
            ],
            'amount' => $amount,
            'currency' => Currency::CZECH_CROWNS,
            'order_number' => $orderNumber,
            'order_description' => $orderDescription,
            'lang' => Language::CZECH,
            'callback' => [
                'return_url' => $returnUrl,
                'notification_url' => $notificationUrl,
            ],
        ];
    }

    private function assertSuccess(Response $response): void
    {
        if (!$response->hasSucceed()) {
            throw new GoPayException(sprintf('GoPay API error: %s', json_encode($response->json, JSON_THROW_ON_ERROR)), (int) $response->statusCode);
        }
    }

    /**
     * Asserts success and returns the decoded body. The SDK (>= 1.12) types
     * Response::$json as nullable: null when the body is not valid JSON.
     *
     * @return array<mixed>
     */
    private function successJson(Response $response): array
    {
        $this->assertSuccess($response);

        if (null === $response->json) {
            throw new GoPayException('GoPay API returned a body that is not valid JSON.', (int) $response->statusCode);
        }

        return $response->json;
    }
}
