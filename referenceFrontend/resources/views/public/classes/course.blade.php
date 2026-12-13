{{--
    A course's page for a visitor (App\Http\Controllers\Public\Classes\ShowPublicCourse, POR-8, EVT-17), a
    page of its own in the public layout, whose sign-in comes back to the member's page of the course.

    The head (<x-page-header>): "All classes", the way back to the Classes page ($back); the course's name as
    the page's title; and in its line the marks, its first category, or "Class" ($mark), in the teaching
    colour, and who can come ($who), "Members" first for a course for members, as its card marks it, in the
    teaching colour and the rest in the plain colour. Under it the kit's two columns (<x-split>).

    The main column: its picture at sixteen to nine, the column's width, or the kit's plain tile with its icon
    where it has none; the facts ($facts) with <x-facts>; and its description ($text), drawn as a document's
    text is (<x-feature::documents.version-body>), at reading width. Under it the card Pictures from classes, the kit's gallery of the approved pictures of its classes'
    reviews ($gallery, App\Support\Classes\CourseGallery), each opening its own page in the modal; left out
    where it has none.

    The side, two cards, each with the head of a registration side (<x-feature::events.register.side>). "Coming classes":
    the line "Pick a day and register" and the price a visitor pays ($price) large, with the member's
    ($otherPrice) small under it, or for a course for members the member's price with "For members" under
    it; then each class still to come ($classes), the soonest first, as a row of its moment (<x-moment>),
    its seats as the calendar's dot and words where the line says them, and Register, which opens the
    class's own page, or for a class of a course for members Sign in, which signs the visitor in and comes
    back to the class's page; with none, "No dates scheduled", and where they cannot be read, that they
    cannot be shown now. Then
    "Request a date", which says that a person signed in asks for a date and is told first when one is set,
    with Sign in to ask, a form that opens signing in ($signIn) and comes back to the member's page of the
    course ($signInReturnTo), in the look $askVariant gives.
--}}
@use('App\Enums\CalendarTone')
@use('App\Enums\ButtonVariant')
@use('App\Http\Controllers\Public\Classes\PublicCourseCard')
@use('App\Http\Controllers\Public\Classes\ShowPublicCourse')
<x-layouts.public :title="$course->name" :site-name="$organizationName" :sign-in-return-to="$signInReturnTo">
    <div class="mh-course-page" data-testid="publicCoursePage">
        <x-page-header :title="$course->name" :back="$back" back-label="All classes" data-testid="publicCourseHead">
            <span class="mh-course-page__marks">
                <span class="{{ CalendarTone::Teaching->classes() }}">{{ $mark }}</span>
                @foreach ($who as $words)
                    <span class="{{ ($words === PublicCourseCard::MEMBERS ? CalendarTone::Teaching : CalendarTone::Plain)->classes() }}">{{ $words }}</span>
                @endforeach
            </span>
        </x-page-header>
        <x-split>
            <x-slot:side>
                <div class="card mb-3">
                    <div class="card-body">
                        <x-feature::events.register.side id="publicCourseClassesTitle" title="Coming classes" :line="ShowPublicCourse::PICK" :price="$price" :price-note="$otherPrice" level="2" data-testid="publicCourseClasses">
                            @if ($classesUnavailable)
                                <p class="text-secondary mb-0" data-testid="publicCourseClassesUnavailable">The coming classes cannot be shown now. Try again in a minute.</p>
                            @elseif ($classes === [])
                                <p class="text-secondary mb-0" data-testid="publicCourseNoClasses">{{ PublicCourseCard::NO_DATES }}</p>
                            @else
                                <ul class="list-unstyled mb-0">
                                    @foreach ($classes as $class)
                                        <li class="mh-course-classes__row" data-testid="publicCourseClass">
                                            <span class="mh-course-classes__when">
                                                <x-moment :at="$class['starts']" />
                                                @if ($class['seatsWords'] !== null)
                                                    <span class="d-flex {{ $class['seats']->classes() }}">{{ $class['seatsWords'] }}</span>
                                                @endif
                                            </span>
                                            @if ($class['signIn'])
                                                <x-button :variant="ButtonVariant::Primary" small :href="$class['href']" testid="publicCourseClassSignIn" data-mh-page>{{ ShowPublicCourse::SIGN_IN_TO_REGISTER }}</x-button>
                                            @else
                                                <x-button :variant="ButtonVariant::Primary" small :href="$class['href']" testid="publicCourseRegister" data-mh-page>Register</x-button>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </x-feature::events.register.side>
                    </div>
                </div>
                <div class="card">
                    <div class="card-body">
                        <x-feature::events.register.side id="publicCourseAskTitle" :title="ShowPublicCourse::ASK" level="2" data-testid="publicCourseAsk">
                            <p class="text-secondary">Want a date that suits you? Sign in to say when, and you will be told first when one is set.</p>
                            <form method="get" action="{{ $signIn }}" data-testid="publicCourseSignInForm" data-mh-page>
                                <input type="hidden" name="returnTo" value="{{ $signInReturnTo }}">
                                <x-button :variant="$askVariant" class="w-100" testid="publicCourseSignIn">{{ ShowPublicCourse::SIGN_IN }}</x-button>
                            </form>
                        </x-feature::events.register.side>
                    </div>
                </div>
            </x-slot:side>
            @if ($picture !== null)
                <x-picture class="mh-event-picture mh-course-page__picture" :picture="$picture" public testid="publicCoursePicture" />
            @else
                <span class="mh-course-tile__picture mh-course-page__picture" data-testid="publicCourseNoPicture">
                    <span class="mh-course-tile__placeholder"><x-icon name="calendar-event" /></span>
                </span>
            @endif
            @if ($facts !== [])
                <x-facts testid="publicCourseFacts">
                    @foreach ($facts as $fact)
                        <x-facts.fact :label="$fact['label']" :value="$fact['value']" />
                    @endforeach
                </x-facts>
            @endif
            @if (! $text->isEmpty())
                <div class="mh-course-page__text" data-testid="publicCourseText">
                    <x-feature::documents.version-body :body="$text" />
                </div>
            @endif
            @if ($gallery !== [])
                <x-card :title="\App\Support\Classes\CourseGallery::TITLE" id="publicCoursePicturesTitle" testid="publicCoursePictures" class="mt-3">
                    <x-gallery :label="\App\Support\Classes\CourseGallery::TITLE" testid="publicCourseGallery">
                    @foreach ($gallery as $item)
                        <x-gallery.picture :picture="$item['picture']" :href="$item['href']" :alt="$item['alt']" public />
                    @endforeach
                </x-gallery>
                </x-card>
            @endif
        </x-split>
    </div>
</x-layouts.public>
