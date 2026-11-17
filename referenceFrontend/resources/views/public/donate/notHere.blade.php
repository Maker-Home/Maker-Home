{{--
    The page for a donation this browser did not start, or that the server no longer has
    (App\Http\Controllers\Public\Donations\ShowDonation): what is so, and the way back to Donate.
--}}
<x-layouts.public title="Donation" width="reading">
    <x-page-header title="Donation" />
    <x-card title="This donation cannot be found here" id="donationNotHereTitle" testid="donationNotHere">
        <p>A donation is paid in the browser it was started in. If you were sent a receipt, it went through.</p>
        <a class="btn btn-primary" href="{{ route('donate', [], false) }}" data-testid="donationStartAgain">Start again</a>
    </x-card>
</x-layouts.public>
