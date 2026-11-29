{{--
    The outgoing webhook subscriptions (App\Http\Controllers\Admin\Hooks\ShowWebhookSubscriptions), a
    page at a time, with Add a webhook in the page's header, which opens its form in a modal and is drawn
    disabled, with the kit's sentence, for a person who may not add one. Each address leads to the
    subscription's page with the list's address ($from), so the page steps through the list. On a phone the
    table stacks.
--}}
<x-notices.from every-refusal />
<x-layouts.admin title="Outgoing webhooks">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header part="tabHead" title="Outgoing webhooks">URLs of other systems that are sent a message when something happens here.
        <x-slot:actions>
            <x-button variant="primary" :href="route('admin.webhooks.new')" modal data-mh-page testid="newSubscription" operation="addWebhookSubscription">Add a webhook</x-button>
        </x-slot:actions>
    </x-page-header>
    @include('admin.hooks.pages', ['at' => 'outgoing'])

    <x-tab-panel>
        @inject('access', 'App\Services\Admin\CurrentPerson')
        <x-tabs label="Outgoing webhooks" nested :tabs="['admin.webhooks' => 'Webhooks', 'admin.webhookDeliveries' => 'Deliveries']" class="mb-3"
                :disabled="array_map(static fn (string $operation): string => \App\Support\Kit\NoPermission::WORDS, array_filter(['admin.webhooks' => 'listWebhookSubscriptions', 'admin.webhookDeliveries' => 'listWebhookDeliveries'], static fn (string $operation): bool => ! $access->mayCall($operation)))" />


        <section id="subscriptionsList" data-mh-part class="card" aria-labelledby="subscriptionsTitle">
            <div class="card-header"><h2 class="card-title" id="subscriptionsTitle">Webhooks</h2></div>
            @if ($subscriptions === [])
                <div class="card-body"><x-empty testid="noSubscriptions">No outgoing webhooks yet.</x-empty></div>
            @else
                <x-table label="The outgoing webhooks" :headings="['URL', 'Told about', 'Personal data', 'Last delivered']" data-testid="subscriptions">
                    @foreach ($subscriptions as $subscription)
                        <tr data-testid="subscription">
                            <td class="text-break"><a href="{{ route('admin.webhooks.show', ['webhookSubscriptionId' => $subscription->id, ...$from]) }}">{{ $subscription->address }}</a></td>
                            <td>{{ \App\Support\Admin\IntegrationWords::hookSummary($subscription->hooks) }}</td>
                            <td>
                                @if ($subscription->carriesPersonalData)
                                    <x-status tone="warning">Includes personal data</x-status>
                                @else
                                    No: record ids and field names only
                                @endif
                            </td>
                            <td><x-moment :at="$subscription->lastDeliveredAt" /></td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager :list="$listPage" target="subscriptionsList" :first="$firstPage" :previous="$previousPage" :next="$nextPage" label="Pages of the outgoing webhooks" footer />
        </section>
    </x-tab-panel>
</x-layouts.admin>
