<?php

namespace App\Policies;

use App\Models\Merchant;
use App\Models\Subscription;
use App\Models\User;
use App\Tenancy\TenantAccess;
use Illuminate\Database\Eloquent\Model;

abstract class MerchantResourcePolicy
{
    public function __construct(protected TenantAccess $tenants) {}

    public function viewAny(User $user, ?Merchant $merchant = null): bool
    {
        return $merchant !== null && $this->tenants->find($user, $merchant->id) !== null;
    }

    public function view(User $user, Model $record, ?Merchant $merchant = null, ?Subscription $subscription = null): bool
    {
        $merchantId = $this->merchantId($record);
        $subscriptionId = $record instanceof Subscription ? $record->id : (int) ($record->subscription_id ?? 0);

        if ($merchantId === null || ($merchant !== null && $merchant->id !== $merchantId)) {
            return false;
        }

        if ($subscription !== null && ($subscription->id !== $subscriptionId || (int) $subscription->merchant_id !== $merchantId)) {
            return false;
        }

        return $this->tenants->find($user, $merchantId) !== null;
    }

    protected function merchantId(Model $record): ?int
    {
        return $record->merchant_id;
    }
}
