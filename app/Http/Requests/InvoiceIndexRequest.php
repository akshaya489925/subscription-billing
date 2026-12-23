<?php

namespace App\Http\Requests;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class InvoiceIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewAny', [Invoice::class, $this->route('merchant')]);
    }

    public function rules(): array
    {
        return [
            'customer' => ['nullable', 'string', 'max:255'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'status' => ['nullable', Rule::enum(InvoiceStatus::class)],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->url();
    }
}
