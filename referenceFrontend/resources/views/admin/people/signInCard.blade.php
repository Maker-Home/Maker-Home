{{--
    The Sign-in card of a person's page (ADM-2, MEM-21): the email address the person signs in with, or
    None, and whether a second factor is set up, drawn where the API answered them ($person->secondFactorSetUp,
    of their class), or its head alone where it did not and the caller may give a sign-in address ($shown).
    Its button opens that form in a modal: Add sign-in email where the person has none, Change sign-in
    email otherwise, drawn disabled for a caller who may not give another person a sign-in address
    ($mayChangeSignIn). Resetting the
    second factor is an act on the whole person, in the head.
--}}
@php
    $shown = $person->secondFactorSetUp !== null;
    $words = $shown && $person->signInAddress === null ? 'Add sign-in email' : 'Change sign-in email';
@endphp
@if ($signInShown)
    <section class="card" aria-labelledby="signInTitle" data-testid="signIn">
        <div class="card-header">
            <h2 class="card-title" id="signInTitle">Sign-in</h2>
            <div class="card-actions">
                <x-permitted-action :when="$mayChangeSignIn" :label="$words" testid="changeSignIn" small><a class="btn btn-outline-primary btn-sm" href="{{ route('admin.people.signInAddress.edit', ['personId' => $person->id]) }}" data-mh-modal data-testid="changeSignIn">{{ $words }}</a></x-permitted-action>
            </div>
        </div>
        @if ($shown)
            <div class="card-body">
                <dl class="mb-0">
                    <dt>Sign-in email</dt>
                    <dd data-testid="signsInWith">{{ $person->signInAddress ?? 'None' }}</dd>
                    <dt>Second factor</dt>
                    <dd class="mb-0">{{ $person->secondFactorSetUp ? 'Set up' : 'Not set up' }}</dd>
                </dl>
            </div>
        @endif
    </section>
@endif
