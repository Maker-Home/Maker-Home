{{--
    The page a link that saves a card leads to when it does not work
    (App\Http\Controllers\Public\SaveLink\ShowSaveLinkNotWorking): what to do, whatever the cause, and the
    way to sign in and save a card on the Payments page.
--}}
<x-layouts.public :title="\App\Http\Controllers\Public\SaveLink\ShowSaveLinkNotWorking::TITLE" width="reading">
    <x-page-header :title="\App\Http\Controllers\Public\SaveLink\ShowSaveLinkNotWorking::TITLE" />
    <x-card title="What you can do" id="saveLinkNotWorkingTitle" testid="saveLinkNotWorking">
        <p>This link no longer works. If you have already saved a card, there is nothing more to do. If not, sign in and save one on your Payments page, or ask an admin for a new link.</p>
        <a class="btn btn-primary" href="{{ route('signIn.start', ['returnTo' => '/portal/payments']) }}" data-testid="saveLinkSignIn">Sign in</a>
    </x-card>
</x-layouts.public>
