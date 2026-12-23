<?php

namespace App\Policies;

use App\Models\Customer;
use App\Enums\UserRole;
use App\Models\Merchant;
use App\Models\User;

final class CustomerPolicy extends MerchantResourcePolicy
{
    public function create(User $user, Merchant $merchant): bool
    {
        return $user->role === UserRole::MerchantAdmin && $this->viewAny($user, $merchant);
    }

    public function update(User $user, Customer $record, ?Merchant $merchant = null): bool
    {
        return $user->role === UserRole::MerchantAdmin && $this->view($user, $record, $merchant);
    }
}
