{{--
    One program as the visitor's Classes page shows it (App\Http\Controllers\Public\Classes\PublicProgramCard),
    in <x-grid>, the whole tile one link (`card->href`). On top its picture at sixteen to nine, cropped by the
    browser, or the kit's plain tile with its icon where it has none; the picture's `alt` is empty, since the
    name says what it is, and `lazy` marks one beyond the first row. Then who can come as small marks, the
    first in the teaching colour for a program for members; its name; the first line of its description, cut
    to two lines by the stylesheet; its next class, "Next:" and the moment (<x-moment>), with the seats as the
    calendar's dot and words where few are left or it is full, or "No dates scheduled · Request one"; and the
    price a visitor pays with the member's small under it, or for a program for members the member's price
    with "For members" under it. The tile is a plain link (data-mh-page) to the program's own page.

    On a phone the tile is one compact row: the picture small at the left and the words beside it, as the
    calendar's List view draws a session with a picture.
--}}
@use('App\Enums\CalendarTone')
@use('App\Http\Controllers\Public\Classes\PublicProgramCard')
@props(['card', 'lazy' => false, 'testid' => 'programTile'])
<a {{ $attributes->class(['mh-program-tile']) }} href="{{ $card->href }}" data-testid="{{ $testid }}" data-mh-page>
    <span class="mh-program-tile__picture">
        <x-picture :picture="$card->picture" public :lazy="$lazy" testid="programTilePicture" icon="calendar-event" tile-class="mh-program-tile__placeholder" tile-testid="programTileNoPicture" />
    </span>
    <span class="mh-program-tile__body">
        @if ($card->who !== [])
            <span class="mh-program-tile__marks">
                @foreach ($card->who as $words)
                    <span class="{{ ($words === PublicProgramCard::MEMBERS ? CalendarTone::Teaching : CalendarTone::Plain)->classes() }}">{{ $words }}</span>
                @endforeach
            </span>
        @endif
        <span class="mh-program-tile__name" data-testid="programTileName">{{ $card->name }}</span>
        @if ($card->line !== null)
            <span class="mh-program-tile__line">{{ $card->line }}</span>
        @endif
        <span class="mh-program-tile__next" data-testid="programTileNext">
            @if ($card->next !== null)
                <span>Next: <x-moment :at="$card->next" /></span>
                @if ($card->seatsWords !== null)
                    <span class="{{ $card->seats->classes() }}">{{ $card->seatsWords }}</span>
                @endif
            @else
                <span class="text-secondary">{{ PublicProgramCard::NO_DATES }}</span>
                <span class="mh-program-tile__ask">{{ PublicProgramCard::ASK }}</span>
            @endif
        </span>
        @if ($card->price !== null || $card->otherPrice !== null)
            <span class="mh-program-tile__price">
                @if ($card->price !== null)
                    <span class="mh-price">{{ $card->price }}</span>
                @endif
                @if ($card->otherPrice !== null)
                    <span class="mh-price__other">{{ $card->otherPrice }}</span>
                @endif
            </span>
        @endif
    </span>
</a>
