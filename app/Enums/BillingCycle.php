<?php

namespace App\Enums;

use Carbon\CarbonImmutable;

enum BillingCycle: string
{
    case Monthly = 'monthly';
    case Yearly = 'yearly';

    public function calendarStart(CarbonImmutable $date): CarbonImmutable
    {
        $utc = $date->utc();

        return match ($this) {
            self::Monthly => $utc->startOfMonth(),
            self::Yearly => $utc->startOfYear(),
        };
    }

    public function calendarEnd(CarbonImmutable $date): CarbonImmutable
    {
        $start = $this->calendarStart($date);

        return match ($this) {
            self::Monthly => $start->addMonth(),
            self::Yearly => $start->addYear(),
        };
    }
}
