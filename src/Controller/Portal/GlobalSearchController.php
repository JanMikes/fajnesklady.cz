<?php

declare(strict_types=1);

namespace App\Controller\Portal;

use App\Entity\User;
use App\Query\GlobalSearch;
use App\Query\QueryBus;
use App\Value\SearchTerm;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * JSON backend of the portal search palette (⌘K, templates/portal/_global_search.html.twig).
 *
 * Admin sees everything; a landlord only what hangs off storages they own.
 * The scope comes from the logged-in user, never from the request.
 */
#[Route('/portal/hledat', name: 'portal_global_search', methods: ['GET'])]
#[IsGranted('ROLE_LANDLORD')]
final class GlobalSearchController extends AbstractController
{
    public function __construct(
        private readonly QueryBus $queryBus,
    ) {
    }

    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        $term = SearchTerm::fromInput($request->query->getString('q'));

        if (null === $term) {
            $response = new JsonResponse(['query' => '', 'groups' => []]);
        } else {
            $response = new JsonResponse($this->queryBus->handle(new GlobalSearch(
                term: $term,
                landlordScope: $this->isGranted('ROLE_ADMIN') ? null : $user->id,
            )));
        }

        // Personal data, scoped per user — never cache in shared caches.
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
