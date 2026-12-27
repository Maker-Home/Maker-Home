{{--
    A program's page itself (App\Http\Controllers\Public\Classes\ShowProgram, POR-8, EVT-17), the same for a
    visitor and a person signed in ($signedIn), inside the layout public/classes/program.blade.php chooses.

    The head (<x-page-header>): "All classes", the way back to the Classes page, the visitor's or the
    member's ($back); the program's name as the page's title; and in its line the marks, its first category,
    or "Class" ($mark), in the teaching colour, and who can come ($who), "Members" first for a program for
    members, as its card marks it, in the teaching colour and the rest in the plain colour. Under it one
    column (.mh-program-page__main): its picture at sixteen to nine, the column's width, or the kit's plain
    tile with its icon where it has none, at the public address for a visitor; the facts ($facts) with
    <x-facts>, and for a person signed in Next class, a link to that class's own page ($nextSession); its
    description ($text), drawn as a document's text is (<x-feature::documents.version-body>), at reading
    width; under the description the two cards (.mh-program-page__actions, side by side where the width
    allows, else one above the other); for a person the summary of the program's reviews is given to, the
    card Reviews ($reviews and the page of its classes, $reviewClasses, portal.classes.reviews); and last the card Pictures from classes, the kit's
    gallery of the approved pictures of its classes' reviews ($gallery, App\Support\Programs\ProgramGallery),
    each opening its own page in the modal; left out where it has none.

    The two cards, each with the head of a registration side (<x-feature::sessions.register.side>). "Coming
    classes": the line "Pick a day and register", for a visitor with the price a visitor pays ($price) large
    and the member's ($otherPrice) small under it, or for a program for members the member's price with "For
    members" under it; then each class still to come ($classes), the soonest first, as a row of its moment
    (<x-moment>), its seats as the calendar's dot and words where the line says them, and Register, which
    opens the class's own page, or for a visitor's class of a program for members Sign in, which signs the
    visitor in and comes back to the class's page, or for a person outside who the program is for
    ($excluded) Register drawn disabled with the server's words ($missing, <x-permitted-action>, `codingStandards.md`, Pages); with
    none, "No dates scheduled", and where they cannot be read, that they cannot be shown now.

    The second card, for a visitor, is "Request a date", which says that a person signed in asks for a date,
    that asking schedules nothing and that they hear first if one is set, with Sign in to ask, a form that opens signing in ($signIn) and comes
    back to this page ($signInReturnTo), in the look $askVariant gives. For a person signed in it is "I'm
    interested!", the part ShowProgram::SIDE that each press redraws, one of four ($side): the form, with
    "Days that suit you", "Times that suit you" (portal/classes/times.blade.php), Send and one line under it
    ($action, $key); "You're interested", the days and times, and Not interested behind the kit's "are you
    sure", which names the program so it comes back here ($asked); "A class is scheduled", its day, and
    Details, to the class's page, or for a person who cannot come to it ($cannotCome) Register drawn disabled
    with the server's words ($missing); or what stops the person, in the server's words ($missing), and
    nothing to press, or for a person outside who the program is for ($excluded) "I'm interested!" drawn
    disabled with those words. What the last press did is the page's notice, and the refusal of its form is
    drawn at the top of the card. Next class, Register and Details open another record, so each is marked a
    page.
--}}
@use('App\Enums\CalendarTone')
@use('App\Enums\ButtonVariant')
@use('App\Http\Controllers\Portal\Classes\RequestSession')
@use('App\Http\Controllers\Portal\Classes\WithdrawSessionRequest')
@use('App\Http\Controllers\Public\Classes\PublicProgramCard')
@use('App\Http\Controllers\Public\Classes\ShowProgram')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Kit\NoPermission')
@use('App\Support\Programs\ProgramGallery')
@php
    $refusal = $signedIn ? ($faults->refusalFor(RequestSession::FORM) ?? $faults->refusalFor(WithdrawSessionRequest::FORM)) : null;
@endphp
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
            <x-picture class="mh-session-picture mh-program-page__picture" :picture="$picture" :public="! $signedIn" testid="publicProgramPicture" />
        @else
            <span class="mh-program-tile__picture mh-program-page__picture" data-testid="publicProgramNoPicture">
                <span class="mh-program-tile__placeholder"><x-icon name="calendar-event" /></span>
            </span>
        @endif
        @if ($facts !== [] || ($signedIn && $nextSession !== null))
            <x-facts testid="publicProgramFacts">
                @foreach ($facts as $fact)
                    <x-facts.fact :label="$fact['label']" :value="$fact['value']" />
                @endforeach
                @if ($signedIn && $nextSession !== null)
                    <div class="mh-fact">
                        <dt class="mh-fact__label">Next class</dt>
                        <dd class="mh-fact__value">
                            <a class="mh-fact__line" href="{{ $nextSession['href'] }}" data-mh-page data-testid="programNextClass">{{ $nextSession['day'] }}</a>
                        </dd>
                    </div>
                @endif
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
                                        @elseif ($signedIn && $excluded)
                                            <x-permitted-action :when="false" label="Register" :words="$missing ?? NoPermission::WORDS" small testid="publicProgramRegister" />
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
                    @if ($signedIn)
                        <x-feature::sessions.register.side id="programAskTitle" title="I'm interested!" level="2" part="programAskSide" data-testid="programAsk">
                            @if ($refusal !== null)
                                <div data-testid="programRefused"><x-refusal :refusal="$refusal" /></div>
                            @endif
                            @if ($side === ShowProgram::ASK)
                                <form method="post" action="{{ $action }}" data-testid="programAskForm" data-mh-target="{{ \App\Http\Controllers\Public\Classes\ShowProgram::SIDE }}">
                                    @csrf
                                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
                                    @include('portal.classes.times', ['form' => RequestSession::FORM, 'prefix' => 'programAsk'])
                                    <x-button variant="primary" class="w-100">Send</x-button>
                                    <p class="text-secondary small mt-2 mb-0">You will be told first if it is scheduled.</p>
                                </form>
                            @elseif ($side === ShowProgram::ASKED && $asked !== null)
                                <p class="fw-bold mb-1" data-testid="programAsked">You're interested</p>
                                <p class="text-secondary" data-testid="programAskedWhen">{{ $asked['when'] }}</p>
                                <x-confirm-action id="withdrawProgramRequest" testid="withdrawSessionRequest" label="Not interested" :title="'Remove your interest in '.$program->name.'?'" confirm="Remove"
                                                  method="delete" :action="$asked['withdraw']" small :target="\App\Http\Controllers\Public\Classes\ShowProgram::SIDE"
                                                  :etag="RecordTags::forForm(request(), WithdrawSessionRequest::FORM, $asked['etag'])">
                                    <x-slot:fields>
                                        <input type="hidden" name="{{ WithdrawSessionRequest::FROM_PROGRAM }}" value="{{ $program->id }}">
                                    </x-slot:fields>
                                </x-confirm-action>
                            @elseif ($side === ShowProgram::SCHEDULED && $nextSession !== null)
                                <p class="fw-bold mb-1" data-testid="programScheduled">A class is scheduled</p>
                                <p class="text-secondary">{{ $nextSession['day'] }}</p>
                                @if ($cannotCome)
                                    <x-permitted-action :when="false" label="Register" :words="$missing ?? NoPermission::WORDS" testid="programScheduledRegister" />
                                @else
                                    <x-button variant="primary" :href="$nextSession['href']" testid="programScheduledDetails" data-mh-page>Details</x-button>
                                @endif
                            @elseif ($excluded && $missing !== null)
                                <x-permitted-action :when="false" label="I'm interested!" :words="$missing" testid="programAskDisabled" class="w-100" />
                                <p class="text-secondary small mt-2 mb-0" data-testid="programMissing">{{ $missing }}</p>
                            @elseif ($missing !== null)
                                <p class="mb-0" data-testid="programMissing">{{ $missing }}</p>
                            @endif
                        </x-feature::sessions.register.side>
                    @else
                        <x-feature::sessions.register.side id="publicProgramAskTitle" :title="ShowProgram::ASK_TITLE" level="2" data-testid="publicProgramAsk">
                            <p class="text-secondary">Want a date that suits you? Sign in to ask for one. Asking does not schedule a class, and you will hear first if one is set.</p>
                            <form method="get" action="{{ $signIn }}" data-testid="publicProgramSignInForm" data-mh-page>
                                <input type="hidden" name="returnTo" value="{{ $signInReturnTo }}">
                                <x-button :variant="$askVariant" class="w-100" testid="publicProgramSignIn">{{ ShowProgram::SIGN_IN }}</x-button>
                            </form>
                        </x-feature::sessions.register.side>
                    @endif
                </div>
            </div>
        </div>
        @if ($signedIn && $reviews !== null)
            <div class="mt-3">@include('portal.classes.reviews', ['summary' => $reviews, 'classes' => $reviewClasses ?? null])</div>
        @endif
        @if ($gallery !== [])
            <x-card :title="ProgramGallery::TITLE" id="publicProgramPicturesTitle" testid="publicProgramPictures" class="mt-3">
                <x-gallery :label="ProgramGallery::TITLE" testid="publicProgramGallery">
                    @foreach ($gallery as $item)
                        <x-gallery.picture :picture="$item['picture']" :href="$item['href']" :alt="$item['alt']" :public="! $signedIn" />
                    @endforeach
                </x-gallery>
            </x-card>
        @endif
    </div>
</div>
