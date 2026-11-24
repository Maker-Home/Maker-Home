{{--
    The Sign-in card of a person's page (ADM-2, MEM-21): Sign-in email None where the person has no sign-in,
    and whether a second factor is set up, drawn where the API answered them ($person->secondFactorSetUp,
    of their class), or its head alone where it did not and the caller may give a sign-in address ($shown).
    The address a person signs in with is their Email, in the Details card. Its button opens that form in a
    modal: Add sign-in email where the person has none, Change email otherwise, drawn disabled for a caller
    who may not give another person a sign-in address ($mayChangeSignIn). Resetting the
    second factor is an act on the whole person, in the head. The card is the part personSignIn, drawn
    empty and hidden where there is no card, which the form's save and Reset second factor redraw
    (ShowPerson::SIGN_IN, ShowPerson::SECOND_FACTOR), each with the Sign-ins and tokens card after it.
--}}
@php
    $shown = $person->secondFactorSetUp !== null;
    $none = $shown && $person->signInAddress === null;
    $words = $none ? 'Add sign-in email' : 'Change email';
@endphp
@if ($signInShown)
    <section id="personSignIn" data-mh-part class="card" aria-labelledby="signInTitle" data-testid="signIn">
        <div class="card-header">
            <h2 class="card-title" id="signInTitle">Sign-in</h2>
            <div class="card-actions">
                <x-permitted-action operation="changeSignInAddressForPerson" :label="$words" testid="changeSignIn" small><a class="btn btn-outline-primary btn-sm" href="{{ route('admin.people.signInAddress.edit', ['personId' => $person->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\People\ShowPerson::SIGN_IN }}" data-testid="changeSignIn">{{ $words }}</a></x-permitted-action>
            </div>
        </div>
        @if ($shown)
            <div class="card-body">
                <dl class="mb-0">
                    @if ($none)
                        <dt>Sign-in email</dt>
                        <dd data-testid="signsInWith">None</dd>
                    @endif
                    <dt>Second factor</dt>
                    <dd class="mb-0">{{ $person->secondFactorSetUp ? 'Set up' : 'Not set up' }}</dd>
                </dl>
            </div>
        @endif
    </section>
@else
    <div id="personSignIn" data-mh-part hidden></div>
@endif
