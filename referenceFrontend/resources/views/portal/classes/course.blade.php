{{--
    A course's page (App\Http\Controllers\Portal\Classes\ShowCourse, EVT-17), one <x-feature::events.event-panel> with one
    side, which marks the modal's body itself, asks the modal to show this page's own address while it is
    open (data-mh-modal-address) and to draw in itself what follows a press of its forms
    (data-mh-modal-stays). Its close link leads to the page of classes ($back).

    The top: the mark "Class", the name, the description ($text), drawn as a document's text is, under it the card Pictures from
    classes, the kit's gallery of the approved pictures of its classes' reviews ($gallery), left out where it has
    none, then the card Reviews where
    the summary of the course's reviews is given ($reviews, portal.classes.reviews), the facts ($facts), and Next
    class, a link to that class's own page ($nextClass), drawn with the classes of <x-facts.fact>. The side,
    "I'm interested!", is one of four ($side): the form, with "Days that suit you", "Times that suit
    you" (portal/classes/times.blade.php), Send and one line under it ($action, $key); "You're
    interested", the days and times, and Not interested behind the kit's "are you sure", which names the
    course so it comes back
    here ($asked); "A class is scheduled", its day, and Details, to the class's page, or for a person who
    cannot come to it ($cannotCome) Register drawn disabled with the server's words ($missing); or what
    stops the person, in the server's words ($missing), and nothing to press, or for a person outside who
    the course is for ($excluded) "I'm interested!" drawn disabled with those words (<x-permitted-action>,
    D312). What the last press did, or the
    refusal of its form, is drawn at the top of the side, the done line marked as the notice. In the modal
    the page draws the answers of its forms in itself; as a page of its own each press redraws the side,
    the part ShowCourse::SIDE. Next class and Details open another record, so each is marked a page.
--}}
@use('App\Http\Controllers\Portal\Classes\RequestCourseClass')
@use('App\Http\Controllers\Portal\Classes\ShowCourse')
@use('App\Http\Controllers\Portal\Classes\WithdrawClassRequest')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $refusal = $faults->refusalFor(RequestCourseClass::FORM) ?? $faults->refusalFor(WithdrawClassRequest::FORM);
@endphp
<x-layouts.portal :title="$course->name">
    <x-feature::events.event-panel id="coursePanel" testid="coursePanel" :title="$course->name" :back="$back" mark="Class" data-mh-modal-address data-mh-modal-stays>
        @if (! $text->isEmpty())
            <div data-testid="courseText"><x-feature::documents.version-body :body="$text" /></div>
        @endif
        @if ($gallery !== [])
            <x-card :title="\App\Support\Classes\CourseGallery::TITLE" id="coursePicturesTitle" testid="coursePictures" class="mb-3">
                <x-gallery :label="\App\Support\Classes\CourseGallery::TITLE" testid="courseGallery">
                    @foreach ($gallery as $item)
                        <x-gallery.picture :picture="$item['picture']" :href="$item['href']" :alt="$item['alt']" />
                    @endforeach
                </x-gallery>
            </x-card>
        @endif
        @if ($reviews !== null)
            @include('portal.classes.reviews', ['summary' => $reviews])
        @endif
        <x-slot:facts>
            @if ($facts !== [] || $nextClass !== null)
                <x-facts testid="courseFacts">
                    @foreach ($facts as $fact)
                        <x-facts.fact :label="$fact['label']" :value="$fact['value']" />
                    @endforeach
                    @if ($nextClass !== null)
                        <div class="mh-fact">
                            <dt class="mh-fact__label">Next class</dt>
                            <dd class="mh-fact__value">
                                <a class="mh-fact__line" href="{{ $nextClass['href'] }}" data-mh-page data-testid="courseNextClass">{{ $nextClass['day'] }}</a>
                            </dd>
                        </div>
                    @endif
                </x-facts>
            @endif
        </x-slot:facts>
        <x-slot:sides>
            <x-feature::events.register id="courseAsk" label="I'm interested!" testid="courseAsk" :signed-in="true">
                <x-slot:member>
                    <x-feature::events.register.side id="courseAskTitle" title="I'm interested!" level="2" part="courseAskSide">
                        @if ($refusal !== null)
                            <div data-testid="courseRefused"><x-refusal :refusal="$refusal" /></div>
                        @endif
                        @if ($side === ShowCourse::ASK)
                            <form method="post" action="{{ $action }}" data-testid="courseAskForm" data-mh-target="{{ \App\Http\Controllers\Portal\Classes\ShowCourse::SIDE }}">
                                @csrf
                                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
                                @include('portal.classes.times', ['form' => RequestCourseClass::FORM, 'prefix' => 'courseAsk'])
                                <x-button variant="primary" class="w-100">Send</x-button>
                                <p class="text-secondary small mt-2 mb-0">You will be told first if it is scheduled.</p>
                            </form>
                        @elseif ($side === ShowCourse::ASKED && $asked !== null)
                            <p class="fw-bold mb-1" data-testid="courseAsked">You're interested</p>
                            <p class="text-secondary" data-testid="courseAskedWhen">{{ $asked['when'] }}</p>
                            <x-confirm-action id="withdrawCourseRequest" testid="withdrawClassRequest" label="Not interested" :title="'Remove your interest in '.$course->name.'?'" confirm="Remove"
                                              method="delete" :action="$asked['withdraw']" small :target="\App\Http\Controllers\Portal\Classes\ShowCourse::SIDE"
                                              :etag="\App\Support\Admin\RecordTags::forForm(request(), WithdrawClassRequest::FORM, $asked['etag'])">
                                <x-slot:fields>
                                    <input type="hidden" name="{{ WithdrawClassRequest::FROM_COURSE }}" value="{{ $course->id }}">
                                </x-slot:fields>
                            </x-confirm-action>
                        @elseif ($side === ShowCourse::SCHEDULED && $nextClass !== null)
                            <p class="fw-bold mb-1" data-testid="courseScheduled">A class is scheduled</p>
                            <p class="text-secondary">{{ $nextClass['day'] }}</p>
                            @if ($cannotCome)
                                <x-permitted-action :when="false" label="Register" :words="$missing ?? \App\Support\Kit\NoPermission::WORDS" testid="courseScheduledRegister" />
                            @else
                                <x-button variant="primary" :href="$nextClass['href']" testid="courseScheduledDetails" data-mh-page>Details</x-button>
                            @endif
                        @elseif ($excluded && $missing !== null)
                            <x-permitted-action :when="false" label="I'm interested!" :words="$missing" testid="courseAskDisabled" class="w-100" />
                            <p class="text-secondary small mt-2 mb-0" data-testid="courseMissing">{{ $missing }}</p>
                        @elseif ($missing !== null)
                            <p class="mb-0" data-testid="courseMissing">{{ $missing }}</p>
                        @endif
                    </x-feature::events.register.side>
                </x-slot:member>
            </x-feature::events.register>
        </x-slot:sides>
    </x-feature::events.event-panel>
</x-layouts.portal>
