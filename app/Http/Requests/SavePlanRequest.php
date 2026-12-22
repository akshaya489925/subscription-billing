<?php

namespace App\Http\Requests;

use App\Enums\BillingCycle;
use App\Models\Plan;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class SavePlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        $merchant = $this->route('merchant');
        $plan = $this->route('plan');

        return $plan instanceof Plan
            ? Gate::allows('update', [$plan, $merchant])
            : Gate::allows('create', [Plan::class, $merchant]);
    }

    public function rules(): array
    {
        $name = Rule::unique(Plan::class, 'name')->where('merchant_id', $this->route('merchant')->id);
        $plan = $this->route('plan');

        if ($plan instanceof Plan) {
            $name->ignore($plan);
        }

        return [
            'name' => ['required', 'string', 'max:255', $name],
            'base_price' => ['required', 'regex:/\A[0-9]{1,10}(?:\.[0-9]{1,2})?\z/'],
            'billing_cycle' => ['required', Rule::enum(BillingCycle::class)],
            'included_units' => ['required', 'integer', 'min:0'],
            'overage_rate' => ['required', 'regex:/\A[0-9]{1,6}(?:\.[0-9]{1,6})?\z/'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.unique' => 'This merchant already has a plan with that name.',
            'base_price.regex' => 'Enter a non-negative price with up to 10 digits before the decimal and 2 after it.',
            'overage_rate.regex' => 'Enter a non-negative rate with up to 6 digits before and after the decimal.',
        ];
    }
}
