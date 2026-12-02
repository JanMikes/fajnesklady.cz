<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\EmailLog;

/**
 * Admin re-sends a logged e-mail verbatim (same recipients, subject and body)
 * — for a customer who lost it or found it in spam. The content is frozen at
 * the original send; for a fresh payment request use the order's actions.
 */
final readonly class ResendLoggedEmailCommand
{
    public function __construct(
        public EmailLog $emailLog,
    ) {
    }
}
