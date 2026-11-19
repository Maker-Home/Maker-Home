{{--
    The delivery log of the outgoing webhooks (App\Http\Controllers\Admin\Hooks\ShowWebhookDeliveries),
    filtered as listWebhookDeliveries takes it: by where each stands, with plain choices that are links,
    and by event, from the catalogue's long list; a page at a time. On a phone the table stacks.
--}}
@php
    use App\ApiClient\HookName;
    use App\ApiClient\WebhookDeliveryState;
    use App\Support\Admin\IntegrationWords;
    $kept = array_filter(['webhookSubscriptionId' => $subscriptionId, 'hookName' => $hookName?->value]);
    $chips = [['label' => 'All', 'href' => route('admin.webhookDeliveries', $kept), 'current' => $state === null]];
    foreach (WebhookDeliveryState::cases() as $case) {
        $chips[] = ['label' => IntegrationWords::deliveryState($case), 'href' => route('admin.webhookDeliveries', [...$kept, 'state' => $case->value]), 'current' => $state === $case];
    }
    $filtered = $state !== null || $hookName !== null;
@endphp
<x-layouts.admin title="Webhook deliveries">
    <x-page-header title="Webhook deliveries">Every message sent to an outgoing webhook, and whether it arrived.</x-page-header>
    @include('admin.hooks.pages', ['at' => 'deliveries'])

    @inject('access', 'App\Services\Admin\CurrentPerson')
    <x-tabs label="Outgoing webhooks" :tabs="['admin.webhooks' => 'Webhooks', 'admin.webhookDeliveries' => 'Deliveries']" class="mb-3"
            :disabled="\App\Support\Kit\NoPermission::tabs(['admin.webhooks' => \App\ApiClient\PermissionKey::SystemWebhookSubscriptionView, 'admin.webhookDeliveries' => \App\ApiClient\PermissionKey::SystemWebhookDeliveryView], $access->holds(...))" />

    @if ($subscriptionId !== null)
        <p data-testid="oneSubscription">Showing only the deliveries to <a href="{{ route('admin.webhooks.show', ['webhookSubscriptionId' => $subscriptionId]) }}">one outgoing webhook</a>. <a href="{{ route('admin.webhookDeliveries') }}">Show all deliveries</a>.</p>
    @endif

    <x-chips label="Show deliveries by status" :chips="$chips" class="mb-2" />
    <x-filters :action="route('admin.webhookDeliveries')" id="deliveryFilters" :active="$hookName !== null ? 1 : 0" label="Filter the deliveries by what happened" class="mb-3" data-testid="deliveryFilters">
        @if ($subscriptionId !== null)
            <input type="hidden" name="webhookSubscriptionId" value="{{ $subscriptionId }}">
        @endif
        @if ($state !== null)
            <input type="hidden" name="state" value="{{ $state->value }}">
        @endif
        <div>
            <label class="form-label" for="filterHook">What happened</label>
            <select class="form-select" id="filterHook" name="hookName">
                <option value="">All</option>
                @foreach (HookName::cases() as $case)
                    <option value="{{ $case->value }}" @selected($hookName === $case)>{{ IntegrationWords::hook($case) }}</option>
                @endforeach
            </select>
        </div>
    </x-filters>

    <section class="card" aria-labelledby="deliveriesTitle">
        <div class="card-header"><h2 class="card-title" id="deliveriesTitle">Deliveries</h2></div>
        @if ($deliveries === [])
            <div class="card-body">
                <x-empty testid="noDeliveries">
                    {{ $filtered ? 'No results.' : 'Nothing has been sent yet.' }}
                    @if ($filtered)
                        <x-slot:action><a class="btn btn-outline-secondary" href="{{ route('admin.webhookDeliveries', array_filter(['webhookSubscriptionId' => $subscriptionId])) }}">Show all</a></x-slot:action>
                    @endif
                </x-empty>
            </div>
        @else
            <x-table label="The deliveries" :headings="['What happened', 'Status', 'Attempts', 'Last attempt', 'Last response', 'Next attempt']" data-testid="deliveries">
                @foreach ($deliveries as $delivery)
                    <tr data-testid="delivery">
                        <td><a href="{{ route('admin.webhookDeliveries.show', ['webhookDeliveryId' => $delivery->id]) }}">{{ IntegrationWords::hook($delivery->hookName) }}</a></td>
                        <td><span class="badge {{ IntegrationWords::stateBadge($delivery->state) }}">{{ IntegrationWords::deliveryState($delivery->state) }}</span></td>
                        <td>{{ $delivery->attempts }}</td>
                        <td><x-moment :at="$delivery->lastAttemptAt" /></td>
                        <td>{{ IntegrationWords::reply($delivery->lastStatus) }}</td>
                        <td><x-moment :at="$delivery->nextAttemptAt" /></td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager :first="$firstPage" :next="$nextPage" label="Pages of the deliveries" footer />
    </section>
</x-layouts.admin>
