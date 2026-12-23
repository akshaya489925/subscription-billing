<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Merchant;
use App\Models\Subscription;
use App\Models\User;

final class SubscriptionPolicy extends MerchantResourcePolicy
{
    public function create(User $user, Merchant $merchant): bool
    {
        return $user->role === UserRole::MerchantAdmin && $this->viewAny($user, $merchant);
    }

    public function changePlan(User $user, Subscription $subscription, Merchant $merchant): bool
    {
        return $user->role === UserRole::MerchantAdmin && $this->view($user, $subscription, $merchant);
    }

    public function cancel(User $user, Subscription $subscription, Merchant $merchant): bool
    {
        return $user->role === UserRole::MerchantAdmin && $this->view($user, $subscription, $merchant);
    }
}
