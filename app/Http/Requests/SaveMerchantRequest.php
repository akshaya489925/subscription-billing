<?php

namespace App\Http\Requests;

use App\Models\Merchant;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class SaveMerchantRequest extends FormRequest
{
    public function authorize(): bool
    {
        $merchant = $this->route('merchant');

        return $merchant instanceof Merchant
            ? Gate::allows('update', $merchant)
            : Gate::allows('create', Merchant::class);
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower($this->input('email'))]);
        }
    }

    public function rules(): array
    {
        $email = Rule::unique(Merchant::class, 'email');
        $merchant = $this->route('merchant');

        if ($merchant instanceof Merchant) {
            $email->ignore($merchant);
        }

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', $email],
        ];

        if (! ($merchant instanceof Merchant) && app()->environment('local')) {
            $rules['email'][] = Rule::unique(User::class, 'email');
        }

        return $rules;
    }
}
