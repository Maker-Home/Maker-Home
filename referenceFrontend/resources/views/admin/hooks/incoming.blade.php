{{--
    The stored incoming webhooks (App\Http\Controllers\Admin\Hooks\ShowIncomingWebhooks), filtered as
    listIncomingWebhooks takes it, a page at a time, the plugins named where the person may list them.
    A filter the API refuses is marked on the form, which stays. How many calls wait for a sender that
    could not be asked, and since when, is said above the calls.
--}}
@php
    use App\ApiClient\IncomingWebhookState;
    use App\Support\Admin\IntegrationWords;
    $pluginAtFault = $filterRefusal !== null && $filterRefusal->concerns('pluginId');
    $stateAtFault = $filterRefusal !== null && $filterRefusal->concerns('state');
@endphp
<x-layouts.admin title="Incoming webhooks">
    <div class="page-header d-print-none">
        <h1 class="page-title">Incoming webhooks</h1>
        <p class="text-secondary mb-0">Every call a plugin's outside system made, and where its processing stands.</p>
    </div>

    <div class="card mb-3">
        <div class="card-body">
            @if ($filterRefusal !== null)
                <x-refusal :refusal="$filterRefusal" />
            @endif
            <form method="get" action="{{ route('admin.incomingWebhooks') }}" class="row g-2 align-items-end" data-testid="incomingFilters">
                <div class="col-12 col-md-4">
                    @if ($plugins !== null)
                        <label class="form-label" for="filterPlugin">Plugin</label>
                        <select @class(['form-select', 'is-invalid' => $pluginAtFault]) id="filterPlugin" name="pluginId" @if ($pluginAtFault) aria-invalid="true" aria-describedby="filterPluginError" @endif>
                            <option value="">Every plugin</option>
                            @foreach ($plugins as $plugin)
                                <option value="{{ $plugin->id }}" @selected($pluginId === $plugin->id)>{{ $plugin->name }}</option>
                            @endforeach
                        </select>
                    @else
                        <label class="form-label" for="filterPlugin">Plugin id</label>
                        <input type="text" @class(['form-control', 'is-invalid' => $pluginAtFault]) id="filterPlugin" name="pluginId" value="{{ $pluginId ?? '' }}" autocomplete="off" aria-describedby="filterPluginHint{{ $pluginAtFault ? ' filterPluginError' : '' }}" @if ($pluginAtFault) aria-invalid="true" @endif>
                        <div class="form-hint" id="filterPluginHint">The id its plugin's page shows.</div>
                    @endif
                    @if ($pluginAtFault)
                        <div class="invalid-feedback" id="filterPluginError">{{ $filterRefusal->fields['pluginId'] }}</div>
                    @endif
                </div>
                <div class="col-12 col-md-4">
                    <label class="form-label" for="filterState">State</label>
                    <select @class(['form-select', 'is-invalid' => $stateAtFault]) id="filterState" name="state" @if ($stateAtFault) aria-invalid="true" aria-describedby="filterStateError" @endif>
                        <option value="">Every state</option>
                        @foreach (IncomingWebhookState::cases() as $case)
                            <option value="{{ $case->value }}" @selected($state === $case)>{{ IntegrationWords::incomingState($case) }}</option>
                        @endforeach
                    </select>
                    @if ($stateAtFault)
                        <div class="invalid-feedback" id="filterStateError">{{ $filterRefusal->fields['state'] }}</div>
                    @endif
                </div>
                <div class="col-12 col-md-auto">
                    <button type="submit" class="btn btn-primary w-100">Show</button>
                </div>
            </form>
        </div>
    </div>

    @if ($waitingForSender > 0)
        <div class="alert alert-warning" role="status" data-testid="waitingForSender">
            {{ $waitingForSender === 1 ? '1 call waits' : $waitingForSender.' calls wait' }} for a sender that could not be asked, since <x-moment :at="$waitingForSenderSince" />. Each is asked again every hour until its sender answers, or until it is given up.
        </div>
    @endif

    <section class="card" aria-labelledby="callsTitle">
        <div class="card-header"><h2 class="card-title" id="callsTitle">Calls</h2></div>
        @if ($calls === [])
            <div class="card-body"><p class="mb-0" data-testid="noCalls">No call fits.</p></div>
        @else
            <div class="table-responsive" tabindex="0" role="region" aria-label="The calls, which scroll sideways on a narrow screen">
                <table class="table card-table table-vcenter" data-testid="calls">
                    <thead>
                        <tr>
                            <th scope="col">Received</th>
                            <th scope="col">Plugin</th>
                            <th scope="col">State</th>
                            <th scope="col">Tries</th>
                            <th scope="col">Last error</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($calls as $call)
                            <tr data-testid="call">
                                <td><a href="{{ route('admin.incomingWebhooks.show', ['incomingWebhookId' => $call->id]) }}"><x-moment :at="$call->receivedAt" /></a></td>
                                <td><a href="{{ route('admin.plugins.show', ['pluginId' => $call->pluginId]) }}">@if (isset($names[$call->pluginId])){{ $names[$call->pluginId] }}@else<code>{{ $call->pluginId }}</code>@endif</a></td>
                                <td><span class="badge {{ IntegrationWords::stateBadge($call->state) }}">{{ IntegrationWords::incomingState($call->state) }}</span></td>
                                <td>{{ $call->attempts }}</td>
                                <td>{{ $call->lastError ?? 'None' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <div class="card-footer">
            <x-admin.pager :first="$firstPage" :next="$nextPage" label="Pages of the calls" />
        </div>
    </section>
</x-layouts.admin>
