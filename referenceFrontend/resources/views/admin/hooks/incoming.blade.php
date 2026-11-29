{{--
    The stored incoming webhooks (App\Http\Controllers\Admin\Hooks\ShowIncomingWebhooks, ADM-1): $calls is
    a page of listIncomingWebhooks and $cursor the page's cursor. Over it stands the list's bar
    (<x-list-bar>, $bar), drawn from what the list declares (App\Http\Controllers\Admin\Hooks\IncomingWebhookList):
    Views, with a built-in view for each status; then one form with Status and Plugin, sent by its one
    Apply; then Clear all. Plugin offers the plugins that receive calls where the person may list them, and
    Any alone otherwise. $calls is null where the API refused, with $listRefusal then, shown above the
    calls. How many wait for a sender that could not be asked, and since when, is said above the list.
    $names is each plugin's name by its id, from the same read as the bar's Plugin. $filtered says whether
    a filter is set, and $kept is the address's filters, for the pager. A status is worded by
    App\Support\Admin\IntegrationWords, as the bar's choices are. Each row leads to its page with the list's address ($bar->from), so the page steps
    through the list as it is filtered. On a phone the table stacks.
--}}
@php
    use App\Support\Admin\IntegrationWords;

    $items = $calls !== null ? $calls->items : [];
    $waitingForSender = $calls !== null ? $calls->waitingForSender : 0;
@endphp
<x-layouts.admin title="Incoming webhooks">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header part="tabHead" title="Incoming webhooks">Messages other systems sent here, such as a payment company reporting a payment, and whether each was processed.</x-page-header>
    @include('admin.hooks.pages', ['at' => 'incoming'])

    <x-tab-panel>
        <x-list-bar :bar="$bar" label="Incoming webhooks" class="mb-3" />

        <x-list-bar.results>
            @if ($waitingForSender > 0)
                <x-alert tone="warning" data-testid="waitingForSender">
                    {{ $waitingForSender === 1 ? '1 message is waiting' : $waitingForSender.' messages are waiting' }} since <x-moment :at="$calls->waitingForSenderSince" />, because the system that sent it could not be reached to verify it. This is tried again every hour, until that system answers or an admin gives the message up.
                </x-alert>
            @endif

            <section class="card" aria-labelledby="callsTitle">
                <div class="card-header"><h2 class="card-title" id="callsTitle">Messages</h2></div>
                @if ($listRefusal !== null)
                    <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
                @elseif ($items === [])
                    <div class="card-body">
                        <x-empty testid="noCalls">{{ $filtered ? 'No results.' : 'No messages have arrived yet.' }}</x-empty>
                    </div>
                @else
                    <x-table label="The messages" :headings="['Received', 'Plugin', 'Status', 'Attempts', 'Last error']" data-testid="calls">
                        @foreach ($items as $call)
                            <tr data-testid="call">
                                <td><a href="{{ route('admin.incomingWebhooks.show', ['incomingWebhookId' => $call->id, ...$bar->from]) }}"><x-moment :at="$call->receivedAt" /></a></td>
                                <td><a href="{{ route('admin.plugins.show', ['pluginId' => $call->pluginId]) }}">{{ $names[$call->pluginId] ?? 'A plugin you may not see' }}</a></td>
                                <td><x-status :tone="IntegrationWords::stateTone($call->state)">{{ IntegrationWords::incomingState($call->state) }}</x-status></td>
                                <td>{{ $call->attempts }}</td>
                                <td>{{ $call->lastError ?? 'None' }}</td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-admin.pager :list="$calls" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.incomingWebhooks', $kept) : null"
                               :previous="$calls !== null && $calls->previousCursor !== null ? route('admin.incomingWebhooks', [...$kept, 'cursor' => $calls->previousCursor]) : null"
                               :next="$calls !== null && $calls->nextCursor !== null ? route('admin.incomingWebhooks', [...$kept, 'cursor' => $calls->nextCursor]) : null" label="Pages of the messages" />
            </section>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
