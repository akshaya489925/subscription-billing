<?php

namespace App\Enums;

enum TokenAbility: string
{
    case WriteUsage = 'usage:write';
    case ReadDashboard = 'dashboard:read';
}
