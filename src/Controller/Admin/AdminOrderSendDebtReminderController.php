<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Command\SendDebtPaymentRequestCommand;
use App\Exception\NoDebtToRequest;
use App\Repository\OrderRepository;
use App\Service\Messenger\HandlerFailureUnwrap;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * (Re)sends the "Výzva k úhradě dluhu" e-mail — for the debt left on a
 * terminated contract and/or the onboarding debt from a previous contract.
 * Safe to repeat: every send reads the current remaining amount.
 */
#[Route('/portal/admin/orders/{id}/send-debt-reminder', name: 'admin_order_send_debt_reminder', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['POST'])]
#[IsGranted('ROLE_ADMIN')]
final class AdminOrderSendDebtReminderController extends AbstractController
{
    public function __construct(
        private readonly OrderRepository $orderRepository,
        private readonly MessageBusInterface $commandBus,
    ) {
    }

    public function __invoke(string $id): Response
    {
        $order = $this->orderRepository->get(Uuid::fromString($id));

        try {
            $this->commandBus->dispatch(new SendDebtPaymentRequestCommand($order));
        } catch (HandlerFailedException $e) {
            if (!HandlerFailureUnwrap::unwrap($e) instanceof NoDebtToRequest) {
                throw $e;
            }

            $this->addFlash('error', 'Nelze odeslat — objednávka nemá evidovaný dluh k úhradě.');

            return $this->redirectToRoute('admin_order_detail', ['id' => $id]);
        }

        $this->addFlash('success', 'Výzva k úhradě dluhu byla odeslána.');

        return $this->redirectToRoute('admin_order_detail', ['id' => $id]);
    }
}
