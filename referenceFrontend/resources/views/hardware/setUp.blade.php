{{--
    The set-up page (App\Http\Controllers\Hardware\ShowSetUp, docs/design.md HW-4, HW-13): a page of its
    own on the page shell, with no menu, open to anyone. Where $setUpAs is not null this browser already
    keeps a key, and the page says which hardware it is set up as, with a link to the hardware's page, and
    draws no form. Otherwise one field, the set-up code, and Set up. The form leads to another page, so it
    is a page (data-mh-page). A refusal ($faults, of the form $form) is drawn beside the field in the
    server's words, and the field is always drawn empty: the code is a secret and is never put back.
--}}
@use('App\Support\Hardware\PresenceWords')
@php
    $refused = $faults->refusalFor($form);
    $codeFault = $faults->fieldFor($form, 'code');
@endphp
<x-layouts.page :title="PresenceWords::SET_UP_TITLE" width="reading">
    <x-page-header :title="PresenceWords::SET_UP_TITLE" />
    <section class="card" aria-labelledby="hardwareSetUpTitle" data-testid="hardwareSetUp">
        <div class="card-header"><h2 class="card-title" id="hardwareSetUpTitle">{{ PresenceWords::SET_UP_TITLE }}</h2></div>
        <div class="card-body">
            @if ($setUpAs !== null)
                <p data-testid="hardwareAlreadySetUp">{{ PresenceWords::alreadySetUp($setUpAs) }}</p>
                <p class="mb-0"><a href="{{ route('hardware.show') }}" data-testid="hardwarePageLink">{{ PresenceWords::HARDWARE_TITLE }}</a></p>
            @else
                @if ($refused !== null)
                    <x-refusal :refusal="$refused" />
                @endif
                <form method="post" action="{{ route('hardware.setUp.send') }}" novalidate data-mh-page data-testid="hardwareSetUpForm">
                    @csrf
                    <div class="mb-3">
                        <label class="form-label" for="hardwareSetUpCode">{{ PresenceWords::CODE_LABEL }}</label>
                        <input type="text" @class(['form-control', 'font-monospace', 'is-invalid' => $codeFault !== null]) id="hardwareSetUpCode" name="code"
                               value="" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="64" required
                               aria-describedby="hardwareSetUpCodeHint{{ $codeFault !== null ? ' hardwareSetUpCodeError' : '' }}"
                               @if ($codeFault !== null) aria-invalid="true" @endif data-testid="hardwareSetUpCode">
                        <div class="form-hint" id="hardwareSetUpCodeHint">{{ PresenceWords::CODE_HINT }}</div>
                        @if ($codeFault !== null)
                            <div class="invalid-feedback" id="hardwareSetUpCodeError">{{ $codeFault }}</div>
                        @endif
                    </div>
                    <button type="submit" class="btn btn-primary" data-testid="hardwareSetUpSend">{{ PresenceWords::SET_UP }}</button>
                </form>
            @endif
        </div>
    </section>
</x-layouts.page>
