{{--
    The page the button in a registration's confirmation opens (App\Http\Controllers\Public\Registrations\ShowConfirmAddress).
    It names nobody. Before the press: what the press does, and one button. After it: that the address is
    confirmed, and what that gave, with the way to sign in by a link sent to it. Where the browser holds
    no token for the registration, it says to open the button in the email again. A refusal of the press
    is drawn above the button in the server's words.
--}}
@use('App\Http\Controllers\Public\Registrations\ShowConfirmAddress')
@use('App\Http\Controllers\Public\Registrations\ConfirmAddress')
<x-layouts.public :title="ShowConfirmAddress::TITLE" width="reading" :site-name="$organizationName">
    <x-page-header :title="ShowConfirmAddress::TITLE" />
    <x-card :title="$confirmed ? ConfirmAddress::DONE : 'Is this your email address?'" id="confirmAddressTitle" testid="confirmAddress">
        @if ($confirmed)
            <p data-testid="confirmAddressGave">You can now sign in with a link sent to that address, and see your registrations there. If you already had an account with this address, your registration is now on it.</p>
            <a class="btn btn-primary" href="{{ route('signIn.start', ['returnTo' => '/portal/registrations'], false) }}#withLinkTitle" data-testid="confirmAddressSignIn">Send me a sign-in link</a>
        @elseif (! $held)
            <p data-testid="confirmAddressOpenAgain">This page needs the button from your confirmation email. Press that button again.</p>
        @else
            @if ($faults->refusalFor(ShowConfirmAddress::FORM) !== null)
                <x-refusal :refusal="$faults->refusalFor(ShowConfirmAddress::FORM)" />
            @endif
            <p data-testid="confirmAddressWhat">Press the button to confirm that the address your confirmation was sent to is yours. You can then sign in with a link sent to it. If you already have an account with that address, your registration joins it.</p>
            <form method="post" action="{{ route('registrationLinks.confirmAddress', ['eventRegistrationId' => $eventRegistrationId]) }}" data-testid="confirmAddressForm">
                @csrf
                <button type="submit" class="btn btn-primary w-100" data-testid="confirmAddressButton">Confirm my email address</button>
            </form>
        @endif
    </x-card>
</x-layouts.public>
