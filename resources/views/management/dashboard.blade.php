@extends('layouts.admin')

@section('title', 'Merchant dashboard')

@section('content')
    @if($analytics === null)
        <div class="alert alert-danger" role="alert">
            <p class="mb-2">Dashboard data is temporarily unavailable.</p>
            <a class="alert-link" href="{{ url()->current() }}">Try again</a>
        </div>
    @else
        @php
            $format = static function (string $value): string {
                [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, null);
                return preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole)
                    . ($fraction === null ? '' : '.'.$fraction);
            };
            $cycle = $analytics['current_cycle_usage'];
            $revenue = $analytics['projected_overage_revenue'];
            $system = $analytics['system_status'];
            $trend = $analytics['daily_usage_trend'];
            $trendStart = $trend[0]['date'];
            $trendEnd = $trend[array_key_last($trend)]['date'];
        @endphp
        <div class="row g-3 mb-4">
            <div class="col-12 col-md-4">
                <section class="admin-panel dashboard-metric dashboard-metric-usage h-100 p-3 p-xl-4">
                    <h2 class="h6 text-body-secondary mb-2">Current billing cycle usage</h2>
                    <p class="h3 mb-2 text-break">{{ $format($cycle['total_units']) }} <span class="fs-6 fw-normal">units used</span></p>
                    <p class="small text-body-secondary mb-0">{{ $format($cycle['included_units']) }} prorated included units</p>
                </section>
            </div>
            <div class="col-12 col-md-4">
                <section class="admin-panel dashboard-metric dashboard-metric-revenue h-100 p-3 p-xl-4">
                    <h2 class="h6 text-body-secondary mb-2">Projected overage revenue</h2>
                    <p class="h3 mb-2 text-break">{{ $revenue['currency'] }} {{ $format($revenue['amount']) }}</p>
                    <p class="small text-body-secondary mb-0">Estimate for current billing cycles</p>
                </section>
            </div>
            <div class="col-12 col-md-4">
                <section class="admin-panel dashboard-metric dashboard-metric-plans h-100 p-3 p-xl-4">
                    <h2 class="h6 text-body-secondary mb-2">Active subscription plans</h2>
                    <ul class="list-unstyled mb-0">
                        @forelse($analytics['active_plans'] as $plan)
                            <li class="text-break {{ $loop->last ? '' : 'mb-2' }}">
                                <strong>{{ $plan->plan_name }}</strong>
                                <span class="small text-body-secondary">· {{ ucfirst($plan->billing_cycle) }} · {{ $plan->subscription_count }} {{ str('subscription')->plural((int) $plan->subscription_count) }}</span>
                            </li>
                        @empty
                            <li class="small text-body-secondary">No active subscriptions.</li>
                        @endforelse
                    </ul>
                </section>
            </div>
        </div>

        <div class="row g-3">
            <div class="col-12 col-xl-8 d-grid gap-3">
                <section class="admin-panel overflow-hidden" aria-labelledby="dashboard-top">
                    <div class="px-3 pt-3 pb-2">
                        <h2 id="dashboard-top" class="h5 mb-1">Top 5 customers by usage</h2>
                        <p class="small text-body-secondary mb-0">This month through the last completed UTC day</p>
                    </div>
                    @if($analytics['top_customers']->isEmpty())
                        <p class="px-3 pb-3 mb-0 text-body-secondary">No usage recorded this month.</p>
                    @else
                        <div class="table-responsive">
                            <table class="table align-middle mb-0" aria-labelledby="dashboard-top">
                                <thead>
                                    <tr><th scope="col">Customer</th><th scope="col" class="text-end">Usage units</th></tr>
                                </thead>
                                <tbody>
                                    @foreach($analytics['top_customers'] as $customer)
                                        <tr>
                                            <th scope="row" class="bg-transparent text-break">{{ $customer['customer_name'] }}</th>
                                            <td class="text-end">{{ $format($customer['total_usage']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </section>

                <section class="admin-panel p-3" aria-labelledby="dashboard-trend">
                    <h2 id="dashboard-trend" class="h5 mb-1">Last 30 days usage trend</h2>
                    <p class="small text-body-secondary mb-3">{{ $trendStart }} to {{ $trendEnd }} UTC</p>
                    @if($trendPeak > 0)
                        <div class="dashboard-trend d-flex align-items-end" aria-hidden="true">
                            @foreach($trend as $point)
                                <div class="dashboard-trend-bar"
                                     style="height: {{ 100 * ((float) $point['total_units'] / (float) $trendPeak) }}%"
                                     title="{{ $point['date'] }} · {{ $format($point['total_units']) }} units"></div>
                            @endforeach
                        </div>
                        <details class="mt-3">
                            <summary class="small">View daily totals</summary>
                            <div class="table-responsive mt-2">
                                <table class="table table-sm mb-0" aria-label="Daily usage totals">
                                    <thead><tr><th scope="col">UTC date</th><th scope="col" class="text-end">Usage units</th></tr></thead>
                                    <tbody>
                                        @foreach($trend as $point)
                                            <tr><td>{{ $point['date'] }}</td><td class="text-end">{{ $format($point['total_units']) }}</td></tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    @else
                        <p class="text-body-secondary mb-0">No usage recorded in the last 30 days.</p>
                    @endif
                </section>
            </div>

            <div class="col-12 col-xl-4 d-flex flex-column gap-3">
                <section class="admin-panel dashboard-churn p-3" aria-labelledby="dashboard-churn">
                    <h2 id="dashboard-churn" class="h5 mb-1">Churn risk</h2>
                    <p class="small text-body-secondary mb-3">Usage dropped more than 50% across matched days this month and last month.</p>
                    @forelse($analytics['churn_risk'] as $customer)
                        <div class="{{ $loop->last ? '' : 'border-bottom pb-2 mb-2' }}">
                            <p class="fw-semibold text-break mb-0">{{ $customer['customer_name'] }}</p>
                            <p class="small mb-0"><strong class="text-danger-emphasis">{{ $customer['percentage_decrease'] }}% decrease</strong>
                                · {{ $format($customer['previous_month_usage']) }} to {{ $format($customer['current_month_usage']) }} units</p>
                        </div>
                    @empty
                        <p class="text-body-secondary mb-0">{{ $analytics['churn_comparison']['days'] === 0 ? 'No completed days to compare yet.' : 'No customers meet the churn threshold.' }}</p>
                    @endforelse
                </section>

                <section class="admin-panel dashboard-system p-3" aria-labelledby="dashboard-system">
                    <h2 id="dashboard-system" class="h5 mb-3">System status</h2>
                    <dl class="small mb-0">
                        <dt>Plan pricing cache</dt>
                        <dd>{{ $system['cache_store'] }} · {{ $system['plan_cache_ttl_seconds'] }} seconds TTL</dd>
                        <dt>Daily usage aggregation</dt>
                        <dd>{{ $format((string) $system['aggregation_chunk_size']) }} rows per batch</dd>
                        <dt>Usage API rate limit</dt>
                        <dd class="mb-0">{{ $format((string) $system['usage_requests_per_minute']) }} requests per minute per token</dd>
                    </dl>
                </section>
            </div>
        </div>
    @endif
@endsection
