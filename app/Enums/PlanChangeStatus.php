<?php

namespace App\Enums;

enum PlanChangeStatus: string
{
    case Scheduled = 'scheduled';
    case Applied = 'applied';
    case Superseded = 'superseded';
    case Cancelled = 'cancelled';
    case Skipped = 'skipped';
}
