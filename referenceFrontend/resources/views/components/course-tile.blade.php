{{--
    One course as the visitor's Classes page shows it (App\Http\Controllers\Public\Classes\PublicCourseCard),
    in <x-grid>, the whole tile one link (`card->href`). On top its picture at sixteen to nine, cropped by the
    browser, or the kit's plain tile with its icon where it has none; the picture's `alt` is empty, since the
    name says what it is, and `lazy` marks one beyond the first row. Then who can come as small marks, the
    first in the teaching colour for a course for members; its name; the first line of its description, cut
    to two lines by the stylesheet; its next class, "Next:" and the moment (<x-moment>), with the seats as the
    calendar's dot and words where few are left or it is full, or "No dates scheduled · Ask for one"; and the
    price a visitor pays with the member's small under it. A course for members answered short says "For
    members" and "Sign in or join to see dates and prices" in place of those. A course answered whole opens
    its page over the list (data-mh-modal), which redraws `target` when it closes; one for members leads to
    signing in, as a page of its own.

    On a phone the tile is one compact row: the picture small at the left and the words beside it, as the
    calendar's List view draws an event with a picture.
--}}
@use('App\Enums\CalendarTone')
@use('App\Http\Controllers\Public\Classes\PublicCourseCard')
@props(['card', 'target' => null, 'lazy' => false, 'testid' => 'courseTile'])
@php($opens = $card->whole ? ' data-mh-modal'.($target !== null ? ' data-mh-target="'.e($target).'"' : '') : ' data-mh-page')
<a {{ $attributes->class(['mh-course-tile']) }} href="{{ $card->href }}" data-testid="{{ $testid }}"{!! $opens !!}>
    <span class="mh-course-tile__picture">
        @if ($card->picture !== null)
            <img src="{{ $card->picture['path'] }}" width="{{ $card->picture['width'] }}" height="{{ $card->picture['height'] }}" alt=""@if ($lazy) loading="lazy"@endif data-testid="courseTilePicture">
        @else
            <span class="mh-course-tile__placeholder" data-testid="courseTileNoPicture"><x-icon name="calendar-event" /></span>
        @endif
    </span>
    <span class="mh-course-tile__body">
        @if ($card->who !== [])
            <span class="mh-course-tile__marks">
                @foreach ($card->who as $words)
                    <span class="{{ ($words === PublicCourseCard::MEMBERS ? CalendarTone::Teaching : CalendarTone::Plain)->classes() }}">{{ $words }}</span>
                @endforeach
            </span>
        @endif
        <span class="mh-course-tile__name" data-testid="courseTileName">{{ $card->name }}</span>
        @if ($card->line !== null)
            <span class="mh-course-tile__line">{{ $card->line }}</span>
        @endif
        @if (! $card->whole)
            <span class="mh-course-tile__next" data-testid="courseTileNext">{{ PublicCourseCard::FOR_MEMBERS }}</span>
            <span class="mh-course-tile__price mh-price__other">{{ PublicCourseCard::SIGN_IN }}</span>
        @else
            <span class="mh-course-tile__next" data-testid="courseTileNext">
                @if ($card->next !== null)
                    <span>Next: <x-moment :at="$card->next" /></span>
                    @if ($card->seatsWords !== null)
                        <span class="{{ $card->seats->classes() }}">{{ $card->seatsWords }}</span>
                    @endif
                @else
                    <span class="text-secondary">{{ PublicCourseCard::NO_DATES }}</span>
                    <span class="mh-course-tile__ask">{{ PublicCourseCard::ASK }}</span>
                @endif
            </span>
            @if ($card->price !== null || $card->otherPrice !== null)
                <span class="mh-course-tile__price">
                    @if ($card->price !== null)
                        <span class="mh-price">{{ $card->price }}</span>
                    @endif
                    @if ($card->otherPrice !== null)
                        <span class="mh-price__other">{{ $card->otherPrice }}</span>
                    @endif
                </span>
            @endif
        @endif
    </span>
</a>
