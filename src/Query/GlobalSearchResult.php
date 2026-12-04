<?php

declare(strict_types=1);

namespace App\Query;

final readonly class GlobalSearchResult implements \JsonSerializable
{
    /**
     * @param list<GlobalSearchHit> $orders
     * @param list<GlobalSearchHit> $customers
     * @param list<GlobalSearchHit> $storages
     * @param list<GlobalSearchHit> $places
     * @param list<string>          $groupOrder group keys, most relevant first
     */
    public function __construct(
        public string $query,
        public array $orders,
        public array $customers,
        public array $storages,
        public array $places,
        public array $groupOrder = ['orders', 'customers', 'storages', 'places'],
    ) {
    }

    public function isEmpty(): bool
    {
        return [] === $this->orders && [] === $this->customers && [] === $this->storages && [] === $this->places;
    }

    /**
     * Groups in {@see self::$groupOrder}; the client keeps this order, so the
     * first hit (what Enter opens) is the best identifier match.
     *
     * @return array{query: string, groups: list<array{key: string, label: string, hits: list<GlobalSearchHit>}>}
     */
    public function jsonSerialize(): array
    {
        $all = [
            'orders' => ['Objednávky', $this->orders],
            'customers' => ['Zákazníci', $this->customers],
            'storages' => ['Skladovací jednotky', $this->storages],
            'places' => ['Pobočky', $this->places],
        ];

        $groups = [];
        foreach ($this->groupOrder as $key) {
            [$label, $hits] = $all[$key];
            if ([] !== $hits) {
                $groups[] = ['key' => $key, 'label' => $label, 'hits' => $hits];
            }
        }

        return ['query' => $this->query, 'groups' => $groups];
    }
}
