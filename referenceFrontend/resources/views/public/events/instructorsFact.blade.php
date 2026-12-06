{{--
    The fact of the event's panel that names who teaches it (docs/design.md EVT-11, MEM-13), drawn with the
    classes of <x-facts.fact>: $label, then each of $instructors on a line of its own, in the order answered,
    with the photo they gave beside their name where they gave one (`photoUrl`), small and round, from the
    frontend's address for pictures (App\Support\Kit\PictureAddress), loaded only as it comes into view. The
    picture's text is empty, since the name stands beside it. With no photo, the name alone.
--}}
<div class="mh-fact">
    <dt class="mh-fact__label">{{ $label }}</dt>
    <dd class="mh-fact__value">
        @foreach ($instructors as $instructor)
            <span class="mh-fact__line mh-instructor" data-testid="eventInstructor">
                @php($instructorPhoto = \App\Support\Kit\PictureAddress::of($instructor->photoUrl))
                @if ($instructorPhoto !== null)
                    <img class="mh-instructor__photo" src="{{ $instructorPhoto }}" alt="" loading="lazy">
                @endif
                <span>{{ $instructor->name }}</span>
            </span>
        @endforeach
    </dd>
</div>
