{{--
    The delivery log of the outgoing webhooks, a page of deliveries under the list's bar, each a row that leads
    to its page (ADM-1). $deliveries is a page of the API's list, or null where the API refused, with
    $listRefusal then; $cursor the page's cursor; $bar the list's bar, whose address each row carries, so the
    page steps through the list as it is filtered; $filtered whether a filter of the bar is set; $kept the
    address's filters, for the pager. The outgoing webhook a webhook's page sets has no pill: a line, a part of
    its own, says the list shows its deliveries alone, with Show all deliveries, which drops that filter alone
    and redraws the line, the bar and the results in place. A status and what happened are worded as the bar's
    choices are, and on a phone the table stacks.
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
                <x-pager :list="$deliveries" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.webhookDeliveries', $kept) : null"
                               :previous="$deliveries !== null && $deliveries->previousCursor !== null ? route('admin.webhookDeliveries', [...$kept, 'cursor' => $deliveries->previousCursor]) : null"
                               :next="$deliveries !== null && $deliveries->nextCursor !== null ? route('admin.webhookDeliveries', [...$kept, 'cursor' => $deliveries->nextCursor]) : null" label="Pages of the deliveries" />
            </section>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
