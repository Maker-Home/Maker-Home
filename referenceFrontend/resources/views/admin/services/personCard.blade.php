{{--
    What a person holds, on their page (App\Http\Controllers\Admin\People\ShowPerson, SVC-2, SVC-5, SVC-12):
    $holdings is the first page of listPersonServiceHoldings, a refusal where it was refused, or null where the
    admin may not see holdings, which draws nothing. Each row names the service with a link to the holding, the
    unit, where it stands, its last paid day and what comes next. $mayGive draws Give a service, which opens
    its form in a modal.
--}}
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\ServiceWords')
@use('App\Support\Api\ShownRefusal')
@if ($holdings !== null)
    <section class="card" aria-labelledby="serviceHoldingsTitle" data-testid="serviceHoldings">
        <div class="card-header">
            <h2 class="card-title" id="serviceHoldingsTitle">Services</h2>
            @if ($mayGive)
                <div class="card-actions"><a class="btn btn-outline-primary" href="{{ route('admin.people.services.create', ['personId' => $personId]) }}" data-mh-modal data-testid="giveService">Assign a service</a></div>
            @endif
        </div>
        @if ($holdings instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$holdings" /></div>
        @elseif ($holdings->items === [])
            <x-empty testid="noServiceHoldings">No service, now or before.</x-empty>
        @else
            <x-table label="Services" :headings="['Service', 'Unit', 'Status', 'Paid through', 'Next']">
                @foreach ($holdings->items as $holding)
                    <tr data-testid="personHolding">
                        <td><a href="{{ route('admin.services.holding', ['serviceHoldingId' => $holding->id]) }}">{{ $holding->serviceName }}</a></td>
                        <td>{{ $holding->unit !== null ? ServiceWords::unit($holding->unit) : '—' }}</td>
                        <td><span class="badge {{ ServiceWords::stateBadge($holding->state) }}">{{ ServiceWords::state($holding->state) }}</span></td>
                        <td>{{ MembershipWords::day($holding->paidThrough) }}</td>
                        <td>{{ ServiceWords::next($holding) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    </section>
@endif
