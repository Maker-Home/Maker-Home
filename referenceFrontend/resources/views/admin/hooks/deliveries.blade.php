{{--
    The delivery log of the outgoing webhooks (App\Http\Controllers\Admin\Hooks\ShowWebhookDeliveries,
    ADM-1): $deliveries is a page of listWebhookDeliveries and $cursor the page's cursor. Over it stands the
    list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\Hooks\WebhookDeliveryList): Views, with the built-in views Waiting,
    Delivered and Failed; then one form with Status and What happened, sent by its one Apply; then Clear
    all. The outgoing webhook a webhook's page sets has no pill: a line says the list shows its deliveries
    alone, with Show all deliveries, which clears that filter and keeps the others. $deliveries is null
    where the API refused, with $listRefusal then, shown above the deliveries. $filtered says whether a
    filter of the bar is set, and $kept is the address's filters, for the pager. A status and what happened
    are worded by App\Support\Admin\IntegrationWords, as the bar's choices are. Each row leads to its page with the list's address ($bar->from), so the page steps
    through the list as it is filtered. On a phone the table stacks.
    The line that says a filter was set from another page is a part (ListBar::ELSEWHERE), and its link
    that drops the filter redraws it in place with the list's bar and results.
--}}
@php
    use App\Support\Admin\IntegrationWords;

    $items = $deliveries !== null ? $deliveries->items : [];
@endphp
<x-layouts.admin title="Webhook deliveries">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header part="tabHead" title="Webhook deliveries">Every message sent to an outgoing webhook, and whether it arrived.</x-page-header>
    @include('admin.hooks.pages', ['at' => 'deliveries'])

    <x-tab-panel>
        @inject('access', 'App\Services\Admin\CurrentPerson')
        <x-tabs label="Outgoing webhooks" nested :tabs="['admin.webhooks' => 'Webhooks', 'admin.webhookDeliveries' => 'Deliveries']" class="mb-3"
                :disabled="array_map(static fn (string $operation): string => \App\Support\Kit\NoPermission::WORDS, array_filter(['admin.webhooks' => 'listWebhookSubscriptions', 'admin.webhookDeliveries' => 'listWebhookDeliveries'], static fn (string $operation): bool => ! $access->mayCall($operation)))" />

        <div id="{{ \App\Support\Admin\Lists\ListBar::ELSEWHERE }}" data-mh-part>
            @foreach ($bar->setElsewhere as $webhook)
                <p class="mb-3" data-testid="oneSubscription">Showing only the deliveries to <a href="{{ route('admin.webhooks.show', ['webhookSubscriptionId' => $webhook->value]) }}">one outgoing webhook</a>. <a href="{{ $webhook->clear }}" data-mh-target="listElsewhere listBar listResults">Show all deliveries</a>.</p>
            @endforeach
        </div>

        <x-list-bar :bar="$bar" label="Webhook deliveries" class="mb-3" />

        <x-list-bar.results>
            <section class="card" aria-labelledby="deliveriesTitle">
                <div class="card-header"><h2 class="card-title" id="deliveriesTitle">Deliveries</h2></div>
                @if ($listRefusal !== null)
                    <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
                @elseif ($items === [])
                    <div class="card-body">
                        <x-empty testid="noDeliveries">{{ $filtered ? 'No results.' : 'Nothing has been sent yet.' }}</x-empty>
                    </div>
                @else
                    <x-table label="The deliveries" :headings="['What happened', 'Status', 'Attempts', 'Last attempt', 'Last response', 'Next attempt']" data-testid="deliveries">
                        @foreach ($items as $delivery)
                            <tr data-testid="delivery">
                                <td><a href="{{ route('admin.webhookDeliveries.show', ['webhookDeliveryId' => $delivery->id, ...$bar->from]) }}">{{ IntegrationWords::hook($delivery->hookName) }}</a></td>
                                <td><x-status :tone="IntegrationWords::stateTone($delivery->state)">{{ IntegrationWords::deliveryState($delivery->state) }}</x-status></td>
                                <td>{{ $delivery->attempts }}</td>
                                <td><x-moment :at="$delivery->lastAttemptAt" /></td>
                                <td>{{ IntegrationWords::reply($delivery->lastStatus) }}</td>
                                <td><x-moment :at="$delivery->nextAttemptAt" /></td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-admin.pager :list="$deliveries" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.webhookDeliveries', $kept) : null"
                               :previous="$deliveries !== null && $deliveries->previousCursor !== null ? route('admin.webhookDeliveries', [...$kept, 'cursor' => $deliveries->previousCursor]) : null"
                               :next="$deliveries !== null && $deliveries->nextCursor !== null ? route('admin.webhookDeliveries', [...$kept, 'cursor' => $deliveries->nextCursor]) : null" label="Pages of the deliveries" />
            </section>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
