{{--
    The page a link that saves a card opens (App\Http\Controllers\Public\SaveLink\ShowSaveLink). It names
    nobody and shows nothing of the account. It says what saving a card agrees to, and one button goes on
    to the payment company's own form. While cards cannot be saved, or no way to save one is set up, it
    says so and draws no button. Where the browser holds no token for the request, it says to open the link
    from the message again.
--}}
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Http\Controllers\Public\SaveLink\ShowSaveLink')
<x-layouts.public :title="ShowSaveLink::TITLE" width="reading">
    <x-page-header :title="ShowSaveLink::TITLE" />
    @if ($faults->refusalFor(ShowSaveLink::FORM) !== null)
        <x-refusal :refusal="$faults->refusalFor(ShowSaveLink::FORM)" />
    @endif
    <x-card title="Save a card" id="saveLinkTitle" testid="saveLink">
        @if (! $hasToken)
            <p class="mb-0" data-testid="saveLinkOpenAgain">This page needs the link from your message. Open that link again.</p>
        @elseif ($stopWords !== null)
            <p class="mb-0" data-testid="saveLinkStopped">{{ $stopWords }}</p>
        @else
            <p data-testid="saveLinkAsks">{{ $organizationName }} asks for a card to charge membership dues to. Nothing is charged now.</p>
            <p data-testid="saveLinkAgrees">By saving a card you agree that {{ $organizationName }} charges it for the dues of the member this link was sent to, and for anything else billed with them, each time they renew, until the card is changed or removed. If the message was not sent to you, save a card only if you mean to pay for that member.</p>
            <form method="post" action="{{ route('saveLink.checkouts', ['methodRequestId' => $methodRequestId], false) }}" autocomplete="off" data-testid="saveLinkForm">
                @csrf
                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                <p class="form-hint">You type the card on the next page, in the payment company's own form.</p>
                <button type="submit" class="btn btn-primary w-100" data-testid="saveLinkSave">Save a card</button>
            </form>
        @endif
    </x-card>
</x-layouts.public>
