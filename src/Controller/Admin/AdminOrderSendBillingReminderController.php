<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Command\DispatchManualBillingNotificationCommand;
use App\Event\ManualBillingPaymentRequested;
use App\Repository\ContractRepository;
use App\Repository\ManualPaymentRequestRepository;
use App\Repository\OrderRepository;
use App\Service\AuditLogger;
use App\Service\Billing\ManualBillingReminderSchedule;
use App\Service\Billing\UnrequestedOpenCycle;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[Route('/portal/admin/orders/{id}/send-billing-reminder', name: 'admin_order_send_billing_reminder', methods: ['POST'])]
#[IsGranted('ROLE_ADMIN')]
final class AdminOrderSendBillingReminderController extends AbstractController
{
    public function __construct(
        private readonly OrderRepository $orderRepository,
        private readonly ContractRepository $contractRepository,
        private readonly ManualPaymentRequestRepository $manualPaymentRequestRepository,
        private readonly AuditLogger $auditLogger,
        #[Autowire(service: 'event.bus')]
        private readonly MessageBusInterface $eventBus,
        private readonly MessageBusInterface $commandBus,
        private readonly UnrequestedOpenCycle $unrequestedOpenCycle,
        private readonly ClockInterface $clock,
    ) {
    }

    public function __invoke(string $id): Response
    {
        $order = $this->orderRepository->get(Uuid::fromString($id));

        $contract = $this->contractRepository->findByOrder($order);
        if (null === $contract || $contract->isTerminated() || !$contract->usesManualBillingTrack()) {
            $this->addFlash('error', 'Nelze odeslat — smlouva nemá manuální opakované platby.');

            return $this->redirectToRoute('admin_order_detail', ['id' => $id]);
        }

        $now = $this->clock->now();
        // Oldest unpaid request — also a past-due one, so a customer who lost
        // the e-mail can get it again with the current amount and QR.
        $pendingRequest = $this->manualPaymentRequestRepository->findOldestPending($contract);

        // The current period should already have been requested but never was
        // (e.g. the rental activated after its initial offset day): create the
        // request and send it as the INITIAL stage, exactly as the cron would.
        if (null === $pendingRequest && null !== $contract->nextBillingDate && $this->unrequestedOpenCycle->exists($contract, $now)) {
            // Audit BEFORE dispatch — the command bus's transaction flushes it.
            $this->auditLogger->log(
                entityType: 'order',
                entityId: $order->id->toRfc4122(),
                eventType: 'admin_manual_email_sent',
                payload: ['email_type' => 'billing_request_initial'],
                orderId: $order->id,
                userIdContext: $order->user->id,
            );

            $this->commandBus->dispatch(new DispatchManualBillingNotificationCommand(
                contractId: $contract->id,
                periodStart: $contract->nextBillingDate,
                stage: ManualBillingReminderSchedule::STAGE_INITIAL,
            ));

            $this->addFlash('success', 'Výzva k platbě byla odeslána.');

            return $this->redirectToRoute('admin_order_detail', ['id' => $id]);
        }

        if (null === $pendingRequest) {
            $this->addFlash('error', 'Nelze odeslat — neexistuje žádná neuhrazená výzva k platbě.');

            return $this->redirectToRoute('admin_order_detail', ['id' => $id]);
        }

        // Audit BEFORE dispatch: the event bus's doctrine_transaction flush is
        // the only flush in this request — anything persisted after dispatch()
        // returns is silently lost.
        $this->auditLogger->log(
            entityType: 'order',
            entityId: $order->id->toRfc4122(),
            eventType: 'admin_manual_email_sent',
            payload: ['email_type' => 'billing_reminder'],
            orderId: $order->id,
            userIdContext: $order->user->id,
        );

        $this->eventBus->dispatch(new ManualBillingPaymentRequested(
            contractId: $contract->id,
            manualPaymentRequestId: $pendingRequest->id,
            stage: 'manual',
            occurredOn: $now,
        ));

        $this->addFlash('success', 'Výzva k platbě byla odeslána.');

        return $this->redirectToRoute('admin_order_detail', ['id' => $id]);
    }
}
