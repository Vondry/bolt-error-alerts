<?php

declare(strict_types=1);

namespace App\Payment;

use RuntimeException;

final class Gateway
{
    /**
     * Says more than it should, as libraries do.
     */
    public function charge(string $card, string $customer): never
    {
        throw new GatewayException(
            sprintf('Payment of %s failed: https://api.example.com/charge?key=abc123 answered 502, password=hunter2', $customer),
            0,
            new RuntimeException('Connection timed out')
        );
    }
}
