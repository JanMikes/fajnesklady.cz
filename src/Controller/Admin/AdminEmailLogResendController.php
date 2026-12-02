<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Command\ResendLoggedEmailCommand;
use App\Repository\EmailLogRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[Route('/portal/admin/email-log/{id}/resend', name: 'admin_email_log_resend', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['POST'])]
#[IsGranted('ROLE_ADMIN')]
final class AdminEmailLogResendController extends AbstractController
{
    public function __construct(
        private readonly EmailLogRepository $emailLogRepository,
        private readonly MessageBusInterface $commandBus,
    ) {
    }

    public function __invoke(string $id): Response
    {
        $log = $this->emailLogRepository->get(Uuid::fromString($id));

        if (!$log->canBeResent()) {
            $this->addFlash('error', 'Tento e-mail nelze znovu odeslat — obsahoval přílohy, které se neukládají.');

            return $this->redirectToRoute('admin_email_log_detail', ['id' => $id]);
        }

        $this->commandBus->dispatch(new ResendLoggedEmailCommand($log));

        $this->addFlash('success', 'E-mail byl znovu odeslán. Nový záznam se v seznamu odeslaných e-mailů objeví po odeslání.');

        return $this->redirectToRoute('admin_email_log_detail', ['id' => $id]);
    }
}
