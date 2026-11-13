{{--
    The stored incoming webhooks (App\Http\Controllers\Admin\Hooks\ShowIncomingWebhooks), filtered as
    listIncomingWebhooks takes it, a page at a time.
--}}
@php
    use App\ApiClient\IncomingWebhookState;
    use App\Support\Admin\IntegrationWords;
@endphp
<x-layouts.admin title="Incoming webhooks">
    <div class="page-header d-print-none">
        <h1 class="page-title">Incoming webhooks</h1>
        <p class="text-secondary mb-0">Every call a provider's outside system made, and where its processing stands.</p>
    </div>

    <div class="card mb-3">
        <div class="card-body">
            <form method="get" action="{{ route('admin.incomingWebhooks') }}" class="row g-2 align-items-end" data-testid="incomingFilters">
                <div class="col-12 col-md-4">
                    <label class="form-label" for="filterProvider">Provider id</label>
                    <input type="text" class="form-control" id="filterProvider" name="providerId" value="{{ $providerId ?? '' }}" autocomplete="off">
                </div>
                <div class="col-12 col-md-4">
                    <label class="form-label" for="filterState">State</label>
                    <select class="form-select" id="filterState" name="state">
                        <option value="">Every state</option>
                        @foreach (IncomingWebhookState::cases() as $case)
                            <option value="{{ $case->value }}" @selected($state === $case)>{{ IntegrationWords::incomingState($case) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-md-auto">
                    <button type="submit" class="btn btn-primary w-100">Show</button>
                </div>
            </form>
        </div>
    </div>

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
                            <th scope="col">Provider</th>
                            <th scope="col">State</th>
                            <th scope="col">Tries</th>
                            <th scope="col">Last error</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($calls as $call)
                            <tr data-testid="call">
                                <td><a href="{{ route('admin.incomingWebhooks.show', ['incomingWebhookId' => $call->id]) }}"><x-admin.moment :at="$call->receivedAt" /></a></td>
                                <td><a href="{{ route('admin.providers.show', ['providerId' => $call->providerId]) }}"><code>{{ $call->providerId }}</code></a></td>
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
