<?php

declare(strict_types=1);

namespace App\Event;

use App\Command\DispatchManualBillingNotificationCommand;
use App\Repository\ContractRepository;
use App\Service\AuditLogger;
use App\Service\Billing\ManualBillingReminderSchedule;
use App\Service\Messenger\HandlerFailureUnwrap;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A manual-billing (bank transfer) rental that activates with its next period
 * already inside the request window gets that period's payment request right
 * away, instead of at the next 06:00 run of
 * `app:send-manual-billing-payment-requests`.
 *
 * Incident 2026-12-07: two admin onboardings, prepaid through 07.12 and 04.12,
 * activated in the afternoon once their debt was paid. Nothing asked them for
 * the next period. Pavel would have first heard about it on the due day, and
 * Radim, whose period was due 05.12 (before he even signed), would have
 * received an OVERDUE reminder as his first request.
 *
 * Two rules:
 *  - The first e-mail is always the INITIAL request. A late entry must never
 *    open with a reminder or an overdue notice.
 *  - A period already past due at activation gets {@see self::PAST_DUE_GRACE_DAYS}
 *    days to pay, via the spec-086 payment extension: dunning and the
 *    termination countdown run from the extended date, and the billing dates
 *    themselves never move.
 *
 * Runs after the "rental activated" e-mail (lower priority), so the customer
 * reads "your rental is active" before "here is your next payment". It never
 * throws: a failing handler makes DispatchDomainEventsMiddleware re-queue the
 * WHOLE event, which would send the activation e-mail twice. The cron is the
 * fallback if anything here fails.
 */
#[AsMessageHandler(priority: -10)]
final readonly class RequestOpenCycleOnRentalActivatedHandler
{
    public const int PAST_DUE_GRACE_DAYS = 7;

    public function __construct(
        private ContractRepository $contractRepository,
        private MessageBusInterface $commandBus,
        private AuditLogger $auditLogger,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(OrderCompleted $event): void
    {
        try {
            $this->requestOpenCycle($event);
        } catch (\Throwable $rawException) {
            $this->logger->error('Could not send the payment request for the open period at rental activation; the daily cron will send it.', [
                'order_id' => $event->orderId->toRfc4122(),
                'contract_id' => $event->contractId->toRfc4122(),
                'exception' => HandlerFailureUnwrap::unwrap($rawException),
            ]);
        }
    }

    private function requestOpenCycle(OrderCompleted $event): void
    {
        $contract = $this->contractRepository->get($event->contractId);
        $dueDate = $contract->nextBillingDate;

        if (null === $dueDate
            || !$contract->usesManualBillingTrack()
            || $contract->isFree()
            || $contract->isTerminated()
        ) {
            return;
        }

        $now = $this->clock->now();
        $today = $now->setTime(0, 0);

        // Not yet inside the request window: the cron sends it on its day.
        if (!ManualBillingReminderSchedule::fromOrder($contract->order)->isRequestWindowOpen($now, $dueDate)) {
            return;
        }

        if ($dueDate->setTime(0, 0) < $today && !$contract->isInPaymentGrace($now)) {
            $graceUntil = $today->modify(sprintf('+%d days', self::PAST_DUE_GRACE_DAYS));
            $contract->extendPaymentDeadline($graceUntil, $now);

            $this->auditLogger->log(
                entityType: 'contract',
                entityId: $contract->id->toRfc4122(),
                eventType: 'payment_deadline_extended',
                payload: [
                    'new_deadline' => $graceUntil->format('Y-m-d'),
                    'previous_anchor' => $dueDate->format('Y-m-d'),
                    'reason' => 'period already due at rental activation',
                ],
                orderId: $contract->order->id,
                userIdContext: $contract->user->id,
            );
        }

        $this->commandBus->dispatch(new DispatchManualBillingNotificationCommand(
            contractId: $contract->id,
            periodStart: $dueDate,
            stage: ManualBillingReminderSchedule::STAGE_INITIAL,
        ));
    }
}
