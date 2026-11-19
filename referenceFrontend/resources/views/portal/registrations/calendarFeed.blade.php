{{--
    The card "Your calendar" on the person's registrations page (App\Http\Controllers\Portal\Registrations\
    MakeCalendarFeedAddress, EVT-14, API-23): a plain card with the soft button that makes the secret
    address of the person's own calendar feed, behind the one dialog that confirms it is them (D200). On
    the page that answers that press, and on no other, $madeAddress holds the address: the card draws it
    in a field to select, with Copy, which assets/copy.js shows and works (with script off it is not
    drawn), and says it is shown once. A refusal of the press is drawn in the card, in the server's words.
    Its answer shows a secret once, so the press is a page of its own (data-mh-page).
--}}
@use('App\Http\Controllers\Portal\Registrations\MakeCalendarFeedAddress')
@php
    $refusal = $faults->refusalFor(MakeCalendarFeedAddress::FORM);
@endphp
<x-card plain title="Your calendar" id="calendarFeedTitle" testid="calendarFeed" class="mt-3">
    @if ($madeAddress !== null)
        <div data-testid="calendarFeedShownOnce">
            <label class="form-label" for="calendarFeedAddress">Your calendar address</label>
            <div class="input-group mb-2">
                <input type="text" class="form-control font-monospace" id="calendarFeedAddress" value="{{ $madeAddress->address }}" readonly autocomplete="off" spellcheck="false">
                <button type="button" class="btn" data-mh-copy="calendarFeedAddress" hidden>Copy</button>
            </div>
            <p class="mb-0">This address is shown once. A new one stops the old one.</p>
        </div>
    @elseif ($refusal !== null)
        <div data-testid="calendarFeedRefused"><x-refusal :refusal="$refusal" /></div>
    @endif
    @if ($madeAddress === null)
        <x-slot:actions>
            <form method="post" action="{{ route('portal.registrations.makeCalendarFeedAddress') }}" novalidate data-testid="makeCalendarFeedAddressForm" aria-labelledby="calendarFeedTitle" data-mh-page>
                @csrf
                <button type="submit" class="btn mh-btn--soft">Get my calendar address</button>
            </form>
        </x-slot:actions>
    @endif
</x-card>
@if ($madeAddress !== null)
    <script src="/assets/copy.js?v={{ (int) filemtime(public_path('assets/copy.js')) }}" defer></script>
@endif
