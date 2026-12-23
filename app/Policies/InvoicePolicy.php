<?php

namespace App\Policies;

use App\Models\Merchant;
use App\Models\User;

final class InvoicePolicy extends MerchantResourcePolicy
{
    public function generate(User $user, Merchant $merchant): bool
    {
        return $this->viewAny($user, $merchant);
    }
}
