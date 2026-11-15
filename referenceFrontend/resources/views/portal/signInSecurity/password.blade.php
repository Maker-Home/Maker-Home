{{--
    The form that changes the person's own password (App\Http\Controllers\Portal\SignInSecurity\ShowPasswordForm):
    the new password with the least and the suggested length the server answered, and the fresh proof the
    change asks, given in the same post (portal.signInSecurity.proof), or, where the post before gave it and
    the change was refused, the sentence that it still counts (portal.signInSecurity.proofGiven). Where a passkey is one of the ways
    the form is marked for public/assets/passkey.js, which this page alone loads. No field is ever drawn
    with a value.
--}}
@use('App\Http\Controllers\Portal\SignInSecurity\ChangePassword')
@inject('shell', 'App\Support\Portal\PortalShell')
@php
    $form = ChangePassword::FORM;
    $passkey = $proof !== null && $proof->passkeyOptions !== null;
    $lengthHint = 'At least '.$security->leastPasswordLength.' characters.'.($security->suggestedPasswordLength !== null ? ' We suggest '.$security->suggestedPasswordLength.' or more.' : '').' Any characters will do.';
@endphp
<x-layouts.portal title="Change your password">
    @if ($passkey)
        <x-slot:scripts>
            <script src="{{ $shell->addressOf('assets/passkey.js') }}" defer></script>
        </x-slot:scripts>
    @endif
    <div class="page-header d-print-none">
        <h1 class="page-title">Change your password</h1>
    </div>
    <div class="row row-cards">
        <div class="col-12 col-lg-8">
            <section class="card" aria-labelledby="passwordTitle">
                <div class="card-header"><h2 class="card-title" id="passwordTitle">{{ $security->hasPassword ? 'A new password' : 'Set a password' }}</h2></div>
                <div class="card-body">
                    @include('portal.shared.feedback', ['form' => $form])
                    @if ($proof !== null)
                        <p data-testid="proof-action">{{ $proof->action }}</p>
                    @endif
                    <form method="post" action="{{ route('portal.security.password.change') }}" novalidate data-testid="passwordForm"
                          @if ($passkey) data-mh-passkey="get" data-mh-passkey-options="{{ json_encode($proof->passkeyOptions, JSON_UNESCAPED_SLASHES) }}" @endif>
                        @csrf
                        @include('portal.signInSecurity.secretField', ['field' => ChangePassword::PASSWORD_FIELD, 'label' => 'New password', 'autocomplete' => 'new-password', 'hint' => $lengthHint])
                        @if ($proof !== null)
                            @include('portal.signInSecurity.proof', ['button' => 'Change password'])
                        @else
                            @include('portal.signInSecurity.proofGiven', ['button' => 'Change password'])
                        @endif
                    </form>
                    @if ($proof !== null)
                        @include('portal.signInSecurity.proofLink', ['action' => route('portal.security.password.link')])
                    @endif
                </div>
                <div class="card-footer">
                    <a href="{{ route('portal.security.signIn') }}">Back to how you sign in</a>
                </div>
            </section>
        </div>
    </div>
</x-layouts.portal>
