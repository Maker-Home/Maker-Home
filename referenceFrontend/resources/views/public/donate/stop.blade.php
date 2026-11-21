{{--
    The page a donation's stop link opens (App\Http\Controllers\Public\Links\ShowStopDonationLink): the
    donation's item, its amount and its next charge day, as the server answers them to the link, and one
    button, Stop donation, behind the kit's confirm, which carries the donation's version tag as it was read
    (App\Support\Admin\RecordTags). Once stopped it says so. Where the browser holds no
    token for it, it says to open the link from the receipt again, or to sign in. The page is the stop
    link's one act, and stopping ends a monthly charge: its confirm is a page of its own (`page`), and the
    page is drawn again as stopped.
--}}
@use('App\Http\Controllers\Public\Links\ShowStopDonationLink')
@use('App\Support\Admin\MembershipWords')
<x-layouts.public :title="ShowStopDonationLink::TITLE" width="reading">
    <x-page-header :title="ShowStopDonationLink::TITLE" />
    @if ($faults->refusalFor(ShowStopDonationLink::FORM) !== null)
        <x-refusal :refusal="$faults->refusalFor(ShowStopDonationLink::FORM)" />
    @endif
    @if ($stopped)
        <div class="alert alert-success" role="status" data-testid="stopDonationDone">{{ ShowStopDonationLink::STOPPED }}</div>
    @elseif ($donation === null)
        <x-card title="Donation" id="stopDonationTitle" testid="stopDonation">
            <p data-testid="stopDonationOpenAgain">This page needs the link from your receipt. Open that link again, or sign in and stop it in the Store.</p>
            <a class="btn btn-primary" href="{{ route('signIn.start', ['returnTo' => '/portal/store']) }}">Sign in</a>
        </x-card>
    @else
        <x-card title="Donation" id="stopDonationTitle" testid="stopDonation">
            <dl class="mb-3">
                <dt>Item</dt>
                <dd data-testid="stopDonationItem">{{ $donation->item->name }}</dd>
                <dt>Amount</dt>
                <dd data-testid="stopDonationAmount">{{ MembershipWords::money($donation->amount) }}</dd>
                <dt>Next charge</dt>
                <dd class="mb-0" data-testid="stopDonationNext">{{ MembershipWords::day($donation->nextDueOn) }}</dd>
            </dl>
            <x-confirm-action id="stopDonationConfirm" testid="stopDonationConfirm" label="Stop donation" :title="'Stop '.$donation->item->name.'?'" confirm="Stop donation" method="put"
                              :action="route('donate.stop.end', ['recurringItemId' => $donation->id], false)" keep-label="Keep donation" page
                              :etag="\App\Support\Admin\RecordTags::forForm(request(), ShowStopDonationLink::FORM, $donation->etag)">
                <p class="mb-0">You will not be charged for it again.</p>
            </x-confirm-action>
        </x-card>
    @endif
</x-layouts.public>
