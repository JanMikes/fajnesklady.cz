<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Order;
use App\Entity\StorageUnavailability;
use App\Entity\User;
use App\Enum\BillingMode;
use App\Enum\PaymentFrequency;
use App\Enum\PaymentMethod;
use App\Event\AdminOnboardingInitiated;
use App\Repository\OrderRepository;
use App\Repository\StorageUnavailabilityRepository;
use App\Repository\UserRepository;
use App\Service\AuditLogger;
use App\Service\Identity\ProvideIdentity;
use App\Service\Order\RentalRenewalResolver;
use App\Service\OrderService;
use App\Value\RentalRenewal;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler]
final readonly class AdminOnboardingHandler
{
    private const int ONBOARDING_EXPIRATION_DAYS = 30;

    public function __construct(
        private UserRepository $userRepository,
        private OrderService $orderService,
        private ClockInterface $clock,
        private ProvideIdentity $identityProvider,
        private string $contractsDirectory,
        private OrderRepository $orderRepository,
        private RentalRenewalResolver $renewalResolver,
        private StorageUnavailabilityRepository $unavailabilityRepository,
        private AuditLogger $auditLogger,
    ) {
    }

    public function __invoke(AdminOnboardingCommand $command): Order
    {
        $now = $this->clock->now();

        $user = $this->getOrCreateUser($command, $now);

        $user->updateBillingInfo(
            companyName: $command->companyName,
            companyId: $command->companyId,
            companyVatId: $command->companyVatId,
            billingStreet: $command->billingStreet,
            billingCity: $command->billingCity,
            billingPostalCode: $command->billingPostalCode,
            now: $now,
        );

        if (null !== $command->birthDate) {
            $user->updateBirthDate($command->birthDate, $now);
        }

        $createdByAdmin = $this->userRepository->get($command->createdByAdminId);

        $renewal = null !== $command->renewalOfOrderId
            ? $this->resolveRenewal($command, $command->renewalOfOrderId, $user, $now)
            : null;
        $liftedHold = null !== $renewal ? $this->liftVacateHold($renewal, $command, $now) : null;

        if ($command->letCustomerChoosePayment) {
            // Spec 088: deferred choice. Provisional MONTHLY standard-ceník order;
            // the customer picks method + frequency at signing
            // (ChooseOnboardingPaymentHandler), which recomputes firstPaymentPrice
            // + billingMode. No method / mode / external-force here. The VS is
            // already assigned by createOrder() and never changes (spec 089).
            $order = $this->orderService->createOrder(
                user: $user,
                storageType: $command->storageType,
                place: $command->place,
                startDate: $command->startDate,
                endDate: $command->endDate,
                now: $now,
                paymentFrequency: PaymentFrequency::MONTHLY,
                preSelectedStorage: $command->storage,
                monthlyPriceOverride: null,
                liftedHold: $liftedHold,
            );
            $order->markAsAdminCreated();
            $order->markCustomerChoosesPayment();
            $order->setOnboardingBillingTerms(
                individualMonthlyAmount: null,
                paidThroughDate: null,
                createdByAdmin: $createdByAdmin,
            );
        } else {
            $paymentMethod = $command->paymentMethod;
            $paymentFrequency = $command->paymentFrequency;
            \assert($paymentMethod instanceof PaymentMethod);
            \assert($paymentFrequency instanceof PaymentFrequency);

            $order = $this->orderService->createOrder(
                user: $user,
                storageType: $command->storageType,
                place: $command->place,
                startDate: $command->startDate,
                endDate: $command->endDate,
                now: $now,
                paymentFrequency: $paymentFrequency,
                preSelectedStorage: $command->storage,
                monthlyPriceOverride: $command->individualMonthlyAmount,
                liftedHold: $liftedHold,
            );

            $order->markAsAdminCreated();

            $isFreeOrPrepaid = 0 === $command->individualMonthlyAmount || null !== $command->paidThroughDate;
            $hasDebt = null !== $command->debtInHaler && $command->debtInHaler > 0;
            $forceExternal = $isFreeOrPrepaid && !$hasDebt;
            $effectivePaymentMethod = $forceExternal ? PaymentMethod::EXTERNAL : $paymentMethod;
            $order->setPaymentMethod($effectivePaymentMethod);

            // Prepaid rental billing always runs on the manual (bank-transfer request)
            // track — even when the method radio stays GOPAY/BANK_TRANSFER for a debt
            // payment, no card token is ever established for the rental itself.
            $rentalDays = (int) $command->startDate->diff($command->endDate)->days;
            $billingMode = null !== $command->paidThroughDate
                ? BillingMode::derive(PaymentMethod::EXTERNAL, $paymentFrequency, $rentalDays)
                : BillingMode::derive($effectivePaymentMethod, $paymentFrequency, $rentalDays);
            $order->setBillingMode($billingMode);

            // The order already carries a generated VS (OrderService::createOrder). An
            // explicit admin override — e.g. a VS printed on a legacy paper contract —
            // replaces it; otherwise the generated one stands.
            if (null !== $command->variableSymbolOverride && '' !== $command->variableSymbolOverride) {
                $order->assignVariableSymbol($command->variableSymbolOverride);
            }

            $order->setOnboardingBillingTerms(
                individualMonthlyAmount: $command->individualMonthlyAmount,
                paidThroughDate: $command->paidThroughDate,
                createdByAdmin: $createdByAdmin,
            );
        }

        if (null !== $command->debtInHaler && $command->debtInHaler > 0) {
            $order->setOnboardingDebt($command->debtInHaler);
        }

        if (null !== $renewal) {
            $this->takeOverRenewedRental($order, $renewal);
        }

        if (null !== $command->uploadedContractPath) {
            $contractPath = $this->moveContractDocument($command->uploadedContractPath, $order);
            $order->setUploadedContractDocumentPath($contractPath);
        }

        $order->setSigningToken(bin2hex(random_bytes(32)));
        $order->extendExpiration($now->modify('+'.self::ONBOARDING_EXPIRATION_DAYS.' days'));

        $order->recordThat(new AdminOnboardingInitiated(
            orderId: $order->id,
            userId: $user->id,
            customerEmail: $user->email,
            signingToken: $order->signingToken,
            occurredOn: $now,
        ));

        return $order;
    }

    /**
     * Guards of a rental renewal. Enforced here, not only in the form: the
     * e-mail field stays editable, and getOrCreateUser() would silently create
     * another customer — who would then inherit this customer's debt.
     */
    private function resolveRenewal(AdminOnboardingCommand $command, Uuid $previousOrderId, User $user, \DateTimeImmutable $now): RentalRenewal
    {
        $previous = $this->orderRepository->find($previousOrderId);
        if (null === $previous) {
            throw new \DomainException('Původní objednávka k obnovení neexistuje.');
        }

        $renewal = $this->renewalResolver->resolve($previous, $now);
        if (null === $renewal) {
            throw new \DomainException('Tento pronájem nelze obnovit: smlouva nebyla ukončena pro neplacení ani administrátorem.');
        }

        if (null !== $renewal->liveRenewal) {
            throw new \DomainException(sprintf('Pronájem už byl obnoven objednávkou %s.', strtoupper(substr($renewal->liveRenewal->id->toRfc4122(), 0, 8))));
        }

        if (!$user->id->equals($previous->user->id)) {
            throw new \DomainException(sprintf('Obnovení musí být na stejného zákazníka jako původní pronájem (%s). Zadaný e-mail patří někomu jinému.', $previous->user->email));
        }

        // The old debt moves into this order and must not shrink on the way:
        // a lower figure here would be a write-off without the write-off's
        // password-confirmed danger modal and audit reason.
        if (($command->debtInHaler ?? 0) < $renewal->debtInHaler) {
            throw new \DomainException(sprintf('Dluh k úhradě nesmí být nižší než dluh z ukončené smlouvy (%s Kč). Pokud ho chcete snížit, odepište ho nejdřív na původní objednávce.', number_format($renewal->debtInHaler / 100, 0, ',', ' ')));
        }

        return $renewal;
    }

    /**
     * The renewal takes over the unit it held for the vacate period: delete
     * that block and, unless another one covers today, put the unit back to
     * available — the new order blocks it by date from here on. Renewing into
     * a different unit leaves the hold alone (the customer still has to move
     * their things out).
     */
    private function liftVacateHold(RentalRenewal $renewal, AdminOnboardingCommand $command, \DateTimeImmutable $now): ?StorageUnavailability
    {
        $hold = $renewal->vacateHold;
        if (null === $hold || !$command->storage->id->equals($renewal->contract->storage->id)) {
            return null;
        }

        $this->unavailabilityRepository->delete($hold);

        $otherActiveBlocks = array_filter(
            $this->unavailabilityRepository->findActiveByStorageOnDate($command->storage, $now),
            static fn (StorageUnavailability $block): bool => !$block->id->equals($hold->id),
        );
        if ([] === $otherActiveBlocks) {
            $command->storage->release($now);
        }

        $this->auditLogger->log(
            entityType: 'storage',
            entityId: $command->storage->id->toRfc4122(),
            eventType: 'vacate_hold_lifted',
            payload: ['contract_id' => $renewal->contract->id->toRfc4122(), 'reason' => 'rental renewed'],
            orderId: $renewal->previousOrder->id,
            userIdContext: $renewal->previousOrder->user->id,
        );

        return $hold;
    }

    /**
     * Link the orders and move the old contract's debt into this order's
     * onboarding debt, so the customer clears everything in one flow (sign →
     * debt → first payment) and the debt lives in exactly one place.
     */
    private function takeOverRenewedRental(Order $order, RentalRenewal $renewal): void
    {
        $previous = $renewal->previousOrder;
        $contract = $renewal->contract;

        if ($renewal->hasDebt()) {
            $contract->reduceOutstandingDebt($renewal->debtInHaler);

            $this->auditLogger->log(
                entityType: 'contract',
                entityId: $contract->id->toRfc4122(),
                eventType: 'debt_transferred_to_renewal',
                payload: [
                    'amount' => $renewal->debtInHaler,
                    'renewal_order_id' => $order->id->toRfc4122(),
                ],
                orderId: $previous->id,
                userIdContext: $previous->user->id,
            );
        }

        $order->markAsRenewalOf($previous, $renewal->debtInHaler);

        $this->auditLogger->log(
            entityType: 'order',
            entityId: $previous->id->toRfc4122(),
            eventType: 'rental_renewed',
            payload: ['renewal_order_id' => $order->id->toRfc4122()],
            orderId: $previous->id,
            userIdContext: $previous->user->id,
        );
        $this->auditLogger->log(
            entityType: 'order',
            entityId: $order->id->toRfc4122(),
            eventType: 'renewal_created',
            payload: [
                'previous_order_id' => $previous->id->toRfc4122(),
                'transferred_debt' => $renewal->debtInHaler,
            ],
            orderId: $order->id,
            userIdContext: $order->user->id,
        );
    }

    private function moveContractDocument(string $sourcePath, Order $order): string
    {
        if (!is_dir($this->contractsDirectory)) {
            mkdir($this->contractsDirectory, 0755, true);
        }

        $extension = pathinfo($sourcePath, PATHINFO_EXTENSION) ?: 'pdf';
        $filename = sprintf('contract_%s.%s', $order->id->toRfc4122(), $extension);
        $targetPath = $this->contractsDirectory.'/'.$filename;

        rename($sourcePath, $targetPath);

        return $targetPath;
    }

    private function getOrCreateUser(AdminOnboardingCommand $command, \DateTimeImmutable $now): User
    {
        $existingUser = $this->userRepository->findByEmail($command->email);

        if (null !== $existingUser) {
            return $existingUser;
        }

        $user = new User(
            id: $this->identityProvider->next(),
            email: $command->email,
            password: null,
            firstName: $command->firstName,
            lastName: $command->lastName,
            createdAt: $now,
        );

        if (null !== $command->phone) {
            $user->updateProfile($command->firstName, $command->lastName, $command->phone, $now);
        }

        $this->userRepository->save($user);

        return $user;
    }
}
