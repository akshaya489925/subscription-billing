<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Merchant;
use App\Models\User;
use App\Tenancy\TenantAccess;

final class MerchantPolicy
{
    public function __construct(private TenantAccess $tenants) {}

    public function viewAny(User $user): bool
    {
        return $user->is_active && $user->hasValidRoleAssignment() && $user->role === UserRole::SuperAdmin;
    }

    public function view(User $user, Merchant $merchant): bool
    {
        return $this->viewAny($user) || $this->tenants->find($user, $merchant->id) !== null;
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Merchant $merchant): bool
    {
        return $this->view($user, $merchant);
    }

    public function changeStatus(User $user, Merchant $merchant): bool
    {
        return $this->viewAny($user);
    }
}
