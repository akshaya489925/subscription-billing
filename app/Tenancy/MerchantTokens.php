<?php

namespace App\Tenancy;

use App\Enums\TokenAbility;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\NewAccessToken;

final class MerchantTokens
{
    public function __construct(private TenantAccess $tenants) {}

    /** @param list<string> $abilities */
    public function issue(string $email, string $name, array $abilities): NewAccessToken
    {
        $allowed = array_column(TokenAbility::cases(), 'value');

        if ($abilities === [] || array_diff($abilities, $allowed) !== []) {
            throw ValidationException::withMessages([
                'abilities' => 'Select at least one supported ability: usage:write or dashboard:read.',
            ]);
        }

        return DB::transaction(function () use ($email, $name, $abilities): NewAccessToken {
            $user = User::query()->where('email', $email)->lockForUpdate()->first();
            $merchant = $user?->role === UserRole::MerchantAdmin ? $this->tenants->find($user) : null;

            if ($merchant === null) {
                throw ValidationException::withMessages(['email' => 'Select an active merchant administrator for an active merchant.']);
            }

            $token = $user->createToken($name, array_values(array_unique($abilities)), now()->addDays(30));
            $token->accessToken->forceFill(['merchant_id' => $merchant->id])->save();

            return $token;
        });
    }
}
