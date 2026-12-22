@props(['status'])

<span class="badge rounded-pill {{ $status === \App\Enums\SubscriptionStatus::Active ? 'text-bg-success' : 'text-bg-secondary' }}">
    {{ ucfirst($status->value) }}
</span>
