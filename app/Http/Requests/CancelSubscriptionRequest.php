<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class CancelSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('cancel', [$this->route('subscription'), $this->route('merchant')]);
    }

    public function rules(): array
    {
        return ['confirmed' => ['accepted']];
    }
}
