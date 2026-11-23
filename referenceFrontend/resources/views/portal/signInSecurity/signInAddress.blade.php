{{--
    The form that asks to change the address the person signs in with
    (App\Http\Controllers\Portal\SignInSecurity\ShowSignInAddressForm): the new address and the reauthentication
    the change asks, given in the same post (portal.signInSecurity.reauthentication), or, where the post before gave it
    and the change was refused, the sentence that it still counts (portal.signInSecurity.reauthenticated). While a change waits for the undo
    of the last one, the page says until when and draws no form. After a refusal only the address typed is
    put back. Opened from the profile ($fromProfile), its way back is the profile, and the form carries that
    on, so the sentence that the link was sent is said there.
--}}
@use('App\Http\Controllers\Portal\SignInSecurity\ChangeSignInAddress')
@inject('shell', 'App\Support\Portal\PortalShell')
@php
    $form = ChangeSignInAddress::FORM;
    $passkey = $reauthentication !== null && $reauthentication->passkeyOptions !== null;
    $addressFault = $faults->fieldFor($form, ChangeSignInAddress::ADDRESS_FIELD);
    $entered = $faults->form === $form ? old(ChangeSignInAddress::ADDRESS_FIELD, '') : '';
    $entered = is_string($entered) ? $entered : '';
@endphp
<x-layouts.portal :title="\App\Http\Controllers\Portal\SignInSecurity\ShowSignInAddressForm::TITLE" width="reading">
    @if ($passkey)
        <x-slot:scripts>
            <script src="{{ $shell->addressOf('assets/passkey.js') }}" defer></script>
        </x-slot:scripts>
    @endif
    @if ($fromProfile)
        <x-page-header :title="\App\Http\Controllers\Portal\SignInSecurity\ShowSignInAddressForm::TITLE" :back="route('portal.profile')" back-label="Profile" />
    @else
        <x-page-header :title="\App\Http\Controllers\Portal\SignInSecurity\ShowSignInAddressForm::TITLE" :back="route('portal.security.signIn')" back-label="How you sign in" />
    @endif
    <section class="card" aria-labelledby="addressTitle">
        <div class="card-header"><h2 class="card-title" id="addressTitle">A new email</h2></div>
        <div class="card-body">
            @include('portal.shared.feedback', ['form' => $form])
            <p>
                @if ($security->signInAddress !== null)
                    You sign in with {{ $security->signInAddress }}.
                @else
                    You have no email to sign in with.
                @endif
                We send a link to the new address. Your email changes once you open that link.
            </p>
            @if ($security->signInAddressChangeWaitsUntil !== null)
                <div class="alert alert-info" role="status" data-testid="undoPending">
                    You changed your email a short while ago. That change can still be undone from the link we sent to your old address. You can change it again after <x-moment :at="$security->signInAddressChangeWaitsUntil" />.
                </div>
            @else
                <form method="post" action="{{ route('portal.security.signInAddress.change') }}" novalidate data-testid="signInAddressForm"
                      @if ($passkey) data-mh-passkey="get" data-mh-passkey-options="{{ json_encode($reauthentication->passkeyOptions, JSON_UNESCAPED_SLASHES) }}" @endif>
                    @csrf
                    @if ($fromProfile)
                        <input type="hidden" name="{{ ChangeSignInAddress::FROM_FIELD }}" value="{{ ChangeSignInAddress::FROM_PROFILE }}">
                    @endif
                    <div class="mb-3">
                        <label class="form-label" for="{{ $form }}-address">New email address</label>
                        <input type="email" @class(['form-control', 'is-invalid' => $addressFault !== null]) id="{{ $form }}-address" name="{{ ChangeSignInAddress::ADDRESS_FIELD }}"
                               value="{{ $entered }}" autocomplete="email" maxlength="254"
                               @if ($addressFault !== null) aria-invalid="true" aria-describedby="{{ $form }}-address-error" @endif>
                        @if ($addressFault !== null)
                            <div class="invalid-feedback" id="{{ $form }}-address-error">{{ $addressFault }}</div>
                        @endif
                    </div>
                    @if ($reauthentication !== null)
                        @include('portal.signInSecurity.reauthentication', ['button' => 'Change email'])
                    @else
                        @include('portal.signInSecurity.reauthenticated', ['button' => 'Change email'])
                    @endif
                </form>
                @if ($reauthentication !== null)
                    @include('portal.signInSecurity.reauthenticationLink', ['action' => route('portal.security.signInAddress.link')])
                @endif
            @endif
        </div>
    </section>
</x-layouts.portal>
