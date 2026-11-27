{{--
    An API refusal as a page shows it: the person's sentence, and under it what is wrong with each field
    the refusal names (App\Support\Api\ShownRefusal), leaving out a field's words that only repeat the
    sentence. For a missing permission, one line names the
    permission the API says was missing and that a system admin can give a role that holds it (PRM-8,
    R238). The developer's message is never here. Every value came from the API, so each is escaped.

    A refusal because the role's powers have lapsed (`secondFactorNeeded`, docs/design.md SEC-21) on a
    page draws the dialog that asks the second factor again over the page, and leads to it
    (App\Services\Admin\Reauthentications::wayOn()). Straight after that dialog, or for a form's refusal, it
    offers instead to sign out and in again, and the way to the portal's security pages, where a second
    factor is set up.

    A refusal because the server no longer knows the browser's sign-in (`signInNeeded`) offers one button
    that ends the frontend's sign-in and goes to the sign-in form, coming back to this page by its path
    (App\Http\Controllers\SignIn\SignOut::RETURN_TO), never by an address that holds a link's secret.

    `notice` marks a refusal of a form that has no place beside its control, drawn at the page's top, as
    a notice (data-mh-notice): where a press redraws the page's parts in place (public/assets/parts.js),
    its sentence is said in the shell's place for notices and stays until it is closed. A refusal that
    names no form is the page's notice's (<x-notices>), never drawn this way. A refusal drawn is noted
    (App\Support\Kit\PageNotices::drew()), so the page's notice does not say the same refusal again.
--}}
@props(['refusal', 'notice' => false])
@php
    $lapsed = $refusal->code === \App\ApiClient\RefusalCode::SecondFactorNeeded->value;
    $wayOn = $lapsed ? app(\App\Services\Admin\Reauthentications::class)->wayOn($refusal, request()) : null;
    $signInNeeded = $refusal->code === \App\ApiClient\RefusalCode::SignInNeeded->value;
    $comeBackTo = $signInNeeded && request()->isMethod('GET') && ! \App\Support\SecretFields::inAddress(request()) ? request()->getPathInfo() : null;
    app(\App\Support\Kit\PageNotices::class)->drew($refusal);
@endphp
<div class="alert alert-danger" role="alert" data-testid="refusal" data-code="{{ $refusal->code }}"@if ($notice) data-mh-notice @endif>
    <div class="d-flex">
        <div class="me-2">
            <x-icon name="alert-circle" />
        </div>
        <div>
            <h2 class="alert-title h4">{{ $refusal->message }}</h2>
            @if ($refusal->permission !== null)
                <p class="mb-0" data-testid="refusalPermission">The permission missing is <code>{{ $refusal->permission }}</code>. A system admin can give you a role that has it.</p>
            @endif
            @php($fieldMessages = array_filter($refusal->fields, static fn (string $fieldMessage): bool => $fieldMessage !== $refusal->message))
            @if ($fieldMessages !== [])
                <ul class="mb-0">
                    @foreach ($fieldMessages as $fieldMessage)
                        <li>{{ $fieldMessage }}</li>
                    @endforeach
                </ul>
            @endif
            @if ($signInNeeded)
                <div class="btn-list mt-3" data-testid="signInAgainWay">
                    <form method="post" action="{{ route('signOut', [], false) }}" data-mh-sign-out>
                        @csrf
                        @if ($comeBackTo !== null)
                            <input type="hidden" name="{{ \App\Http\Controllers\SignIn\SignOut::RETURN_TO }}" value="{{ $comeBackTo }}">
                        @endif
                        <button type="submit" class="btn btn-primary">Sign in again</button>
                    </form>
                </div>
            @endif
            @if ($lapsed)
                <div class="btn-list mt-3" data-testid="secondFactorWay">
                    @if ($wayOn !== null)
                        <a class="btn btn-primary" href="{{ $wayOn }}" data-testid="secondFactorAgain">Verify</a>
                    @else
                        <p class="w-100 mb-2">Sign out and sign in again to restore your admin access.</p>
                        <form method="post" action="{{ route('signOut') }}" data-mh-sign-out>
                            @csrf
                            <button type="submit" class="btn btn-primary">Sign out</button>
                        </form>
                    @endif
                    <a class="btn btn-secondary" href="{{ route('signIn.security') }}">Sign-in and security</a>
                </div>
            @endif
        </div>
    </div>
</div>
