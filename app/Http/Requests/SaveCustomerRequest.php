<?php

namespace App\Http\Requests;

use App\Models\Customer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class SaveCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        $merchant = $this->route('merchant');
        $customer = $this->route('customer');

        return $customer instanceof Customer
            ? Gate::allows('update', [$customer, $merchant])
            : Gate::allows('create', [Customer::class, $merchant]);
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower($this->input('email'))]);
        }
    }

    public function rules(): array
    {
        $email = Rule::unique(Customer::class, 'email')->where('merchant_id', $this->route('merchant')->id);
        $customer = $this->route('customer');

        if ($customer instanceof Customer) {
            $email->ignore($customer);
        }

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', $email],
        ];
    }

    public function messages(): array
    {
        return ['email.unique' => 'This merchant already has a customer with that email address.'];
    }
}
