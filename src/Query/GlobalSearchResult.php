<?php

declare(strict_types=1);

namespace App\Query;

final readonly class GlobalSearchResult implements \JsonSerializable
{
    /**
     * @param list<GlobalSearchGroup> $groups non-empty groups, most relevant first
     */
    public function __construct(
        public string $query,
        public array $groups,
    ) {
    }

    public function group(string $key): ?GlobalSearchGroup
    {
        foreach ($this->groups as $group) {
            if ($group->key === $key) {
                return $group;
            }
        }

        return null;
    }

    /**
     * @return array{query: string, groups: list<GlobalSearchGroup>}
     */
    public function jsonSerialize(): array
    {
        return ['query' => $this->query, 'groups' => $this->groups];
    }
}
