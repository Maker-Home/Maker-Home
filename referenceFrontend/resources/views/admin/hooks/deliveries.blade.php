{{--
    The delivery log of the outgoing webhooks (App\Http\Controllers\Admin\Hooks\ShowWebhookDeliveries),
    filtered as listWebhookDeliveries takes it, a page at a time.
--}}
@php
    use App\ApiClient\HookName;
    use App\ApiClient\WebhookDeliveryState;
    use App\Support\Admin\IntegrationWords;
@endphp
<x-layouts.admin title="Webhook deliveries">
    <div class="page-header d-print-none">
        <h1 class="page-title">Webhook deliveries</h1>
        <p class="text-secondary mb-0">Each delivery to an outgoing webhook, with its tries and where it stands.</p>
    </div>

    <div class="card mb-3">
        <div class="card-body">
            <form method="get" action="{{ route('admin.webhookDeliveries') }}" class="row g-2 align-items-end" data-testid="deliveryFilters">
                @if ($subscriptionId !== null)
                    <input type="hidden" name="webhookSubscriptionId" value="{{ $subscriptionId }}">
                @endif
                <div class="col-12 col-md-4">
                    <label class="form-label" for="filterState">State</label>
                    <select class="form-select" id="filterState" name="state">
                        <option value="">Every state</option>
                        @foreach (WebhookDeliveryState::cases() as $case)
                            <option value="{{ $case->value }}" @selected($state === $case)>{{ IntegrationWords::deliveryState($case) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-md-4">
                    <label class="form-label" for="filterHook">Hook</label>
                    <select class="form-select" id="filterHook" name="hookName">
                        <option value="">Every hook</option>
                        @foreach (HookName::cases() as $case)
                            <option value="{{ $case->value }}" @selected($hookName === $case)>{{ $case->value }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-md-auto">
                    <button type="submit" class="btn btn-primary w-100">Show</button>
                </div>
            </form>
            @if ($subscriptionId !== null)
                <p class="mt-2 mb-0">Only the deliveries to <a href="{{ route('admin.webhooks.show', ['webhookSubscriptionId' => $subscriptionId]) }}">one subscription</a>. <a href="{{ route('admin.webhookDeliveries') }}">Show every subscription's</a>.</p>
            @endif
        </div>
    </div>

    <section class="card" aria-labelledby="deliveriesTitle">
        <div class="card-header"><h2 class="card-title" id="deliveriesTitle">Deliveries</h2></div>
        @if ($deliveries === [])
            <div class="card-body"><p class="mb-0" data-testid="noDeliveries">No delivery fits.</p></div>
        @else
            <div class="table-responsive" tabindex="0" role="region" aria-label="The deliveries, which scroll sideways on a narrow screen">
                <table class="table card-table table-vcenter" data-testid="deliveries">
                    <thead>
                        <tr>
                            <th scope="col">Hook</th>
                            <th scope="col">State</th>
                            <th scope="col">Tries</th>
                            <th scope="col">Last try</th>
                            <th scope="col">Last answer</th>
                            <th scope="col">Next try</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($deliveries as $delivery)
                            <tr data-testid="delivery">
                                <td><a href="{{ route('admin.webhookDeliveries.show', ['webhookDeliveryId' => $delivery->id]) }}">{{ is_string($delivery->hookName) ? $delivery->hookName : $delivery->hookName->value }}</a></td>
                                <td><span class="badge {{ IntegrationWords::stateBadge($delivery->state) }}">{{ IntegrationWords::deliveryState($delivery->state) }}</span></td>
                                <td>{{ $delivery->attempts }}</td>
                                <td><x-admin.moment :at="$delivery->lastAttemptAt" /></td>
                                <td>{{ $delivery->lastStatus ?? 'None' }}</td>
                                <td><x-admin.moment :at="$delivery->nextAttemptAt" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <div class="card-footer">
            <x-admin.pager :first="$firstPage" :next="$nextPage" label="Pages of the deliveries" />
        </div>
    </section>
</x-layouts.admin>
