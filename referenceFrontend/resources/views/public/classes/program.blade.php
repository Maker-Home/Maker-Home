{{--
    A program's page for a visitor (App\Http\Controllers\Public\Classes\ShowProgram, POR-8, EVT-17), a
    page of its own in the public layout, whose sign-in comes back to this page, which draws the member's
    view of the program once they are signed in. Its head carries the page's canonical address and a sentence
    of its description ($canonical, $description, POR-24) and its Open Graph tags
    (public/classes/openGraph.blade.php).

    The head (<x-page-header>): "All classes", the way back to the Classes page ($back); the program's name as
    the page's title; and in its line the marks, its first category, or "Class" ($mark), in the teaching
    colour, and who can come ($who), "Members" first for a program for members, as its card marks it, in the
    teaching colour and the rest in the plain colour. Under it one column (.mh-program-page__main), as the
    member's page of a program stands: its picture at sixteen to nine, the column's width, or the kit's
    plain tile with its icon where it has none; the facts ($facts) with <x-facts>; its description ($text),
    drawn as a document's text is (<x-feature::documents.version-body>), at reading width; under the
    description the two cards of registering (.mh-program-page__actions, side by side where the width
    allows, else one above the other); and last the card Pictures from classes, the kit's gallery of the
    approved pictures of its classes' reviews ($gallery, App\Support\Programs\ProgramGallery), each opening
    its own page in the modal; left out where it has none.

    The two cards, each with the head of a registration side (<x-feature::sessions.register.side>). "Coming classes":
    the line "Pick a day and register" and the price a visitor pays ($price) large, with the member's
    ($otherPrice) small under it, or for a program for members the member's price with "For members" under
    it; then each class still to come ($classes), the soonest first, as a row of its moment (<x-moment>),
    its seats as the calendar's dot and words where the line says them, and Register, which opens the
    class's own page, or for a class of a program for members Sign in, which signs the visitor in and comes
    back to the class's page; with none, "No dates scheduled", and where they cannot be read, that they
    cannot be shown now. Then
    "Request a date", which says that a person signed in asks for a date and is told first when one is set,
    with Sign in to ask, a form that opens signing in ($signIn) and comes back to this page
    ($signInReturnTo), in the look $askVariant gives.
--}}
@use('App\Enums\CalendarTone')
@use('App\Enums\ButtonVariant')
@use('App\Http\Controllers\Public\Classes\PublicProgramCard')
@use('App\Http\Controllers\Public\Classes\ShowProgram')
<x-layouts.public :title="$program->name" :site-name="$organizationName" :sign-in-return-to="$signInReturnTo" :canonical="$canonical" :description="$description">
    <x-slot:head>@include('public.classes.openGraph')</x-slot:head>
    <div class="mh-program-page" data-testid="publicProgramPage">
        <x-page-header :title="$program->name" :back="$back" back-label="All classes" data-testid="publicProgramHead">
            <span class="mh-program-page__marks">
                <span class="{{ CalendarTone::Teaching->classes() }}">{{ $mark }}</span>
                @foreach ($who as $words)
                    <span class="{{ ($words === PublicProgramCard::MEMBERS ? CalendarTone::Teaching : CalendarTone::Plain)->classes() }}">{{ $words }}</span>
                @endforeach
            </span>
        </x-page-header>
        <div class="mh-program-page__main">
            @if ($picture !== null)
                <x-picture class="mh-session-picture mh-program-page__picture" :picture="$picture" public testid="publicProgramPicture" />
            @else
                <span class="mh-program-tile__picture mh-program-page__picture" data-testid="publicProgramNoPicture">
                    <span class="mh-program-tile__placeholder"><x-icon name="calendar-event" /></span>
                </span>
            @endif
            @if ($facts !== [])
                <x-facts testid="publicProgramFacts">
                    @foreach ($facts as $fact)
                        <x-facts.fact :label="$fact['label']" :value="$fact['value']" />
                    @endforeach
                </x-facts>
            @endif
            @if (! $text->isEmpty())
                <div class="mh-program-page__text" data-testid="publicProgramText">
                    <x-feature::documents.version-body :body="$text" />
                </div>
            @endif
            <div class="mh-program-page__actions" data-testid="publicProgramActions">
                <div class="card">
                    <div class="card-body">
                        <x-feature::sessions.register.side id="publicProgramClassesTitle" title="Coming classes" :line="ShowProgram::PICK" :price="$price" :price-note="$otherPrice" level="2" data-testid="publicProgramClasses">
                            @if ($classesUnavailable)
                                <p class="text-secondary mb-0" data-testid="publicProgramClassesUnavailable">The coming classes cannot be shown now. Try again in a minute.</p>
                            @elseif ($classes === [])
                                <p class="text-secondary mb-0" data-testid="publicProgramNoClasses">{{ PublicProgramCard::NO_DATES }}</p>
                            @else
                                <ul class="list-unstyled mb-0">
                                    @foreach ($classes as $class)
                                        <li class="mh-program-classes__row" data-testid="publicProgramClass">
                                            <span class="mh-program-classes__when">
                                                <x-moment :at="$class['starts']" />
                                                @if ($class['seatsWords'] !== null)
                                                    <span class="d-flex {{ $class['seats']->classes() }}">{{ $class['seatsWords'] }}</span>
                                                @endif
                                            </span>
                                            @if ($class['signIn'])
                                                <x-button :variant="ButtonVariant::Primary" small :href="$class['href']" testid="publicProgramClassSignIn" data-mh-page>{{ ShowProgram::SIGN_IN_TO_REGISTER }}</x-button>
                                            @else
                                                <x-button :variant="ButtonVariant::Primary" small :href="$class['href']" testid="publicProgramRegister" data-mh-page>Register</x-button>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </x-feature::sessions.register.side>
                    </div>
                </div>
                <div class="card">
                    <div class="card-body">
                        <x-feature::sessions.register.side id="publicProgramAskTitle" :title="ShowProgram::ASK_TITLE" level="2" data-testid="publicProgramAsk">
                            <p class="text-secondary">Want a date that suits you? Sign in to say when, and you will be told first when one is set.</p>
                            <form method="get" action="{{ $signIn }}" data-testid="publicProgramSignInForm" data-mh-page>
                                <input type="hidden" name="returnTo" value="{{ $signInReturnTo }}">
                                <x-button :variant="$askVariant" class="w-100" testid="publicProgramSignIn">{{ ShowProgram::SIGN_IN }}</x-button>
                            </form>
                        </x-feature::sessions.register.side>
                    </div>
                </div>
            </div>
            @if ($gallery !== [])
                <x-card :title="\App\Support\Programs\ProgramGallery::TITLE" id="publicProgramPicturesTitle" testid="publicProgramPictures" class="mt-3">
                    <x-gallery :label="\App\Support\Programs\ProgramGallery::TITLE" testid="publicProgramGallery">
                    @foreach ($gallery as $item)
                        <x-gallery.picture :picture="$item['picture']" :href="$item['href']" :alt="$item['alt']" public />
                    @endforeach
                </x-gallery>
                </x-card>
            @endif
        </div>
    </div>
</x-layouts.public>
