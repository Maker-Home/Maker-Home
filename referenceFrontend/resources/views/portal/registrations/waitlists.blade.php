{{--
    The part "Waiting lists" of the person's page of registrations (portal/registrations/index.blade.php,
    App\Http\Controllers\Portal\Registrations\WaitlistsReader), drawn only where they stand on a waiting
    list, or where the server would not list them, in its words: each session, leading to its page, with its
    day, their place in line or the seat offered and until when, and the buttons the session's panel has
    (public/sessions/waitlistButtons.blade.php), "Take the seat" where one is offered, with the ways to pay
    offered for the seat where there is more than one ($row['payChoice']), and "Leave the waiting list". "Take the seat" goes on to the session's page as registering does; "Leave the waiting list" acts
    in place, redrawing this part, always drawn and empty where nothing is listed (WaitlistsReader::PART),
    with its refusal at the top of the part in the server's words and what it did said as a notice.
    $waitlists is the list or the refusal, $waitlistKeys the idempotency key of each row's "Take the seat", by its place's id, so no two rows send one key, $faults what
    the last press left.
--}}
<div id="{{ \App\Http\Controllers\Portal\Registrations\WaitlistsReader::PART }}" data-mh-part>
    @if ($faults->refusalFor(\App\Http\Controllers\Public\Sessions\MemberSide::WAITLIST_FORM) !== null)
        <div class="mb-3" data-testid="waitlistRefused"><x-refusal :refusal="$faults->refusalFor(\App\Http\Controllers\Public\Sessions\MemberSide::WAITLIST_FORM)" /></div>
    @endif
    @if ($waitlists instanceof \App\Support\Api\ShownRefusal || $waitlists !== [])
        <x-card title="Waiting lists" id="waitlistsTitle" testid="waitlists" class="mb-3" flush>
            @if ($waitlists instanceof \App\Support\Api\ShownRefusal)
                <div class="card-body"><x-refusal :refusal="$waitlists" /></div>
            @else
                <ul class="list-group list-group-flush">
                    @foreach ($waitlists as $row)
                        <li class="list-group-item" data-testid="waitlist">
                            <p class="mb-1"><a class="fw-bold" href="{{ $row['href'] }}">{{ $row['title'] }}</a></p>
                            @if ($row['when'] !== '')
                                <p class="mb-2 text-secondary">{{ $row['when'] }}</p>
                            @endif
                            <p class="mb-2" data-testid="waitlistPlace">{{ $row['words'] }}</p>
                            @include('public.sessions.waitlistButtons', ['sessionId' => $row['sessionId'], 'entryId' => $row['entryId'], 'entryTag' => $row['entryTag'], 'offered' => $row['offered'], 'key' => $waitlistKeys[$row['entryId']] ?? '', 'join' => false, 'small' => true, 'registrations' => true, 'payChoice' => $row['payChoice']])
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-card>
    @endif
</div>
