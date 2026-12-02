<?php

declare(strict_types=1);

namespace App\Exception;

use Symfony\Component\HttpKernel\Attribute\WithHttpStatus;
use Symfony\Component\Uid\Uuid;

#[WithHttpStatus(409)]
final class EmailLogNotResendable extends \DomainException
{
    public static function withId(Uuid $id): self
    {
        return new self(sprintf('E-mail "%s" nelze znovu odeslat (obsahoval přílohy nebo nemá tělo).', $id->toRfc4122()));
    }
}
