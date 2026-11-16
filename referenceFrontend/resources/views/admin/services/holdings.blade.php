{{--
    Who holds what (App\Http\Controllers\Admin\Services\ListHoldings, SVC-4, SVC-7, SVC-12): $holdings is a page
    of the API's list, or null where it refused, with $refused its refusal; $services are the services the
    filter offers, $filters the service and the state chosen, and $cursor the page's cursor. Each row names the
    holder, the service with a link to the holding, the unit, where the holding stands, its last paid day and
    what comes next (ServiceWords). On a phone the filters fold under one link and the table is a stack of blocks.
--}}
@use('App\ApiClient\ServiceHoldingState')
@use('App\Http\Controllers\Admin\Services\ListHoldings')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\ServiceWords')
@php
    $active = ($filters['serviceId'] !== '' ? 1 : 0) + ($filters['state'] !== '' ? 1 : 0);
@endphp
<x-layouts.admin :title="ListHoldings::TITLE">
    <x-page-header :title="ListHoldings::TITLE" :back="route('admin.services.index')" back-label="Services">
        Each service a person holds, where it stands today and what it is charged next.
    </x-page-header>
    @include('admin.shared.done')
    <x-filters :action="route('admin.services.holdings')" id="holdingFilters" :active="$active" label="Find holdings">
        <div>
            <label class="form-label" for="filterService">Service</label>
            <select class="form-select" id="filterService" name="serviceId">
                <option value="">Every service</option>
                @foreach ($services as $service)
                    <option value="{{ $service->id }}" @selected($filters['serviceId'] === $service->id)>{{ $service->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="form-label" for="filterState">Status</label>
            <select class="form-select" id="filterState" name="state">
                <option value="">Any status</option>
                @foreach (ServiceHoldingState::cases() as $state)
                    <option value="{{ $state->value }}" @selected($filters['state'] === $state->value)>{{ ServiceWords::state($state) }}</option>
                @endforeach
            </select>
        </div>
    </x-filters>
    <x-card title="Holdings" id="holdingsTitle" flush testid="holdings">
        @if ($refused !== null)
            <div class="card-body"><x-refusal :refusal="$refused" /></div>
        @elseif ($holdings->items === [])
            <x-empty testid="noHoldings">{{ $active > 0 ? 'Nobody holds a service that fits.' : 'Nobody holds a service yet.' }}</x-empty>
        @else
            <x-table label="Holdings" :headings="['Held by', 'Service', 'Unit', 'Status', 'Paid through', 'Next']">
                @foreach ($holdings->items as $holding)
                    <tr data-testid="holdingRow">
                        <td><a href="{{ route('admin.people.show', ['personId' => $holding->holder->id]) }}">{{ $holding->holder->name }}</a></td>
                        <td><a href="{{ route('admin.services.holding', ['serviceHoldingId' => $holding->id]) }}" data-testid="readHolding">{{ $holding->serviceName }}</a></td>
                        <td>{{ $holding->unit !== null ? ServiceWords::unit($holding->unit) : '—' }}</td>
                        <td><span class="badge {{ ServiceWords::stateBadge($holding->state) }}">{{ ServiceWords::state($holding->state) }}</span></td>
                        <td>{{ MembershipWords::day($holding->paidThrough) }}</td>
                        <td>{{ ServiceWords::next($holding) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        @if ($holdings !== null)
            <x-admin.pager footer :cursor="$holdings->nextCursor" label="Pages of the holdings" :filters="['serviceId', 'state']" />
        @endif
    </x-card>
</x-layouts.admin>
