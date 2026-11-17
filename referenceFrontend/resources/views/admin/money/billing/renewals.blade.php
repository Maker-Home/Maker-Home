{{--
    The Upcoming renewals page (App\Http\Controllers\Admin\Money\Billing\ListUpcomingRenewals, PAY-6,
    PAY-33, MIG-27): $renewals the API's list, or its refusal, drawn in place of the list; $from and $to the
    days it covers, which the filters change. Each row is one payer on one day: the day, the payer, leading
    to their billing page where the caller may be given them, each thing that falls due with its type and
    term, and the total at list price. A renewal on hold is not in the list, and the page says where it is
    found.
--}}
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@use('App\Support\Api\ShownRefusal')
<x-layouts.admin title="Upcoming renewals">
    <x-page-header title="Upcoming renewals">
        What falls due for each payer, at list price before any discount or tax, as things stand now.
        <x-slot:actions>
            <a class="btn btn-outline-secondary" href="{{ route('admin.billing.runs') }}" data-testid="toRuns">Billing runs</a>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    <x-filters :action="route('admin.billing.renewals')" id="renewalFilters" :active="0" label="Filter the renewals" data-testid="renewalFilters">
        <div>
            <label class="form-label" for="from">From</label>
            <input type="date" class="form-control" id="from" name="from" value="{{ $from }}">
        </div>
        <div>
            <label class="form-label" for="to">To</label>
            <input type="date" class="form-control" id="to" name="to" value="{{ $to }}">
        </div>
    </x-filters>
    <div class="alert alert-info" role="status" data-testid="heldNote">
        A renewal on hold is not listed here. The billing runs list it as skipped on the day it fell due, with why, and the payer's billing page offers to resume it.
    </div>
    <x-card title="Upcoming renewals" id="renewalsTitle" flush testid="upcomingRenewals">
        @if ($renewals instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$renewals" /></div>
        @elseif ($renewals->items === [])
            <x-empty testid="noRenewals">Nothing falls due from {{ MembershipWords::day($from) }} to {{ MembershipWords::day($to) }}.</x-empty>
        @else
            <x-table label="Upcoming renewals" :headings="['Day', 'Payer', 'What falls due', 'Amount']">
                @foreach ($renewals->items as $renewal)
                    <tr data-testid="renewalRow">
                        <td>{{ MembershipWords::day($renewal->dueOn) }}</td>
                        <td>
                            @if ($renewal->payerPersonId !== null)
                                <a href="{{ route('admin.billing.payer', ['personId' => $renewal->payerPersonId]) }}" data-testid="renewalPayer">The payer</a>
                            @else
                                <span class="text-secondary">Not shown to you</span>
                            @endif
                        </td>
                        <td>
                            <ul class="list-unstyled mb-0">
                                @foreach ($renewal->things as $thing)
                                    <li data-testid="renewalThing">
                                        {{ $thing->words }}
                                        <span class="text-secondary small">{{ MoneyWords::lineType($thing->type) }}@if ($thing->termStartsOn !== null), {{ MembershipWords::day($thing->termStartsOn) }} to {{ MembershipWords::day($thing->termEndsOn) }}@endif, {{ MoneyWords::money($thing->listPrice) }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        </td>
                        <td data-testid="renewalTotal">{{ MoneyWords::money($renewal->listTotal) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    </x-card>
</x-layouts.admin>
