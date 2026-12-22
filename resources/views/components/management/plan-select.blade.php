@props(['plans'])

<label for="plan_id" class="form-label">Plan</label>
<select id="plan_id" name="plan_id" class="form-select @error('plan_id') is-invalid @enderror"
        @error('plan_id') aria-invalid="true" @enderror required>
    <option value="">Select a plan</option>
    @foreach($plans as $plan)
        <option value="{{ $plan->id }}" @selected((string) $plan->id === old('plan_id') || $plan->id === old('plan_id'))>
            {{ $plan->name }} ({{ ucfirst($plan->billing_cycle->value) }}, INR {{ $plan->base_price }})
        </option>
    @endforeach
</select>
