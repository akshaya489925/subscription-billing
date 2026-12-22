<?php

namespace App\Tenancy;

use App\Enums\UserRole;
use App\Models\Merchant;
use App\Models\User;

final class TenantAccess
{
    public function find(User $user, ?int $merchantId = null): ?Merchant
    {
        if (! $user->is_active || ! $user->hasValidRoleAssignment()) {
            return null;
        }

        $merchantId ??= $user->merchant_id;

        if ($merchantId === null || ($user->role === UserRole::MerchantAdmin && $user->merchant_id !== $merchantId)) {
            return null;
        }

        return Merchant::query()->where('status', true)->find($merchantId);
    }
}
