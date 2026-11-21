{{--
    The Upcoming renewals page (App\Http\Controllers\Admin\Money\Billing\ListUpcomingRenewals, PAY-6,
    PAY-33, MIG-27, ADM-1): $renewals the API's list, or null where the API refused, with $refusal then,
    shown above the rows; $from and $until the days it covers. Over it stands the list's bar
    (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\Money\Billing\UpcomingRenewalList): one form with Due, sent by its one
    Apply, then Clear all. Where the address sets no day ($byDefault), a line under the bar says which days
    are shown. Each row is one payer on one day: the day, the payer, leading to their billing page where
    the caller may be given them, each thing that falls due with its type and term, marked "Free month"
    where the server marks a free month as covering it (PAY-73), and the total at list price, which the
    server answers without those. A renewal on hold is not in the list, and the page says where it is found.
--}}
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
<x-layouts.admin title="Upcoming renewals">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Upcoming renewals">
        What falls due for each payer, at list price before any discount or tax, as things stand now.
        <x-slot:actions>
            <a class="btn btn-outline-secondary" href="{{ route('admin.billing.runs') }}" data-testid="toRuns">Billing runs</a>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')

    <x-list-bar :bar="$bar" label="Upcoming renewals" class="mb-3" />
    <x-list-bar.results>
        @if ($byDefault)
            <p class="text-secondary" data-testid="daysShown">Showing what falls due from {{ MembershipWords::day($from) }} to {{ MembershipWords::day($until) }}.</p>
        @endif
        <div class="alert alert-info" role="status" data-testid="heldNote">
            A renewal on hold is not listed here. The billing runs list it as skipped on the day it fell due, with why, and the payer's billing page offers to resume it.
        </div>
        <x-card title="Upcoming renewals" id="renewalsTitle" flush testid="upcomingRenewals">
            @if ($refusal !== null)
                <div class="card-body"><x-refusal :refusal="$refusal" /></div>
            @elseif ($renewals->items === [])
                <x-empty testid="noRenewals">Nothing falls due from {{ MembershipWords::day($from) }} to {{ MembershipWords::day($until) }}.</x-empty>
            @else
                <x-table label="Upcoming renewals" :headings="['Day', 'Payer', 'What falls due', 'Amount']">
                    @foreach ($renewals->items as $renewal)
                        <tr data-testid="renewalRow">
                            <td>{{ MembershipWords::day($renewal->dueOn) }}</td>
                            <td>
                                @if ($renewal->payer !== null)
                                    <a href="{{ route('admin.billing.payer', ['personId' => $renewal->payer->id]) }}" data-testid="renewalPayer">The payer</a>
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
                                            @if ($thing->freeMonth)
                                                <span class="badge bg-info-lt" data-testid="renewalFreeMonth">Free month</span>
                                            @endif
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
    </x-list-bar.results>
</x-layouts.admin>
