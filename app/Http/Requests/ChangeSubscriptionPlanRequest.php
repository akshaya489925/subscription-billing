<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class ChangeSubscriptionPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('changePlan', [$this->route('subscription'), $this->route('merchant')]);
    }

    public function rules(): array
    {
        return [
            'plan_id' => ['required', 'integer', 'min:1'],
            'confirmed' => ['accepted'],
        ];
    }
}
