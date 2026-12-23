<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Merchant;
use App\Models\User;

final class InvoicePolicy extends MerchantResourcePolicy
{
    public function generate(User $user, Merchant $merchant): bool
    {
        return $user->role === UserRole::MerchantAdmin && $this->viewAny($user, $merchant);
    }
}
