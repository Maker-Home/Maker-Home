{{--
    The visitor's Classes page (App\Http\Controllers\Public\Classes\ShowClasses), in the public layout, with
    a sign-in that comes back to the person's own Classes page. A card for each course with a class coming
    ($cards, App\Http\Controllers\Public\Classes\PublicCourseCard), the course of the soonest class first,
    in columns that stack on a phone (<x-grid>). On each: its first category as the calendar's mark, its
    name, who can come as the calendar's small plain marks, the price a visitor pays with the member's small
    under it, and each coming class as its day, with its seats and their dot where the calendar's line
    says them. Each day is one link to the class's own page, opened over this one as a line of the calendar
    is, which redraws the cards when it closes. With none, "No classes to show"; where the classes cannot be
    read ($unavailable), that they cannot be shown now, with the server's words where it gave some. Nothing
    else: nothing about teaching or asking for a class.
--}}
@use('App\Enums\CalendarTone')
@use('App\Http\Controllers\Public\Classes\ShowClasses')
<x-layouts.public :title="ShowClasses::TITLE" :site-name="$organizationName" :sign-in-return-to="$signInReturnTo">
    <x-page-header :title="ShowClasses::TITLE" />
    <div id="publicClasses" data-mh-part>
        @if ($unavailable !== null)
            <x-empty icon="calendar-event" testid="classesUnavailable">
                The classes cannot be shown now. {{ $unavailable !== '' ? $unavailable : 'Try again in a minute.' }}
            </x-empty>
        @elseif ($cards === [])
            <x-empty icon="calendar-event" testid="noClasses">No classes to show</x-empty>
        @else
            <div class="mh-grid">
                @foreach ($cards as $card)
                    <section class="card mh-card" aria-labelledby="publicCourse{{ $loop->index }}" data-testid="publicCourse">
                        <div class="card-body d-flex flex-column align-items-start gap-2">
                            <span class="{{ CalendarTone::Teaching->classes() }}">{{ $card->mark }}</span>
                            <h2 class="h3 mb-0" id="publicCourse{{ $loop->index }}">{{ $card->name }}</h2>
                            @if ($card->asks !== [])
                                <span class="d-flex flex-wrap gap-1">
                                    @foreach ($card->asks as $ask)
                                        <span class="{{ CalendarTone::Plain->classes() }}">{{ $ask }}</span>
                                    @endforeach
                                </span>
                            @endif
                            @if ($card->price !== null || $card->otherPrice !== null)
                                <span class="d-flex flex-column">
                                    @if ($card->price !== null)
                                        <span class="mh-price">{{ $card->price }}</span>
                                    @endif
                                    @if ($card->otherPrice !== null)
                                        <span class="mh-price__other">{{ $card->otherPrice }}</span>
                                    @endif
                                </span>
                            @endif
                            <ul class="list-unstyled d-grid gap-1 mb-0 w-100">
                                @foreach ($card->classes as $class)
                                    <li>
                                        <a class="d-flex flex-wrap justify-content-between align-items-center gap-2" href="{{ $class['href'] }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Public\Classes\ShowClasses::LIST }}" data-testid="publicClass">
                                            <span>{{ $class['day'] }}</span>
                                            @if ($class['seatsWords'] !== null)
                                                <span class="{{ $class['seats']->classes() }}">{{ $class['seatsWords'] }}</span>
                                            @endif
                                        </a>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    </section>
                @endforeach
            </div>
        @endif
    </div>
</x-layouts.public>
