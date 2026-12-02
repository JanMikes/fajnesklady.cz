<?php

declare(strict_types=1);

namespace App\Command;

use App\Event\ContractDebtPaymentRequested;
use App\Event\OnboardingDebtPaymentRequested;
use App\Exception\NoDebtToRequest;
use App\Repository\ContractRepository;
use App\Service\AuditLogger;
use App\Service\Payment\VariableSymbolGenerator;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final readonly class SendDebtPaymentRequestHandler
{
    public function __construct(
        private ContractRepository $contractRepository,
        private VariableSymbolGenerator $variableSymbolGenerator,
        private AuditLogger $auditLogger,
        private ClockInterface $clock,
        #[Autowire(service: 'event.bus')]
        private MessageBusInterface $eventBus,
    ) {
    }

    public function __invoke(SendDebtPaymentRequestCommand $command): void
    {
        $order = $command->order;
        $now = $this->clock->now();
        $contract = $this->contractRepository->findByOrder($order);

        $hasContractDebt = null !== $contract && $contract->isTerminated() && $contract->hasOutstandingDebt();
        // The onboarding-debt pay page 404s until the order is signed with terms accepted.
        $hasOnboardingDebt = $order->hasUnpaidDebt() && $order->hasSignature() && $order->hasAcceptedTerms();

        if (!$hasContractDebt && !$hasOnboardingDebt) {
            throw NoDebtToRequest::forOrder($order->id);
        }

        // The e-mail asks for a bank transfer; without a variable symbol the
        // FIO cron cannot pair it to this order.
        if (null === $order->variableSymbol) {
            $order->assignVariableSymbol($this->variableSymbolGenerator->generate($order->id));
        }

        // Dispatched directly, not recordThat(): DomainEventsSubscriber collects
        // events only from entities the flush actually writes, and a re-send
        // usually changes nothing — the event would be silently dropped.
        if ($hasContractDebt) {
            $this->auditLogger->log(
                entityType: 'order',
                entityId: $order->id->toRfc4122(),
                eventType: 'admin_manual_email_sent',
                payload: [
                    'email_type' => 'contract_debt_reminder',
                    'amount' => $contract->outstandingDebtAmount,
                ],
                orderId: $order->id,
                userIdContext: $order->user->id,
            );
            $this->eventBus->dispatch(new ContractDebtPaymentRequested(
                contractId: $contract->id,
                occurredOn: $now,
            ));
        }

        if ($hasOnboardingDebt) {
            $this->auditLogger->log(
                entityType: 'order',
                entityId: $order->id->toRfc4122(),
                eventType: 'admin_manual_email_sent',
                payload: [
                    'email_type' => 'onboarding_debt_reminder',
                    'amount' => $order->onboardingDebtInHaler,
                ],
                orderId: $order->id,
                userIdContext: $order->user->id,
            );
            $this->eventBus->dispatch(new OnboardingDebtPaymentRequested(
                orderId: $order->id,
                occurredOn: $now,
            ));
        }
    }
}
