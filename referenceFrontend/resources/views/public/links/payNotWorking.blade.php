{{--
    The page a pay link leads to when it does not work (App\Http\Controllers\Public\Links\ShowPayLinkNotWorking):
    the API's own words where it gave them, and the way to sign in and pay on the Payments page.
--}}
<x-layouts.public :title="\App\Http\Controllers\Public\Links\ShowPayLinkNotWorking::TITLE" width="reading">
    <x-page-header :title="\App\Http\Controllers\Public\Links\ShowPayLinkNotWorking::TITLE" />
    <x-card title="What you can do" id="payNotWorkingTitle" testid="payLinkNotWorking">
        @if ($faults->pageRefusal() !== null)
            <x-refusal :refusal="$faults->pageRefusal()" />
        @endif
        <p>The link may have run out, or what it was for may be paid already. Sign in to see what you owe and pay it on your Payments page.</p>
        <a class="btn btn-primary" href="{{ route('signIn.start', ['returnTo' => '/portal/payments']) }}">Sign in</a>
    </x-card>
</x-layouts.public>
