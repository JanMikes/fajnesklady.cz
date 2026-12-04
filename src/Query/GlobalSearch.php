<?php

declare(strict_types=1);

namespace App\Query;

use App\Value\SearchTerm;
use Symfony\Component\Uid\Uuid;

/**
 * Portal global search (⌘K) for admins and landlords.
 *
 * `$landlordScope` null = admin (sees everything); otherwise results are
 * restricted to that landlord's storages — always taken from the security
 * token, never from the request.
 *
 * @implements QueryMessage<GlobalSearchResult>
 */
final readonly class GlobalSearch implements QueryMessage
{
    public function __construct(
        public SearchTerm $term,
        public ?Uuid $landlordScope,
    ) {
    }
}
