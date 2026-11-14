{{--
    An API refusal as a page shows it: the person's sentence, and under it what is wrong with each field
    the refusal names (App\Support\Api\ShownRefusal). For a missing permission, one line names the
    permission the API says was missing and that a system admin can give a role that holds it (PRM-8,
    R238). The developer's message is never here. Every value came from the API, so each is escaped.

    A refusal because the role's powers have lapsed (`secondFactorNeeded`, docs/design.md SEC-21) on a
    page draws the dialog that asks the second factor again over the page, and leads to it
    (App\Services\Admin\FreshProofs::wayOn()). Straight after that dialog, or for a form's refusal, it
    offers instead to sign out and in again, and the way to the portal's security pages, where a second
    factor is set up.
--}}
@props(['refusal'])
@php
    $lapsed = $refusal->code === \App\ApiClient\RefusalCode::SecondFactorNeeded->value;
    $wayOn = $lapsed ? app(\App\Services\Admin\FreshProofs::class)->wayOn($refusal, request()) : null;
@endphp
<div class="alert alert-danger" role="alert" data-testid="refusal" data-code="{{ $refusal->code }}">
    <div class="d-flex">
        <div class="me-2">
            <x-icon name="alert-circle" />
        </div>
        <div>
            <h2 class="alert-title h4">{{ $refusal->message }}</h2>
            @if ($refusal->permission !== null)
                <p class="mb-0" data-testid="refusalPermission">The permission missing is <code>{{ $refusal->permission }}</code>. A system admin can give you a role that holds it.</p>
            @endif
            @if ($refusal->fields !== [])
                <ul class="mb-0">
                    @foreach ($refusal->fields as $fieldName => $fieldMessage)
                        <li>{{ $fieldMessage }}</li>
                    @endforeach
                </ul>
            @endif
            @if ($lapsed)
                <div class="btn-list mt-3" data-testid="secondFactorWay">
                    @if ($wayOn !== null)
                        <a class="btn btn-primary" href="{{ $wayOn }}" data-testid="secondFactorAgain">Give your second factor</a>
                    @else
                        <p class="w-100 mb-2">Sign out and sign in again to bring your role's powers back.</p>
                        <form method="post" action="{{ route('signOut') }}">
                            @csrf
                            <button type="submit" class="btn btn-primary">Sign out</button>
                        </form>
                    @endif
                    <a class="btn btn-secondary" href="{{ route('signIn.security', ['returnTo' => request()->getRequestUri()]) }}">Sign-in and security</a>
                </div>
            @endif
        </div>
    </div>
</div>
