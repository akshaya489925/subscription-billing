<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Date;

final class StoreUsageRequest extends FormRequest
{
    private CarbonImmutable $occurredAt;

    public function validationData(): array
    {
        return $this->isJson() ? $this->json()->all() : $this->request->all();
    }

    public function rules(): array
    {
        return [
            'event_id' => ['bail', 'required', 'string', 'regex:/\A[\x21-\x7E]{1,100}\z/'],
            'customer_id' => ['bail', 'required', $this->positiveInteger(...)],
            'units' => ['bail', 'required', $this->positiveInteger(...)],
            'occurred_at' => ['bail', 'required', 'string', $this->validateTimestamp(...)],
        ];
    }

    public function messages(): array
    {
        return ['event_id.regex' => 'The event ID must contain 1 to 100 visible ASCII characters without spaces.'];
    }

    public function occurredAt(): CarbonImmutable
    {
        return $this->occurredAt;
    }

    private function positiveInteger(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_int($value) && (! is_string($value) || ! preg_match('/\A[1-9][0-9]{0,18}\z/', $value))) {
            $fail('The :attribute field must be a positive integer.');

            return;
        }

        if (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            $fail('The :attribute field must be a positive integer within the signed 64-bit range.');
        }
    }

    private function validateTimestamp(string $attribute, string $value, Closure $fail): void
    {
        $message = 'Use an RFC 3339 timestamp with a timezone and up to six fractional digits.';

        if (! preg_match('/\A(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?(Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/', $value, $parts)) {
            $fail($message);

            return;
        }

        $offset = $parts[3] === 'Z' ? '+00:00' : $parts[3];
        $normalized = $parts[1].'.'.str_pad($parts[2], 6, '0').$offset;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.uP', $normalized);

        if ($date === false || $date->format('Y-m-d\TH:i:s.uP') !== $normalized) {
            $fail($message);

            return;
        }

        $this->occurredAt = CarbonImmutable::instance($date)->utc();
        if ($this->occurredAt->gt(Date::now('UTC'))) {
            $fail('The occurrence timestamp cannot be in the future.');
        }
    }
}
