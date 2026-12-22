<?php

namespace App\Policies;

use App\Models\Merchant;
use App\Models\Plan;
use App\Models\User;

final class PlanPolicy extends MerchantResourcePolicy
{
    public function create(User $user, Merchant $merchant): bool
    {
        return $this->viewAny($user, $merchant);
    }

    public function update(User $user, Plan $record, ?Merchant $merchant = null): bool
    {
        return $this->view($user, $record, $merchant);
    }
}
