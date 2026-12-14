<?php

declare(strict_types=1);

namespace App\Service\Payment;

/**
 * FIO's API could not be used this run — unreachable, or it answered with
 * something that is not a transaction statement (typically FIO's own
 * maintenance window, e.g. Sunday evenings). An outage on FIO's side: the
 * cron still fails loudly, but with this one readable error instead of a
 * PHP warning + TypeError from inside the FIO library.
 */
final class FioApiUnavailable extends \RuntimeException
{
    public static function invalidResponse(int $statusCode, string $body): self
    {
        $snippet = trim(mb_substr(preg_replace('/\s+/', ' ', strip_tags($body)) ?? '', 0, 200));

        return new self(sprintf(
            'FIO API vrátilo neplatnou odpověď (HTTP %d, %s) — pravděpodobně údržba na straně FIO.',
            $statusCode,
            '' === $snippet ? 'prázdné tělo' : sprintf('„%s"', $snippet),
        ));
    }

    /**
     * Takes text, not the original exception: FIO wants the API token in the URL path, so
     * Guzzle's message and stack trace both carry it and must not travel along as `previous`.
     */
    public static function unreachable(string $redactedReason): self
    {
        return new self(sprintf('FIO API je nedostupné: %s', $redactedReason));
    }

    public static function failed(string $redactedReason): self
    {
        return new self(sprintf('FIO API selhalo: %s', $redactedReason));
    }
}
