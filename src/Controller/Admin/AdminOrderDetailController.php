<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Repository\AuditLogRepository;
use App\Repository\BankTransactionAllocationRepository;
use App\Repository\BankTransactionRepository;
use App\Repository\ContractPriceChangeRepository;
use App\Repository\ContractProlongationRepository;
use App\Repository\ContractRepository;
use App\Repository\EmailLogRepository;
use App\Repository\FineRepository;
use App\Repository\HandoverProtocolRepository;
use App\Repository\InvoiceRepository;
use App\Repository\ManualPaymentRequestRepository;
use App\Repository\OrderRepository;
use App\Repository\PaymentRefundRepository;
use App\Repository\PaymentRepository;
use App\Service\Billing\UnrequestedOpenCycle;
use App\Service\ContractService;
use App\Service\Order\AdminOrderStageFactory;
use App\Service\Order\OrderPaymentOverviewFactory;
use App\Service\Order\RentalRenewalResolver;
use App\Service\Overdue\OverdueChecker;
use App\Service\PriceCalculator;
use App\Service\Refund\RefundablePaymentResolver;
use App\Service\Security\OrderVoter;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[Route('/portal/admin/orders/{id}', name: 'admin_order_detail', requirements: ['id' => '[0-9a-f-]{36}'])]
#[IsGranted('ROLE_ADMIN')]
final class AdminOrderDetailController extends AbstractController
{
    public function __construct(
        private readonly OrderRepository $orderRepository,
        private readonly ContractRepository $contractRepository,
        private readonly ContractPriceChangeRepository $priceChangeRepository,
        private readonly ContractProlongationRepository $prolongationRepository,
        private readonly AuditLogRepository $auditLogRepository,
        private readonly BankTransactionRepository $bankTransactionRepository,
        private readonly BankTransactionAllocationRepository $allocationRepository,
        private readonly EmailLogRepository $emailLogRepository,
        private readonly FineRepository $fineRepository,
        private readonly HandoverProtocolRepository $handoverProtocolRepository,
        private readonly InvoiceRepository $invoiceRepository,
        private readonly ManualPaymentRequestRepository $manualPaymentRequestRepository,
        private readonly PaymentRepository $paymentRepository,
        private readonly ContractService $contractService,
        private readonly PriceCalculator $priceCalculator,
        private readonly OverdueChecker $overdueChecker,
        private readonly OrderPaymentOverviewFactory $paymentOverviewFactory,
        private readonly AdminOrderStageFactory $stageFactory,
        private readonly ClockInterface $clock,
        private readonly PaymentRefundRepository $paymentRefundRepository,
        private readonly RefundablePaymentResolver $refundablePaymentResolver,
        private readonly RentalRenewalResolver $renewalResolver,
        private readonly UnrequestedOpenCycle $unrequestedOpenCycle,
    ) {
    }

    public function __invoke(string $id): Response
    {
        $order = $this->orderRepository->get(Uuid::fromString($id));
        $this->denyAccessUnlessGranted(OrderVoter::VIEW, $order);

        $storage = $order->storage;
        $storageType = $storage->storageType;
        $place = $storage->getPlace();
        $contract = $this->contractRepository->findByOrder($order);
        $invoices = $this->invoiceRepository->findAllByOrder($order);
        $handoverProtocol = null !== $contract
            ? $this->handoverProtocolRepository->findByContract($contract)
            : null;
        $now = $this->clock->now();

        $daysRemaining = null;
        $canTerminate = false;
        $potentialTerminationDebtInHaler = 0;
        $refundablePayment = null;

        if (null !== $contract) {
            $daysRemaining = $this->contractService->getDaysRemaining($contract, $now);
            $canTerminate = $this->isGranted('CONTRACT_TERMINATE', $contract);
            if (!$contract->isTerminated()) {
                $potentialTerminationDebtInHaler = $this->contractService->calculateOutstandingDebt($contract, $now);
                if ($canTerminate) {
                    $refundablePayment = $this->refundablePaymentResolver->resolve($contract);
                }
            }
        }

        $paymentSchedule = $this->priceCalculator->buildScheduleFromOrder($order);
        $totalPaid = $this->paymentRepository->sumPaidForOrder($order, $contract);

        $isUserOverdue = [] !== $this->overdueChecker->filterOverdueUserIds(
            $now,
            [$order->user->id],
        );

        $priceChanges = null !== $contract
            ? $this->priceChangeRepository->findByContractOrderedByDate($contract)
            : [];

        $prolongations = null !== $contract
            ? $this->prolongationRepository->findByContractOrderedByDate($contract)
            : [];

        $fines = null !== $contract
            ? $this->fineRepository->findByContract($contract)
            : [];
        $fineInvoices = $this->invoiceRepository->findByFines($fines);

        $emailLogs = $this->emailLogRepository->findByOrderId($order->id);
        $auditLogs = $this->auditLogRepository->findForOrderTimeline($order->id);

        $pendingManualPayment = null;
        $hasResendableManualPayment = false;
        if (null !== $contract && $contract->usesManualBillingTrack()) {
            $pendingManualPayment = $this->manualPaymentRequestRepository->findPendingForCurrentCycle($contract, $now);
            $hasResendableManualPayment = !$contract->isTerminated()
                && (null !== $this->manualPaymentRequestRepository->findOldestPending($contract)
                    || $this->unrequestedOpenCycle->exists($contract, $now));
        }

        $mismatchTransactions = $this->bankTransactionRepository->findAmountMismatchByOrder($order);
        // Compare like with like. Debt settlement moves real money but creates no
        // Payment row, so counting it here would make every order that paid a debt
        // by transfer look like a pairing error — and since spec 089 offers bank
        // transfer for the debt on every order, that would be most of them.
        // Subtracting (rather than summing revenue allocations) keeps the check
        // working for pre-091 rows, which have no allocation records at all.
        $bankTransferReceivedTotal = $this->bankTransactionRepository->sumReceivedByOrder($order)
            - $this->allocationRepository->sumDebtAllocationsForOrder($order);

        // The overdue view of THIS contract (the user-level flag above also
        // fires for the customer's other rentals).
        $orderOverdueView = null;
        if (null !== $contract) {
            foreach ($this->overdueChecker->findOverdueViewsForUser($now, $order->user->id) as $view) {
                if ($view->contract->id->equals($contract->id)) {
                    $orderOverdueView = $view;

                    break;
                }
            }
        }

        // Null unless the rental ended without notice (non-payment / admin).
        $renewal = $this->renewalResolver->resolve($order, $now);

        $stage = $this->stageFactory->build(
            order: $order,
            contract: $contract,
            overdueView: $orderOverdueView,
            pendingManualPayment: $pendingManualPayment,
            amountMismatchCount: count($mismatchTransactions),
            now: $now,
            renewal: $renewal,
        );

        $paymentOverview = $this->paymentOverviewFactory->build(
            order: $order,
            contract: $contract,
            payments: $this->paymentRepository->findAllForOrder($order, $contract),
            requests: null !== $contract ? $this->manualPaymentRequestRepository->findAllByContract($contract) : [],
            now: $now,
            refunds: $this->paymentRefundRepository->findByOrder($order),
        );

        return $this->render('admin/order/detail.html.twig', [
            'order' => $order,
            'storage' => $storage,
            'storageType' => $storageType,
            'place' => $place,
            'contract' => $contract,
            'invoices' => $invoices,
            'daysRemaining' => $daysRemaining,
            'canTerminate' => $canTerminate,
            'potentialTerminationDebtInHaler' => $potentialTerminationDebtInHaler,
            'refundablePayment' => $refundablePayment,
            'paymentSchedule' => $paymentSchedule,
            'totalPaid' => $totalPaid,
            'isUserOverdue' => $isUserOverdue,
            'priceChanges' => $priceChanges,
            'prolongations' => $prolongations,
            'now' => $now,
            'handoverProtocol' => $handoverProtocol,
            'fines' => $fines,
            'fineInvoices' => $fineInvoices,
            'emailLogs' => $emailLogs,
            'auditLogs' => $auditLogs,
            'hasResendableManualPayment' => $hasResendableManualPayment,
            'mismatchTransactions' => $mismatchTransactions,
            'bankTransferReceivedTotal' => $bankTransferReceivedTotal,
            'stage' => $stage,
            'paymentOverview' => $paymentOverview,
            'renewal' => $renewal,
        ]);
    }
}
