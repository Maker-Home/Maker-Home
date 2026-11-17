{{--
    The stored incoming webhooks (App\Http\Controllers\Admin\Hooks\ShowIncomingWebhooks), filtered as
    listIncomingWebhooks takes it: by where each stands, with plain choices that are links, and by plugin,
    named where the person may list the plugins; a page at a time. A filter the API refuses is marked on
    the form, which stays. How many wait for a sender that could not be asked, and since when, is said
    above the list. On a phone the table stacks.
--}}
@php
    use App\ApiClient\IncomingWebhookState;
    use App\Support\Admin\IntegrationWords;
    $pluginAtFault = $filterRefusal !== null && $filterRefusal->concerns('pluginId');
    $stateAtFault = $filterRefusal !== null && $filterRefusal->concerns('state');
    $kept = array_filter(['pluginId' => $pluginId]);
    $chips = [['label' => 'All', 'href' => route('admin.incomingWebhooks', $kept), 'current' => $state === null]];
    foreach (IncomingWebhookState::cases() as $case) {
        $chips[] = ['label' => IntegrationWords::incomingState($case), 'href' => route('admin.incomingWebhooks', [...$kept, 'state' => $case->value]), 'current' => $state === $case];
    }
    $filtered = $pluginId !== null || $state !== null;
@endphp
<x-layouts.admin title="Incoming webhooks">
    <x-page-header title="Incoming webhooks">Messages other systems sent here, such as a payment company reporting a payment, and whether each was processed.</x-page-header>
    @include('admin.hooks.pages', ['at' => 'incoming'])

    @if ($filterRefusal !== null)
        <x-refusal :refusal="$filterRefusal" />
        @if ($stateAtFault)
            <p class="text-danger" id="filterStateError">{{ $filterRefusal->fields['state'] }}</p>
        @endif
    @endif

    <x-chips label="Show messages by status" :chips="$chips" class="mb-2" />
    @if ($plugins !== null)
        <x-filters :action="route('admin.incomingWebhooks')" id="incomingFilters" :active="$pluginId !== null ? 1 : 0" label="Filter the messages by plugin" class="mb-3" data-testid="incomingFilters">
            @if ($state !== null)
                <input type="hidden" name="state" value="{{ $state->value }}">
            @endif
            <div>
                <label class="form-label" for="filterPlugin">Plugin</label>
                <select @class(['form-select', 'is-invalid' => $pluginAtFault]) id="filterPlugin" name="pluginId" @if ($pluginAtFault) aria-invalid="true" aria-describedby="filterPluginError" @endif>
                    <option value="">All plugins</option>
                    @foreach ($plugins as $plugin)
                        <option value="{{ $plugin->id }}" @selected($pluginId === $plugin->id)>{{ $plugin->name }}</option>
                    @endforeach
                </select>
                @if ($pluginAtFault)
                    <div class="invalid-feedback" id="filterPluginError">{{ $filterRefusal->fields['pluginId'] }}</div>
                @endif
            </div>
        </x-filters>
    @endif

    @if ($waitingForSender > 0)
        <div class="alert alert-warning" role="status" data-testid="waitingForSender">
            {{ $waitingForSender === 1 ? '1 message is waiting' : $waitingForSender.' messages are waiting' }} since <x-moment :at="$waitingForSenderSince" />, because the system that sent it could not be reached to verify it. This is tried again every hour, until that system answers or an admin gives the message up.
        </div>
    @endif

    <section class="card" aria-labelledby="callsTitle">
        <div class="card-header"><h2 class="card-title" id="callsTitle">Messages</h2></div>
        @if ($calls === [])
            <div class="card-body">
                <x-empty testid="noCalls">
                    {{ $filtered ? 'No results.' : 'No messages have arrived yet.' }}
                    @if ($filtered)
                        <x-slot:action><a class="btn btn-outline-secondary" href="{{ route('admin.incomingWebhooks') }}">Show all</a></x-slot:action>
                    @endif
                </x-empty>
            </div>
        @else
            <x-table label="The messages" :headings="['Received', 'Plugin', 'Status', 'Attempts', 'Last error']" data-testid="calls">
                @foreach ($calls as $call)
                    <tr data-testid="call">
                        <td><a href="{{ route('admin.incomingWebhooks.show', ['incomingWebhookId' => $call->id]) }}"><x-moment :at="$call->receivedAt" /></a></td>
                        <td><a href="{{ route('admin.plugins.show', ['pluginId' => $call->pluginId]) }}">{{ $names[$call->pluginId] ?? 'A plugin you may not see' }}</a></td>
                        <td><span class="badge {{ IntegrationWords::stateBadge($call->state) }}">{{ IntegrationWords::incomingState($call->state) }}</span></td>
                        <td>{{ $call->attempts }}</td>
                        <td>{{ $call->lastError ?? 'None' }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager :first="$firstPage" :next="$nextPage" label="Pages of the messages" footer />
    </section>
</x-layouts.admin>
