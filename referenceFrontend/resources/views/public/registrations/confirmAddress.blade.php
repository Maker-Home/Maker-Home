{{--
    The page the button in a registration's confirmation opens (App\Http\Controllers\Public\Registrations\ShowConfirmAddress).
    It names nobody. Before the press: what the press does, and one button. After it: that the address is
    confirmed, and what the server answered it gave ($outcome): a sign-in by a link sent to it, the
    registration on the account already there, or the link in the confirmation email; or, where the address
    is no longer the registration's, that the link no longer matches. Where the browser holds
    no token for the registration, it says to open the button in the email again. A refusal of the press
    is drawn above the button in the server's words. Where the address no longer matches, the page's notice
    (<x-notices>) does not say the address is confirmed, which the press flashed whatever the server said.
--}}
@use('App\Http\Controllers\Public\Registrations\ShowConfirmAddress')
@use('App\Http\Controllers\Public\Registrations\ConfirmAddress')
@if ($outcome === ConfirmAddress::NOT_MATCHED)
    <x-notices.from :faults="new \App\Support\Admin\FormFaults($faults->form, $faults->refusal)" />
@endif
<x-layouts.public :title="ShowConfirmAddress::TITLE" width="reading" :site-name="$organizationName">
    <x-page-header :title="ShowConfirmAddress::TITLE" />
    <x-card :title="$confirmed && $outcome !== ConfirmAddress::NOT_MATCHED ? ConfirmAddress::DONE : 'Is this your email address?'" id="confirmAddressTitle" testid="confirmAddress">
        @if ($confirmed && $outcome === ConfirmAddress::NOT_MATCHED)
            <p class="mb-0" data-testid="confirmAddressNotMatched">This link no longer matches the registration.</p>
        @elseif ($confirmed && $outcome === 'linked')
            <p data-testid="confirmAddressGave">This registration is now on the account you already had. Details typed with it were not copied to your account. To add them, or a child registered with you, ask an admin. If the class asks you to sign an agreement, sign it after you sign in.</p>
            <a class="btn btn-primary" href="{{ route('signIn.start', ['returnTo' => '/portal/registrations'], false) }}" data-testid="confirmAddressSignIn">Sign in</a>
        @elseif ($confirmed && $outcome === 'notLinked')
            <p class="mb-0" data-testid="confirmAddressGave">To change or cancel this registration, use the link in your confirmation email.</p>
        @elseif ($confirmed)
            <p data-testid="confirmAddressGave">You can now sign in with a link sent to this address.</p>
            <a class="btn btn-primary" href="{{ route('signIn.start', ['returnTo' => '/portal/registrations'], false) }}#withLinkTitle" data-testid="confirmAddressSignIn">Send me a sign-in link</a>
        @elseif (! $held)
            <p data-testid="confirmAddressOpenAgain">This page needs the button from your confirmation email. Press that button again.</p>
        @else
            @if ($faults->refusalFor(ShowConfirmAddress::FORM) !== null)
                <x-refusal :refusal="$faults->refusalFor(ShowConfirmAddress::FORM)" />
            @endif
            <p data-testid="confirmAddressWhat">Press the button to show that this email address is yours. If you did not register for a class, do nothing: someone typed your address by mistake.</p>
            <form method="post" action="{{ route('registrationLinks.confirmAddress', ['eventRegistrationId' => $eventRegistrationId]) }}" data-testid="confirmAddressForm" data-mh-page>
                @csrf
                <button type="submit" class="btn btn-primary w-100" data-testid="confirmAddressButton">Confirm my email address</button>
            </form>
        @endif
    </x-card>
</x-layouts.public>
