<?php

namespace App\Exceptions;

use RuntimeException;

final class BillingUsageNotReady extends RuntimeException
{
    /** @param list<string> $usageDates */
    public function __construct(string $message, public readonly array $usageDates = [])
    {
        parent::__construct($message);
    }
}
