<?php

declare(strict_types=1);

namespace App\Query;

/**
 * One row in the search palette. Plain strings only — the client renders them
 * with textContent, never as HTML.
 */
final readonly class GlobalSearchHit implements \JsonSerializable
{
    public const string TONE_GREEN = 'green';
    public const string TONE_AMBER = 'amber';
    public const string TONE_RED = 'red';
    public const string TONE_BLUE = 'blue';
    public const string TONE_GRAY = 'gray';

    public function __construct(
        public string $type,
        public string $id,
        public string $title,
        public string $url,
        public ?string $subtitle = null,
        public ?string $meta = null,
        public ?string $badge = null,
        public string $tone = self::TONE_GRAY,
        /** @var list<array{label: string, tone: string}> extra pills (debt, overdue, …) */
        public array $flags = [],
        public ?string $badgeTitle = null,
    ) {
    }

    /**
     * @return array<string, string|list<array{label: string, tone: string}>|null>
     */
    public function jsonSerialize(): array
    {
        return [
            'type' => $this->type,
            'id' => $this->id,
            'title' => $this->title,
            'subtitle' => $this->subtitle,
            'meta' => $this->meta,
            'badge' => $this->badge,
            'tone' => $this->tone,
            'badgeTitle' => $this->badgeTitle,
            'flags' => $this->flags,
            'url' => $this->url,
        ];
    }
}
