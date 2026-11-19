{{--
    The Memberships card of a person's page (ADM-2): the memberships not ended, which the person's record
    carries ($person->memberships, null where the caller may not see them, which draws no card), or, where
    $allMemberships, every membership ever held ($memberships, read from listPersonMemberships a page at a
    time by $cursors['memberships'], a ShownRefusal where it was refused). Each row is the plan, linked to
    the membership, its standing and its days; under a plan another person pays, who pays it. Assign
    membership opens the assigned membership's form in a modal, drawn disabled for a caller who may not
    assign one ($mayAssignMembership). The foot shows the ended ones, drawn disabled for a caller who may
    not list a person's memberships ($mayViewMemberships), or pages through them, each redrawing the
    card in place with the page's other paged parts, as its pager does. The card is the part
    membershipsList, drawn empty and hidden where there is no card. Assign membership leads to the
    membership it makes, so its modal is a page's.
--}}
@use('App\Http\Controllers\Admin\People\ShowPerson')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Api\ShownRefusal')
@php
    $pageQuery = static fn (?string $cursor): array => array_filter([
        'personId' => $person->id,
        ...ShowPerson::ALL_MEMBERSHIPS,
        ShowPerson::CURSORS['memberships'] => $cursor,
    ], static fn (?string $value): bool => $value !== null);
    $rows = $allMemberships
        ? ($memberships !== null && ! $memberships instanceof ShownRefusal ? $memberships->items : [])
        : ($person->memberships ?? []);
@endphp
@if ($allMemberships ? $memberships !== null : $person->memberships !== null)
    <section id="membershipsList" data-mh-part class="card" aria-labelledby="membershipsTitle" data-testid="memberships">
        <div class="card-header">
            <h2 class="card-title" id="membershipsTitle">Memberships</h2>
            <div class="card-actions"><x-permitted-action :when="$mayAssignMembership" label="Assign membership" testid="assignMembership"><a class="btn btn-outline-primary" href="{{ route('admin.people.memberships.create', ['personId' => $person->id]) }}" data-mh-modal data-mh-page data-testid="assignMembership">Assign membership</a></x-permitted-action></div>
        </div>
        @if ($memberships instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$memberships" /></div>
        @elseif ($rows === [])
            <x-empty testid="noMemberships">{{ $allMemberships ? 'No membership.' : 'No current membership.' }}</x-empty>
        @else
            <x-table label="Memberships" :headings="['Plan', 'Standing', 'Started', 'Paid through', 'Ends']">
                @foreach ($rows as $membership)
                    <tr>
                        <td>
                            <a href="{{ route('admin.memberships.show', ['membershipId' => $membership->id]) }}">{{ $membership->plan->name }}</a>
                            @if ($membership->householdId !== null && $membership->person->id !== $person->id)
                                <span class="d-block text-secondary small" data-testid="paidBy">Paid by {{ $membership->person->name }}</span>
                            @endif
                        </td>
                        <td>@include('admin.people.standing', ['standing' => $membership->standing])</td>
                        <td>{{ MembershipWords::day($membership->startedOn) }}</td>
                        <td>{{ MembershipWords::day($membership->paidThrough) }}</td>
                        <td>{{ MembershipWords::day($membership->endsOn) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        @if ($allMemberships && $memberships !== null && ! $memberships instanceof ShownRefusal)
            <x-admin.pager :target="$pagedParts ?? 'membershipsList'" footer :first="$cursors['memberships'] !== null ? route('admin.people.show', $pageQuery(null)) : null" :next="$memberships->nextCursor !== null ? route('admin.people.show', $pageQuery($memberships->nextCursor)) : null" label="Pages of the memberships" />
        @elseif (! $allMemberships)
            <div class="card-footer"><x-permitted-action :when="$mayViewMemberships" label="Show ended memberships" testid="endedMemberships" small><a href="{{ route('admin.people.show', ['personId' => $person->id, ...ShowPerson::ALL_MEMBERSHIPS]) }}" data-mh-target="{{ $pagedParts ?? 'membershipsList' }}" data-testid="endedMemberships">Show ended memberships</a></x-permitted-action></div>
        @endif
    </section>
@else
    <div id="membershipsList" data-mh-part hidden></div>
@endif
