{{--
    A program's page for a person signed in (App\Http\Controllers\Public\Classes\ShowProgram, EVT-17, POR-24), at
    the program's one address, one <x-feature::sessions.session-panel> with one
    side, which marks the modal's body itself, asks the modal to show this page's own address while it is
    open (data-mh-modal-address) and to draw in itself what follows a press of its forms
    (data-mh-modal-stays). Its close link leads to the page of classes ($back).

    The top: the mark "Class", the name, the description ($text), drawn as a document's text is, under it the card Pictures from
    classes, the kit's gallery of the approved pictures of its classes' reviews ($gallery), left out where it has
    none, then the card Reviews where
    the summary of the program's reviews is given ($reviews, portal.classes.reviews), the facts ($facts), and Next
    class, a link to that class's own page ($nextSession), drawn with the classes of <x-facts.fact>. The side,
    "I'm interested!", is one of four ($side): the form, with "Days that suit you", "Times that suit
    you" (portal/classes/times.blade.php), Send and one line under it ($action, $key); "You're
    interested", the days and times, and Not interested behind the kit's "are you sure", which names the
    program so it comes back
    here ($asked); "A class is scheduled", its day, and Details, to the class's page, or for a person who
    cannot come to it ($cannotCome) Register drawn disabled with the server's words ($missing); or what
    stops the person, in the server's words ($missing), and nothing to press, or for a person outside who
    the program is for ($excluded) "I'm interested!" drawn disabled with those words (<x-permitted-action>,
    D312). What the last press did, or the
    refusal of its form, is drawn at the top of the side, the done line marked as the notice. In the modal
    the page draws the answers of its forms in itself; as a page of its own each press redraws the side,
    the part ShowProgram::SIDE. Next class and Details open another record, so each is marked a page.
--}}
@use('App\Http\Controllers\Portal\Classes\RequestSession')
@use('App\Http\Controllers\Public\Classes\ShowProgram')
@use('App\Http\Controllers\Portal\Classes\WithdrawSessionRequest')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $refusal = $faults->refusalFor(RequestSession::FORM) ?? $faults->refusalFor(WithdrawSessionRequest::FORM);
@endphp
<x-layouts.portal :title="$program->name">
    <x-feature::sessions.session-panel id="programPanel" testid="programPanel" :title="$program->name" :back="$back" mark="Class" data-mh-modal-address data-mh-modal-stays>
        @if (! $text->isEmpty())
            <div data-testid="programText"><x-feature::documents.version-body :body="$text" /></div>
        @endif
        @if ($gallery !== [])
            <x-card :title="\App\Support\Programs\ProgramGallery::TITLE" id="programPicturesTitle" testid="programPictures" class="mb-3">
                <x-gallery :label="\App\Support\Programs\ProgramGallery::TITLE" testid="programGallery">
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
            @if ($facts !== [] || $nextSession !== null)
                <x-facts testid="programFacts">
                    @foreach ($facts as $fact)
                        <x-facts.fact :label="$fact['label']" :value="$fact['value']" />
                    @endforeach
                    @if ($nextSession !== null)
                        <div class="mh-fact">
                            <dt class="mh-fact__label">Next class</dt>
                            <dd class="mh-fact__value">
                                <a class="mh-fact__line" href="{{ $nextSession['href'] }}" data-mh-page data-testid="programNextClass">{{ $nextSession['day'] }}</a>
                            </dd>
                        </div>
                    @endif
                </x-facts>
            @endif
        </x-slot:facts>
        <x-slot:sides>
            <x-feature::sessions.register id="programAsk" label="I'm interested!" testid="programAsk" :signed-in="true">
                <x-slot:member>
                    <x-feature::sessions.register.side id="programAskTitle" title="I'm interested!" level="2" part="programAskSide">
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
                                              :etag="\App\Support\Admin\RecordTags::forForm(request(), WithdrawSessionRequest::FORM, $asked['etag'])">
                                <x-slot:fields>
                                    <input type="hidden" name="{{ WithdrawSessionRequest::FROM_PROGRAM }}" value="{{ $program->id }}">
                                </x-slot:fields>
                            </x-confirm-action>
                        @elseif ($side === ShowProgram::SCHEDULED && $nextSession !== null)
                            <p class="fw-bold mb-1" data-testid="programScheduled">A class is scheduled</p>
                            <p class="text-secondary">{{ $nextSession['day'] }}</p>
                            @if ($cannotCome)
                                <x-permitted-action :when="false" label="Register" :words="$missing ?? \App\Support\Kit\NoPermission::WORDS" testid="programScheduledRegister" />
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
                </x-slot:member>
            </x-feature::sessions.register>
        </x-slot:sides>
    </x-feature::sessions.session-panel>
</x-layouts.portal>
