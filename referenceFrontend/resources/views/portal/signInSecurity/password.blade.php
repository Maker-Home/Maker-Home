{{--
    The form that changes the person's own password (App\Http\Controllers\Portal\SignInSecurity\ShowPasswordForm):
    the new password with the least and the suggested length the server answered, and the reauthentication the
    change asks, given in the same post (portal.signInSecurity.reauthentication), or, where the post before gave it and
    the change was refused, the sentence that it still counts (portal.signInSecurity.reauthenticated). Where a passkey is one of the ways
    the form is marked for public/assets/passkey.js, which this page alone loads. No field is ever drawn
    with a value.
--}}
@use('App\Http\Controllers\Portal\SignInSecurity\ChangePassword')
@inject('shell', 'App\Support\Portal\PortalShell')
@php
    $form = ChangePassword::FORM;
    $passkey = $reauthentication !== null && $reauthentication->passkeyOptions !== null;
    $lengthHint = 'At least '.$security->minPasswordLength.' characters.'.($security->suggestedPasswordLength !== null ? ' We suggest '.$security->suggestedPasswordLength.' or more.' : '').' Any characters will do.';
@endphp
<x-layouts.portal title="Change your password" width="reading">
    @if ($passkey)
        <x-slot:scripts>
            <script src="{{ $shell->addressOf('assets/passkey.js') }}" defer></script>
        </x-slot:scripts>
    @endif
    <x-page-header title="Change your password" :back="route('portal.security.signIn')" back-label="How you sign in" />
    <x-kept-line :of="\App\Services\Portal\SecurityForms::NEXT" testid="signInNext" />
    <section class="card" aria-labelledby="passwordTitle">
        <div class="card-header"><h2 class="card-title" id="passwordTitle">{{ $security->hasPassword ? 'A new password' : 'Set a password' }}</h2></div>
        <div class="card-body">
            @include('portal.shared.feedback', ['form' => $form])
            <form method="post" action="{{ route('portal.security.password.change') }}" novalidate data-testid="passwordForm"
                  @if ($passkey) data-mh-passkey="get" data-mh-passkey-options="{{ json_encode($reauthentication->passkeyOptions, JSON_UNESCAPED_SLASHES) }}" @endif>
                @csrf
                @include('portal.signInSecurity.secretField', ['field' => ChangePassword::PASSWORD_FIELD, 'label' => 'New password', 'autocomplete' => 'new-password', 'hint' => $lengthHint])
                @if ($reauthentication !== null)
                    @include('portal.signInSecurity.reauthentication', ['button' => 'Change password'])
                @else
                    @include('portal.signInSecurity.reauthenticated', ['button' => 'Change password'])
                @endif
            </form>
            @if ($reauthentication !== null)
                @include('portal.signInSecurity.reauthenticationLink', ['action' => route('portal.security.password.link')])
            @endif
        </div>
    </section>
</x-layouts.portal>
