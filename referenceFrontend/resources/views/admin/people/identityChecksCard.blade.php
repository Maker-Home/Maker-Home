{{--
    The ID check card of a person's page (App\Http\Controllers\Admin\People\ShowPerson, MEM-13, MEM-18), in
    its side column: $checks is the include `identityChecks` of the person's read, newest first; null where
    the caller may not be given it, which draws no card; an IncludeStatus where it waits or could not be
    read. With no check on record it says "Not checked."; with one, the newest check's document type, its
    day and who checked where the answer names them, and each earlier check on a line of its own under it.
    Where the legal name is locked, it says so. Check ID opens its form in a modal, drawn disabled without
    recordIdentityCheck, and on the caller's own record ($own) with the words that nobody checks their own ID. $zone
    is the organization's time zone, which the days are in. The card is the part identityChecks, drawn
    empty and hidden where there is no card, and a save of Check ID redraws it with the head
    (ShowPerson::IDENTITY).
--}}
@use('App\Support\Admin\IncludeStatus')
@use('App\Support\IdentityDocuments')
@php
    $day = static fn (\DateTimeImmutable $at): string => $at->setTimezone($zone)->format('j M Y');
    $ownWords = "You can't check your own ID. Another person checks it.";
@endphp
@if ($checks !== null)
    <section class="card" aria-labelledby="identityChecksTitle" data-testid="identityChecks" id="identityChecks" data-mh-part>
        <div class="card-header">
            <h2 class="card-title" id="identityChecksTitle">ID check</h2>
            <div class="card-actions">
                @if ($own)
                    <button type="button" class="btn btn-outline-secondary" disabled title="{{ $ownWords }}" data-testid="checkIdentity">Check ID<span class="visually-hidden">, {{ $ownWords }}</span></button>
                @else
                    <x-permitted-action operation="recordIdentityCheck" label="Check ID" testid="checkIdentity"><a class="btn btn-outline-primary" href="{{ route('admin.people.identityChecks.create', ['personId' => $person->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\People\ShowPerson::IDENTITY }}" data-testid="checkIdentity" id="checkIdentityOpen">Check ID</a></x-permitted-action>
                @endif
            </div>
        </div>
        <div class="card-body">
            @if ($checks instanceof IncludeStatus)
                <p class="mb-0" data-testid="identityChecksNotShown">{{ $checks->sentence() }}</p>
            @elseif ($checks->items === [])
                <p class="mb-0" data-testid="notChecked">Not checked.</p>
            @else
                @php
                    $newest = $checks->items[0];
                @endphp
                <p class="mb-0" data-testid="newestCheck">{{ IdentityDocuments::words($newest->documentType) }} · {{ $day($newest->checkedAt) }}</p>
                @if ($newest->checkedBy !== null)
                    <p class="mb-0 text-secondary" data-testid="checkedBy">Checked by {{ $newest->checkedBy->name }}</p>
                @endif
                @if ($person->legalNameLocked === true)
                    <p class="mt-2 mb-0" data-testid="legalNameLocked">The legal name was accepted by this check. Only an admin who may correct names changes it.</p>
                @endif
                @if (count($checks->items) > 1)
                    <ul class="list-unstyled mt-2 mb-0 text-secondary" data-testid="earlierChecks">
                        @foreach (array_slice($checks->items, 1) as $earlier)
                            <li data-testid="earlierCheck">{{ IdentityDocuments::words($earlier->documentType) }} · {{ $day($earlier->checkedAt) }}@if ($earlier->checkedBy !== null) · {{ $earlier->checkedBy->name }}@endif</li>
                        @endforeach
                    </ul>
                @endif
            @endif
        </div>
    </section>
@else
    <div id="identityChecks" data-mh-part hidden></div>
@endif
