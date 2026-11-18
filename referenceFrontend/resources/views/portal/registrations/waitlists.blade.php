{{--
    The part "Waiting lists" of the person's page of registrations (portal/registrations/index.blade.php,
    App\Http\Controllers\Portal\Registrations\WaitlistsReader), drawn only where they stand on a waiting
    list, or where the server would not list them, in its words: each event, leading to its page, with its
    day, their place in line or the seat offered and until when, and the buttons the event's panel has
    (public/events/waitlistButtons.blade.php), "Take the seat" where one is offered and "Leave the waiting
    list", each coming back to the event's page. $waitlists is the list or the refusal, $waitlistKey the
    idempotency key of "Take the seat".
--}}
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
                        @include('public.events.waitlistButtons', ['eventId' => $row['eventId'], 'entryId' => $row['entryId'], 'offered' => $row['offered'], 'key' => $waitlistKey, 'join' => false, 'small' => true])
                    </li>
                @endforeach
            </ul>
        @endif
    </x-card>
@endif
