{{--
    The form that asks to change the address the person signs in with
    (App\Http\Controllers\Portal\SignInSecurity\ShowSignInAddressForm): the new address and the fresh proof
    the change asks, given in the same post (portal.signInSecurity.proof). While a change waits for the undo
    of the last one, the page says until when and draws no form. After a refusal only the address typed is
    put back.
--}}
@use('App\Http\Controllers\Portal\SignInSecurity\ChangeSignInAddress')
@inject('shell', 'App\Support\Portal\PortalShell')
@php
    $form = ChangeSignInAddress::FORM;
    $passkey = $proof !== null && $proof->passkeyOptions !== null;
    $addressFault = $faults->fieldFor($form, ChangeSignInAddress::ADDRESS_FIELD);
    $entered = $faults->form === $form ? old(ChangeSignInAddress::ADDRESS_FIELD, '') : '';
    $entered = is_string($entered) ? $entered : '';
@endphp
<x-layouts.portal title="Change your sign-in address">
    @if ($passkey)
        <x-slot:scripts>
            <script src="{{ $shell->addressOf('assets/passkey.js') }}" defer></script>
        </x-slot:scripts>
    @endif
    <div class="page-header d-print-none">
        <h1 class="page-title">Change your sign-in address</h1>
    </div>
    <div class="row row-cards">
        <div class="col-12 col-lg-8">
            <section class="card" aria-labelledby="addressTitle">
                <div class="card-header"><h2 class="card-title" id="addressTitle">A new sign-in address</h2></div>
                <div class="card-body">
                    @include('portal.shared.feedback', ['form' => $form])
                    <p>
                        @if ($security->signInAddress !== null)
                            You sign in with {{ $security->signInAddress }}.
                        @else
                            You have no sign-in address.
                        @endif
                        A link is sent to the new address, and the change is made once it is opened there.
                    </p>
                    @if ($security->signInAddressChangeWaitsUntil !== null)
                        <div class="alert alert-info" role="status" data-testid="undoPending">
                            Your last change of sign-in address can still be undone from the link sent to the address you had before. You can change it again after <x-moment :at="$security->signInAddressChangeWaitsUntil" />.
                        </div>
                    @else
                        @if ($proof !== null)
                            <p data-testid="proof-action">{{ $proof->action }}</p>
                        @endif
                        <form method="post" action="{{ route('portal.security.signInAddress.change') }}" novalidate data-testid="signInAddressForm"
                              @if ($passkey) data-mh-passkey="get" data-mh-passkey-options="{{ json_encode($proof->passkeyOptions, JSON_UNESCAPED_SLASHES) }}" @endif>
                            @csrf
                            <div class="mb-3">
                                <label class="form-label" for="{{ $form }}-address">New email address</label>
                                <input type="email" @class(['form-control', 'is-invalid' => $addressFault !== null]) id="{{ $form }}-address" name="{{ ChangeSignInAddress::ADDRESS_FIELD }}"
                                       value="{{ $entered }}" autocomplete="email" maxlength="254"
                                       @if ($addressFault !== null) aria-invalid="true" aria-describedby="{{ $form }}-address-error" @endif>
                                @if ($addressFault !== null)
                                    <div class="invalid-feedback" id="{{ $form }}-address-error">{{ $addressFault }}</div>
                                @endif
                            </div>
                            @if ($proof !== null)
                                @include('portal.signInSecurity.proof', ['button' => 'Change address'])
                            @else
                                @include('portal.signInSecurity.proofGiven', ['button' => 'Change address'])
                            @endif
                        </form>
                        @if ($proof !== null)
                            @include('portal.signInSecurity.proofLink', ['action' => route('portal.security.signInAddress.link')])
                        @endif
                    @endif
                </div>
                <div class="card-footer">
                    <a href="{{ route('portal.security.signIn') }}">Back to how you sign in</a>
                </div>
            </section>
        </div>
    </div>
</x-layouts.portal>
