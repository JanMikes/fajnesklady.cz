<?php

declare(strict_types=1);

namespace App\Exception;

use Symfony\Component\HttpKernel\Attribute\WithHttpStatus;
use Symfony\Component\Uid\Uuid;

#[WithHttpStatus(409)]
final class NoDebtToRequest extends \DomainException
{
    public static function forOrder(Uuid $orderId): self
    {
        return new self(sprintf('Objednávka "%s" nemá dluh, k jehož úhradě by šlo vyzvat.', $orderId->toRfc4122()));
    }
}
