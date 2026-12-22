<?php

namespace App\Tenancy;

use Illuminate\Http\Request;

final readonly class TenantContext
{
    public function __construct(
        public int $merchantId,
        public string $merchantName,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $tenant = $request->attributes->get(self::class);

        abort_unless($tenant instanceof self, 403);

        return $tenant;
    }
}
