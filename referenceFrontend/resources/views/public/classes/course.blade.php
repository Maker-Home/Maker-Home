{{--
    A course's page for a visitor (App\Http\Controllers\Public\Classes\ShowPublicCourse, POR-8, EVT-17), one
    <x-event-panel> with one side, in the public layout, whose sign-in comes back to the member's page of the
    course. Its close link leads to the Classes page ($back), which it is opened over. Opened by its own
    address, the kit's head stands above it, "Classes" with the way back; the modal takes the panel alone.

    The top: its first category as the mark, or "Class"; its name; its picture where it has one; its
    description as text ($text); and the facts ($facts), drawn with <x-facts>. Under them "Coming classes":
    each class for everyone still to come ($classes, App\Support\Calendar\CalendarEvent), the soonest first,
    as a row of its moment (<x-moment>), its seats as the calendar's dot and words where the line says them,
    and Register, which opens the class's own page in the same dialog; with none, "No dates scheduled", and
    where they cannot be read, that they cannot be shown now. The side, "Ask for a date", says that a
    person signed in asks for a date and is told first when one is set, with Sign in to ask, a form that
    opens signing in ($signIn) and comes back to the member's page of the course ($signInReturnTo).
--}}
@use('App\Enums\ButtonVariant')
@use('App\Http\Controllers\Public\Classes\PublicCourseCard')
@use('App\Http\Controllers\Public\Classes\ShowPublicCourse')
<x-layouts.public :title="$course->name" :site-name="$organizationName" :sign-in-return-to="$signInReturnTo">
    <x-page-header :title="\App\Http\Controllers\Public\Classes\ShowClasses::TITLE" :back="$back" back-label="All classes" />
    <x-event-panel id="publicCoursePanel" testid="publicCoursePanel" :title="$course->name" :back="$back" :mark="$mark" level="2">
        @if ($picture !== null)
            <img class="mh-event-picture mb-3" src="{{ $picture['path'] }}" width="{{ $picture['width'] }}" height="{{ $picture['height'] }}" alt="" data-testid="publicCoursePicture">
        @endif
        @foreach ($text as $paragraph)
            <p>{{ $paragraph }}</p>
        @endforeach
        <x-slot:facts>
            @if ($facts !== [])
                <x-facts testid="publicCourseFacts">
                    @foreach ($facts as $fact)
                        <x-facts.fact :label="$fact['label']" :value="$fact['value']" />
                    @endforeach
                </x-facts>
            @endif
            <section class="mh-course-classes" aria-labelledby="publicCourseClassesTitle" data-testid="publicCourseClasses">
                <h3 class="h4" id="publicCourseClassesTitle">Coming classes</h3>
                @if ($classesUnavailable)
                    <p class="text-secondary mb-0" data-testid="publicCourseClassesUnavailable">The coming classes cannot be shown now. Try again in a minute.</p>
                @elseif ($classes === [])
                    <p class="text-secondary mb-0" data-testid="publicCourseNoClasses">{{ PublicCourseCard::NO_DATES }}</p>
                @else
                    <ul class="list-unstyled mb-0">
                        @foreach ($classes as $class)
                            <li class="mh-course-classes__row" data-testid="publicCourseClass">
                                <span class="mh-course-classes__when"><x-moment :at="$class->starts" /></span>
                                @if ($class->seatsWords !== null)
                                    <span class="{{ $class->seats->classes() }}">{{ $class->seatsWords }}</span>
                                @endif
                                <x-button :variant="ButtonVariant::Primary" small :href="$class->href" modal testid="publicCourseRegister" data-mh-page>Register</x-button>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        </x-slot:facts>
        <x-slot:sides>
            <x-register id="publicCourseAsk" label="{{ ShowPublicCourse::ASK }}" testid="publicCourseAsk" :signed-in="true">
                <x-slot:member>
                    <x-register.side id="publicCourseAskTitle" :title="ShowPublicCourse::ASK" level="3">
                        <p class="text-secondary">Want a date that suits you? Sign in to say when, and you will be told first when one is set.</p>
                        <form method="get" action="{{ $signIn }}" data-testid="publicCourseSignInForm" data-mh-page>
                            <input type="hidden" name="returnTo" value="{{ $signInReturnTo }}">
                            <x-button :variant="ButtonVariant::Primary" class="w-100" testid="publicCourseSignIn">{{ ShowPublicCourse::SIGN_IN }}</x-button>
                        </form>
                    </x-register.side>
                </x-slot:member>
            </x-register>
        </x-slot:sides>
    </x-event-panel>
</x-layouts.public>
