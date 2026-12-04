<?php

declare(strict_types=1);

namespace App\Controller\Portal;

use App\Repository\ContractRepository;
use App\Repository\FineRepository;
use App\Repository\HandoverProtocolRepository;
use App\Repository\InvoiceRepository;
use App\Repository\ManualPaymentRequestRepository;
use App\Repository\OrderRepository;
use App\Repository\PaymentRefundRepository;
use App\Repository\PaymentRepository;
use App\Service\ContractService;
use App\Service\Order\OrderPaymentOverviewFactory;
use App\Service\PriceCalculator;
use App\Service\Security\ContractVoter;
use App\Service\Security\OrderVoter;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[Route('/portal/landlord/orders/{id}', name: 'portal_landlord_order_detail', requirements: ['id' => '[0-9a-f-]{36}'])]
#[IsGranted('ROLE_LANDLORD')]
final class LandlordOrderDetailController extends AbstractController
{
    public function __construct(
        private readonly OrderRepository $orderRepository,
        private readonly ContractRepository $contractRepository,
        private readonly HandoverProtocolRepository $handoverProtocolRepository,
        private readonly InvoiceRepository $invoiceRepository,
        private readonly FineRepository $fineRepository,
        private readonly PaymentRepository $paymentRepository,
        private readonly ContractService $contractService,
        private readonly PriceCalculator $priceCalculator,
        private readonly ManualPaymentRequestRepository $manualPaymentRequestRepository,
        private readonly PaymentRefundRepository $paymentRefundRepository,
        private readonly OrderPaymentOverviewFactory $paymentOverviewFactory,
        private readonly ClockInterface $clock,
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
        $invoice = $this->invoiceRepository->findByOrder($order);
        $handoverProtocol = null !== $contract
            ? $this->handoverProtocolRepository->findByContract($contract)
            : null;
        $now = $this->clock->now();

        $daysRemaining = null;
        $canTerminate = false;

        if (null !== $contract) {
            $daysRemaining = $this->contractService->getDaysRemaining($contract, $now);
            $canTerminate = $this->isGranted(ContractVoter::TERMINATE, $contract);
        }

        $paymentSchedule = $this->priceCalculator->buildScheduleFromOrder($order);
        $totalPaid = $this->paymentRepository->sumPaidForOrder($order, $contract);

        $fines = null !== $contract ? $this->fineRepository->findByContract($contract) : [];

        $paymentOverview = $this->paymentOverviewFactory->build(
            order: $order,
            contract: $contract,
            payments: $this->paymentRepository->findAllForOrder($order, $contract),
            requests: null !== $contract ? $this->manualPaymentRequestRepository->findAllByContract($contract) : [],
            now: $now,
            refunds: $this->paymentRefundRepository->findByOrder($order),
        );

        return $this->render('portal/landlord/order/detail.html.twig', [
            'order' => $order,
            'storage' => $storage,
            'storageType' => $storageType,
            'place' => $place,
            'contract' => $contract,
            'invoice' => $invoice,
            'daysRemaining' => $daysRemaining,
            'canTerminate' => $canTerminate,
            'paymentSchedule' => $paymentSchedule,
            'totalPaid' => $totalPaid,
            'paymentOverview' => $paymentOverview,
            'now' => $now,
            'handoverProtocol' => $handoverProtocol,
            'fines' => $fines,
            'fineInvoices' => $this->invoiceRepository->findByFines($fines),
        ]);
    }
}
