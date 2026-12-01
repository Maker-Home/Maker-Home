{{--
    The Sign-in card of a person's page (ADM-2, MEM-21): Sign-in email, the address the person signs in with
    where the read gave it, marked Confirmed or Not confirmed where it is also the address their messages go
    to (they set no separate one, App\Support\Admin\PersonEmails), or None where the person has no sign-in, and whether a second factor is set up, drawn where the API answered them ($person->secondFactorSetUp,
    of their class), or its head alone where it did not and the caller may give a sign-in address ($shown).
    The sign-in address is never a field of the page's form, whose email is the address for messages. Its button opens that form in a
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
                <x-permitted-action operation="changeSignInAddressForPerson" :label="$words" testid="changeSignIn" small><x-button small :href="route('admin.people.signInAddress.new', ['personId' => $person->id, ...($fromList ?? [])])" modal :target="\App\Http\Controllers\Admin\People\ShowPerson::SIGN_IN" testid="changeSignIn">{{ $words }}</x-button></x-permitted-action>
            </div>
        </div>
        @if ($shown)
            <div class="card-body">
                <dl class="mb-0">
                    @if ($none)
                        <dt>Sign-in email</dt>
                        <dd data-testid="signsInWith">None</dd>
                    @elseif ($person->signInAddress !== null)
                        <dt>Sign-in email</dt>
                        <dd data-testid="signsInWith">{{ $person->signInAddress }}@if (\App\Support\Admin\PersonEmails::separate($person) === null && $person->email !== null && $person->emailConfirmed === true) <x-status tone="success" data-testid="emailConfirmed">Confirmed</x-status>@elseif (\App\Support\Admin\PersonEmails::separate($person) === null && $person->email !== null && $person->emailConfirmed === false) <x-status tone="warning" data-testid="emailNotConfirmed">Not confirmed</x-status>@endif</dd>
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
