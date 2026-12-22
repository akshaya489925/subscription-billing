<?php

namespace App\Http\Requests;

use App\Models\Subscription;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class StoreSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', [Subscription::class, $this->route('merchant')]);
    }

    public function rules(): array
    {
        return [
            'customer_id' => ['required', 'integer', 'min:1'],
            'plan_id' => ['required', 'integer', 'min:1'],
        ];
    }
}
