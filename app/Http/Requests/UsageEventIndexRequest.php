<?php

namespace App\Http\Requests;

use App\Models\UsageEvent;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

final class UsageEventIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewAny', [UsageEvent::class, $this->route('merchant')]);
    }

    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'to' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:from'],
            'customer' => ['nullable', 'string', 'max:255'],
            'event_id' => ['nullable', 'string', 'regex:/\A[\x21-\x7E]{1,100}\z/'],
            'cursor' => ['bail', 'nullable', 'string', 'max:512', $this->validateCursor(...)],
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->url();
    }

    private function validateCursor(string $attribute, string $value, Closure $fail): void
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        $cursor = $decoded === false ? null : json_decode($decoded, true, 4);

        if (! is_array($cursor) || ! is_bool($cursor['_pointsToNextItems'] ?? null)
            || Validator::make($cursor, [
                'usage_date' => ['required', 'date_format:Y-m-d'],
                'customer_id' => ['required', 'integer', 'min:1'],
                'id' => ['required', 'integer', 'min:1'],
            ])->fails()) {
            $fail('This pagination link is invalid. Apply the filters to start again.');
        }
    }
}
