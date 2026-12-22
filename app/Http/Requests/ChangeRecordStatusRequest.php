<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class ChangeRecordStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        $merchant = $this->route('merchant');
        $record = $this->route('plan') ?? $this->route('customer');

        return $record === null
            ? Gate::allows('changeStatus', $merchant)
            : Gate::allows('update', [$record, $merchant]);
    }

    public function rules(): array
    {
        return ['active' => ['required', 'boolean']];
    }
}
