{{--
    The card of a membership's free months, on its page (App\Http\Controllers\Admin\Memberships\ShowMembership,
    PAY-73): how many are left as the API works it out ($membership->freeMonthsLeft), then the grants as the
    API lists them, newest first ($grants): how many months each gave and how many of them are used, its
    reason, when it was given and, where the answer names them, who gave it, and when and by whom one was
    taken back. A grant none of whose months is used offers Take back
    (App\Http\Controllers\Admin\Memberships\TakeBackFreeMonths), which carries the grant's version tag and
    acts in place, redrawing this card (ShowMembership::FROM_FREE_MONTHS); its refusal is drawn in its row.
    Take back is drawn disabled, with the kit's sentence, for a person who may not take a grant back. A list the API refused is drawn in the card's place in its words ($grantsRefused).
--}}
@use('App\Http\Controllers\Admin\Memberships\TakeBackFreeMonths')
@use('App\Support\Admin\RecordTags')
<x-card title="Free months" id="freeMonthsTitle" part="membershipFreeMonths" testid="freeMonths" :level="3">
    <p @class(['mb-0' => $grants === null || $grants->items === []]) data-testid="freeMonthsLeft">{{ $membership->freeMonthsLeft === 1 ? '1 free month left' : $membership->freeMonthsLeft.' free months left' }}</p>
    @if ($grantsRefused !== null)
        <x-refusal :refusal="$grantsRefused" />
    @elseif ($grants !== null && $grants->items !== [])
        <x-table label="Free months" :headings="['Months', 'Reason', 'Given', 'Status', '']" actions>
            @foreach ($grants->items as $grant)
                <tr data-testid="freeMonthGrant">
                    <td>{{ $grant->months }}</td>
                    <td data-testid="freeMonthReason">{{ $grant->reason }}</td>
                    <td><x-moment :at="$grant->givenAt" />@if ($grant->givenBy !== null) by <x-person-link :id="$grant->givenBy->id" :name="$grant->givenBy->name" data-testid="freeMonthGivenBy" />@endif</td>
                    <td data-testid="freeMonthStatus">
                        @if ($grant->takenBackAt !== null)
                            Taken back <x-moment :at="$grant->takenBackAt" />@if ($grant->takenBackBy !== null) by <x-person-link :id="$grant->takenBackBy->id" :name="$grant->takenBackBy->name" />@endif
                        @else
                            {{ $grant->monthsUsed }} of {{ $grant->months }} used
                        @endif
                    </td>
                    <td>
                        @include('admin.shared.formRefusal', ['form' => TakeBackFreeMonths::form($grant->id)])
                        @if ($grant->takenBackAt === null && $grant->monthsUsed === 0)
                            <x-permitted-action operation="revokeFreeMonthGrant" label="Take back" testid="takeBackForm" small>
                                <form method="post" action="{{ route('admin.memberships.takeBackFreeMonths', ['membershipId' => $membership->id, 'freeMonthGrantId' => $grant->id, ...$kept]) }}" data-testid="takeBackForm" data-mh-target="{{ \App\Http\Controllers\Admin\Memberships\ShowMembership::FROM_FREE_MONTHS }}">
                                    @csrf
                                    @foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
                                    <x-record-tag :etag="RecordTags::forForm(request(), TakeBackFreeMonths::form($grant->id), $grant->etag)" />
                                    <x-button small>Take back</x-button>
                                </form>
                            </x-permitted-action>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-table>
    @endif
</x-card>
