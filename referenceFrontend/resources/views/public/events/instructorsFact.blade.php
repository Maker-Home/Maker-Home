{{--
    The fact of the event's panel that names who teaches it (docs/design.md EVT-11, MEM-13), drawn with the
    classes of <x-facts.fact>: $label, then each of $instructors on a line of its own, in the order answered,
    with the photo they gave beside their name where they gave one (`hasPhoto`), small and round, from its
    own address on the frontend (App\Http\Controllers\Public\Events\ShowInstructorPhoto), loaded only as it
    comes into view. The picture's text is empty, since the name stands beside it. With no photo, the name
    alone. $eventId is the event's.
--}}
<div class="mh-fact">
    <dt class="mh-fact__label">{{ $label }}</dt>
    <dd class="mh-fact__value">
        @foreach ($instructors as $instructor)
            <span class="mh-fact__line mh-instructor" data-testid="eventInstructor">
                @if ($instructor->hasPhoto)
                    <img class="mh-instructor__photo" src="{{ route('events.instructorPhoto', ['eventId' => $eventId, 'personId' => $instructor->id], false) }}" alt="" loading="lazy">
                @endif
                <span>{{ $instructor->name }}</span>
            </span>
        @endforeach
    </dd>
</div>
