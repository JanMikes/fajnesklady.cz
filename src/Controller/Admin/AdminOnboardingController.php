<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Repository\OrderRepository;
use App\Service\Order\RentalRenewalResolver;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[Route('/portal/admin/onboarding', name: 'admin_onboarding')]
#[IsGranted('ROLE_ADMIN')]
final class AdminOnboardingController extends AbstractController
{
    public function __construct(
        private readonly OrderRepository $orderRepository,
        private readonly RentalRenewalResolver $renewalResolver,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * `?obnovit={orderId}` opens the form in rental-renewal mode, prefilled
     * from a rental that ended without notice (see RentalRenewalResolver).
     */
    public function __invoke(Request $request): Response
    {
        $renewalOfOrderId = $request->query->getString('obnovit');

        if ('' === $renewalOfOrderId) {
            return $this->render('admin/onboarding/index.html.twig', ['renewal' => null]);
        }

        $previous = Uuid::isValid($renewalOfOrderId)
            ? $this->orderRepository->find(Uuid::fromString($renewalOfOrderId))
            : null;
        if (null === $previous) {
            throw $this->createNotFoundException('Objednávka k obnovení neexistuje.');
        }

        $renewal = $this->renewalResolver->resolve($previous, $this->clock->now());

        if (null === $renewal || !$renewal->isEligible()) {
            $this->addFlash('error', null === $renewal
                ? 'Tento pronájem nelze obnovit: smlouva nebyla ukončena pro neplacení ani administrátorem.'
                : 'Pronájem už byl obnoven — pokračujte v nové objednávce.');

            return $this->redirectToRoute('admin_order_detail', [
                'id' => null !== $renewal?->liveRenewal ? $renewal->liveRenewal->id : $previous->id,
            ]);
        }

        return $this->render('admin/onboarding/index.html.twig', ['renewal' => $renewal]);
    }
}
