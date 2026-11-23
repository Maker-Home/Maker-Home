{{--
    One person's onboarding (App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson, MEM-22, POR-12),
    made for a phone. The head, a part of its own: $picture, the private photo or the person's own
    (a data: address, null for none), $person's display name, $legalName beside it where the two differ,
    and the standing. Then the steps, a part of their own (<x-onboarding>): "{n} of {m} done" ($done of
    the rows drawn), and each row of $steps as its record says it, its button opening its form in the
    modal and naming the parts a save redraws: the steps, and the head too where the form can change the
    legal name or the photo. A step the person lacks the permission for keeps its button, disabled. The
    page loads public/assets/camera.js for the photo's form, which the modal draws over it, and
    public/assets/portal/scan.js for Scan badge.

    First the steps of what the certifications Grant is for require ($steps keyed "requirement:"), in the
    server's order, each done or not as the server says. An agreement's step, titled by the agreement, while not
    done has Show code to sign, a press with its key and its agreement that redraws the code's part and the
    steps, its refusal drawn in the row in the server's words, and More, with Email the link and Record paper
    signature for that agreement. Where no age is on record and a code was refused for want of one
    ($step['age']), the step first asks "Is {name} 18 or older?" with 18 or older and Under 18, each a press
    that saves the answer and redraws the steps, drawn disabled without the permission, its refusal drawn in
    the row; until it is answered only Record paper signature is under More. The ID check's step, "ID and
    legal name", opens Check ID in the modal, whose save redraws the head and the steps. A credential's step,
    titled by what it accepts and with its row's id suffixed by it, has Assign card where it accepts a card, which
    opens its form in the modal, and Scan badge where it accepts a QR badge and is not done, its scanner on the
    first such step shown and enabled alone, since public/assets/portal/scan.js drives one scanner and one scan meets each: the kit's scan panel with the camera's view and the
    form a code read is sent by, drawn hidden until public/assets/portal/scan.js finds a camera, its answer
    line holding the answer to the last scan. Where the requirements cannot be read, "requirement:refused"
    holds the server's refusal, drawn in their place and not counted. A step whose state the person is not
    shown ($step['mark'] null) is drawn with no mark, saying the person does not have permission for it, its
    acts disabled, and is not counted. The code's part
    (#onboardingCode), between the head and the steps, holds the code to sign (portal.teaching.signingPanel,
    given onboarding's target and words, $signing), empty with no code kept; public/assets/portal/walkIn.js
    draws its QR code. While a code is shown ($signing['live']), the steps read themselves again every few seconds with the
    code's part. Then the fields ($steps keyed "field:" and the field's token), in the course's order:
    the private photo, its button opening its form in the modal, with Use this photo before it where the
    step gives it, a press that redraws the head and the steps; and each other field with Confirm, a
    press that sends the value on record and redraws the steps, and Edit, which opens its form in the
    modal; each drawn disabled with the kit's sentence where the person may not set it, a refusal of a
    press drawn in its row. Last, while not done, Grant ($steps['grant'], titled by the course's name or
    Orientation), which opens the confirm in the modal, drawn disabled, naming what is still needed, until
    every requirement is met. Each press
    that writes the person (the age, Use this photo, Confirm) carries $person's version tag as the page read
    it (App\Support\Admin\RecordTags); each redraws the steps, so the next press sends the new one.

    Where the course or the class cannot be read, the step keyed "field:course" holds the server's refusal
    (`refused`), drawn in its own words in place of the fields' steps and Grant; where the organization's
    fields are refused, "field:profileFields" holds that refusal, drawn where they would be. Neither is
    counted in "{n} of {m} done" ($done of $of).

    Opened from a class ($fromClass), "Back to {class}" stands under the header, above the steps, a link
    to the class's page; opened by a scan for more than one course ($openFor), "Open for {course}", a link
    for each to the same person with that course. Neither is a part, so a save that redraws the parts keeps
    them.
--}}
@use('App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson')
@use('App\Services\Portal\OnboardingSignatureRequests')
@use('App\Services\Portal\TeachingSignatureRequests')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.portal :title="'Onboarding '.$person->displayName">
    <x-slot:scripts>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
        <script src="/assets/portal/walkIn.js?v={{ (int) filemtime(public_path('assets/portal/walkIn.js')) }}" defer></script>
        <script src="/assets/portal/scan.js?v={{ (int) filemtime(public_path('assets/portal/scan.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="$person->displayName" :back="$back" back-label="Onboarding" />
    @if ($fromClass !== null)
        <a class="btn mh-btn--soft w-100 mb-3" href="{{ $fromClass['href'] }}" data-testid="onboardingBackToClass"><x-icon name="arrow-left" /> {{ $fromClass['words'] }}</a>
    @endif
    @if ($openFor !== [])
        <div class="d-flex flex-column gap-2 mb-3" data-testid="onboardingOpenFor">
            @foreach ($openFor as $link)
                <a class="btn mh-btn--soft w-100" href="{{ $link['href'] }}" data-testid="onboardingOpenForCourse">{{ $link['words'] }}</a>
            @endforeach
        </div>
    @endif
    @include('admin.shared.done')
    <div id="onboardingHead" class="d-flex flex-wrap align-items-center gap-3 mb-3" data-mh-part data-testid="onboardingHead">
        @if ($picture !== null)
            <img class="mh-private-photo" src="{{ $picture }}" alt="Photo of {{ $person->displayName }}" data-testid="onboardingPicture">
        @endif
        <div>
            <p class="h3 mb-1" data-testid="onboardingDisplayName">{{ $person->displayName }}</p>
            @if ($legalName !== null)
                <p class="text-secondary mb-1" data-testid="onboardingLegalName">Legal name: {{ $legalName }}</p>
            @endif
            @if ($person->standing !== null)
                @include('admin.people.standing', ['standing' => $person->standing])
            @else
                <span class="badge bg-secondary-lt" data-testid="standingBadge">No membership</span>
            @endif
        </div>
    </div>
    <div id="onboardingCode" data-mh-part data-testid="onboardingCode">
        @include('portal.teaching.signingPanel', ['signing' => $signing, 'target' => ShowOnboardingPerson::CODE_AND_STEPS, 'words' => $signing['words'], 'class' => 'mb-3'])
    </div>
    <div id="onboardingSteps" data-mh-part @if ($signing['live']) data-mh-read-again="{{ ShowOnboardingPerson::READ_AGAIN_SECONDS }}" data-mh-target="{{ \App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::CODE }}"@endif>
        <x-onboarding id="onboardingStepsTitle" :done="$done" :of="$of">
            @foreach ($steps as $key => $step)
                @continue(! str_starts_with($key, 'requirement:'))
                @if (isset($step['refused']))
                    <li class="list-group-item" data-testid="stepRefused">
                        <x-refusal :refusal="$step['refused']" />
                    </li>
                    @continue
                @endif
                @if ($step['type'] === 'agreement')
                    @php
                        $stepId = 'stepAgreement'.$step['documentId'];
                        $code = $step['code'];
                        $age = $step['age'];
                    @endphp
                    <x-onboarding.step :id="$stepId" testid="stepAgreement" :title="$step['title']" :mark="$step['mark']" :line="$age === null ? $step['line'] : $age['question']"
                                       :refusal="$step['refusal']" :more="$step['more']"
                                       :target="\App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::STEPS">
                        @if ($age !== null)
                            <div class="d-flex flex-wrap gap-2" data-testid="stepAgreementAge">
                                @foreach (['adult' => '18 or older', 'under18' => 'Under 18'] as $value => $words)
                                    <x-permitted-action :when="$age['permitted']" :label="$words" :testid="'stepAgreementAge'.ucfirst($value)">
                                        <form method="post" action="{{ $age['action'] }}" data-testid="stepAgreementAge{{ ucfirst($value) }}" data-mh-target="{{ \App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::STEPS }}">
                                            @csrf
                                            @method('PUT')
                                            <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::AGE_FORM, $person->etag)" />
                                            <input type="hidden" name="{{ \App\Http\Controllers\Portal\Onboarding\SaveStatedAge::FIELD }}" value="{{ $value }}">
                                            <input type="hidden" name="{{ OnboardingSignatureRequests::AGREEMENT }}" value="{{ $step['documentId'] }}">
                                            <button type="submit" class="btn btn-primary">{{ $words }}</button>
                                        </form>
                                    </x-permitted-action>
                                @endforeach
                            </div>
                        @elseif ($code !== null)
                            <x-permitted-action :when="$step['permitted']" :label="$step['action']" testid="stepAgreementAction">
                                <form method="post" action="{{ $code['action'] }}" data-testid="stepAgreementAction" data-mh-target="{{ \App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::CODE_AND_STEPS }}">
                                    @csrf
                                    <input type="hidden" name="{{ TeachingSignatureRequests::DELIVERY }}" value="code">
                                    <input type="hidden" name="{{ OnboardingSignatureRequests::AGREEMENT }}" value="{{ $step['documentId'] }}">
                                    @if ($code['key'] !== '')
                                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $code['key'] }}">
                                    @endif
                                    <button type="submit" class="btn btn-primary">{{ $step['action'] }}</button>
                                </form>
                            </x-permitted-action>
                        @endif
                    </x-onboarding.step>
                @elseif ($step['type'] === 'identityCheck')
                    <x-onboarding.step id="stepIdentity" testid="stepIdentity" :title="$step['title']" :mark="$step['mark']" :line="$step['line']"
                                       :action="$step['action']" :href="$step['href']" :permitted="$step['permitted']"
                                       :target="\App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::HEAD_AND_STEPS" />
                @elseif ($step['type'] === 'credential')
                    <x-onboarding.step :id="'stepCredential'.ucfirst($step['accepts'])" testid="stepCredential" :title="$step['title']" :mark="$step['mark']" :line="$step['line']"
                                       :target="\App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::STEPS">
                        <div class="d-flex flex-column gap-2">
                            @if ($step['card'] !== null)
                                <x-permitted-action :when="$step['card']['permitted']" :label="$step['card']['action']" testid="stepCredentialCard">
                                    <a @class(['btn', 'btn-primary' => $step['mark'] !== \App\Enums\OnboardingMark::Done, 'btn-outline-secondary' => $step['mark'] === \App\Enums\OnboardingMark::Done]) href="{{ $step['card']['href'] }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::STEPS }}" data-testid="stepCredentialCard">{{ $step['card']['action'] }}</a>
                                </x-permitted-action>
                            @endif
                            @if ($step['scan'] !== null)
                                <x-permitted-action :when="$step['scan']['permitted']" label="Scan badge" testid="scanPanelButton">
                                    <div id="scanPanel" data-mh-scan data-mh-scan-decoder="/assets/vendor/jsqr/jsQR.js?v={{ (int) filemtime(public_path('assets/vendor/jsqr/jsQR.js')) }}" hidden data-testid="stepCredentialScan">
                                        <x-scan-panel id="scan" testid="scanPanel" label="Scan badge" :answer="$step['scan']['answer']" :tone="$step['scan']['tone']">
                                            <video playsinline muted data-mh-scan-video></video>
                                        </x-scan-panel>
                                        <form method="post" action="{{ $step['scan']['action'] }}" id="scanForm" hidden data-mh-target="{{ \App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::STEPS }}">
                                            @csrf
                                            <input type="hidden" name="{{ \App\Services\Events\RosterActions::CREDENTIAL }}" value="">
                                        </form>
                                        <template id="scanNoCamera"><x-icon :name="\App\Enums\ScanTone::Warning->icon()" /> <span class="mh-scan__word visually-hidden">{{ \App\Enums\ScanTone::Warning->word() }}:</span> The camera could not be opened.</template>
                                    </div>
                                </x-permitted-action>
                            @endif
                        </div>
                    </x-onboarding.step>
                @else
                    <x-onboarding.step :id="'stepRequirement'.$loop->index" testid="stepRequirement" :title="$step['title']" :mark="$step['mark']" :line="$step['line']" />
                @endif
            @endforeach
            @foreach ($steps as $key => $step)
                @continue(! str_starts_with($key, 'field:'))
                @if (isset($step['refused']))
                    <li class="list-group-item" data-testid="stepRefused">
                        <x-refusal :refusal="$step['refused']" />
                    </li>
                    @continue
                @endif
                @php($stepId = 'step'.ucfirst(str_replace(':', '', $step['field'])))
                @if ($step['field'] === 'privatePhoto')
                    <x-onboarding.step id="stepPhoto" testid="stepPhoto" :title="$step['title']" :mark="$step['mark']" :line="$step['line']" :refusal="$step['refusal']"
                                       :action="$step['action']" :href="$step['href']" :permitted="$step['permitted']"
                                       :target="\App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::HEAD_AND_STEPS">
                        @if ($step['usePhoto'] !== null)
                            <div class="d-flex flex-wrap gap-2">
                                <x-permitted-action :when="$step['permitted']" label="Use this photo" testid="stepPhotoUse">
                                    <form method="post" action="{{ $step['usePhoto'] }}" data-testid="stepPhotoUse" data-mh-target="{{ \App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::HEAD_AND_STEPS }}">
                                        @csrf
                                        <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::USE_PHOTO_FORM, $person->etag)" />
                                        <button type="submit" class="btn btn-primary">Use this photo</button>
                                    </form>
                                </x-permitted-action>
                                <x-permitted-action :when="$step['permitted']" :label="$step['action']" testid="stepPhotoAction">
                                    <a class="btn btn-outline-secondary" href="{{ $step['href'] }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::HEAD_AND_STEPS }}" data-testid="stepPhotoAction">{{ $step['action'] }}</a>
                                </x-permitted-action>
                            </div>
                        @endif
                    </x-onboarding.step>
                @else
                    <x-onboarding.step :id="$stepId" :testid="$stepId" :title="$step['title']" :mark="$step['mark']" :line="$step['line']" :refusal="$step['refusal']"
                                       :target="\App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::STEPS">
                        <div class="d-flex flex-wrap gap-2">
                            @if ($step['confirm'] !== null)
                                <x-permitted-action :when="$step['permitted']" label="Confirm" :testid="$stepId.'Confirm'">
                                    <form method="post" action="{{ $step['confirm']['action'] }}" data-testid="{{ $stepId }}Confirm" data-mh-target="{{ \App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::STEPS }}">
                                        @csrf
                                        @method('PATCH')
                                        <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::CONFIRM_FORM.substr($key, strlen('field:')), $person->etag)" />
                                        @foreach ($step['confirm']['values'] as $name => $value)
                                            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                                        @endforeach
                                        <button type="submit" class="btn btn-primary">Confirm</button>
                                    </form>
                                </x-permitted-action>
                            @endif
                            <x-permitted-action :when="$step['permitted']" label="Edit" :testid="$stepId.'Edit'">
                                <a @class(['btn', 'btn-outline-secondary' => $step['confirm'] !== null, 'btn-primary' => $step['confirm'] === null]) href="{{ $step['edit'] }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::STEPS }}" data-testid="{{ $stepId }}Edit">Edit</a>
                            </x-permitted-action>
                        </div>
                    </x-onboarding.step>
                @endif
            @endforeach
            @isset($steps['grant'])
                <x-onboarding.step id="stepGrant" testid="stepOrientation" :title="$steps['grant']['title']" :mark="$steps['grant']['mark']" :line="$steps['grant']['line']"
                                   :refusal="$steps['grant']['refusal']" :action="$steps['grant']['action']" :href="$steps['grant']['href']"
                                   :permitted="$steps['grant']['permitted']" :waits-on="$steps['grant']['waitsOn']"
                                   :target="\App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::STEPS" />
            @endisset
        </x-onboarding>
    </div>
</x-layouts.portal>
