<?php

declare(strict_types=1);

namespace App\Query;

/**
 * One result section of the search palette.
 *
 * `total` counts every match (the hits are capped); `moreUrl` opens the full
 * list page pre-filtered with the query, when such a page exists for the
 * viewer — its own matching may differ slightly, hence no count promise in
 * the link label.
 */
final readonly class GlobalSearchGroup implements \JsonSerializable
{
    /**
     * @param list<GlobalSearchHit> $hits
     */
    public function __construct(
        public string $key,
        public string $label,
        public array $hits,
        public int $total,
        public int $topScore,
        public ?string $moreUrl = null,
    ) {
    }

    /**
     * @return array{key: string, label: string, hits: list<GlobalSearchHit>, total: int, moreUrl: string|null}
     */
    public function jsonSerialize(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'hits' => $this->hits,
            'total' => $this->total,
            'moreUrl' => $this->moreUrl,
        ];
    }
}
