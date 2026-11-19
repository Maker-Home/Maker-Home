{{--
    The line under the visitor's calendar that gives the public calendar feed (EVT-14), drawn by
    <x-calendar feed-line> as the line to the next month is: "Add to your calendar", a link to $href
    (App\Support\Calendar\CalendarFeedLine), the address the organization's read gives, which carries the
    category chosen on the calendar where one is chosen. The page never calls it.
--}}
@use('App\Support\Calendar\CalendarFeedLine')
<p class="mh-calendar__more" data-testid="calendarFeedLine"><a href="{{ $href }}">{{ CalendarFeedLine::WORDS }}</a></p>
