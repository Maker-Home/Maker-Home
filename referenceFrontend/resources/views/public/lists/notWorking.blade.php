{{--
    The page a mailing list's link leads to when it does not work
    (App\Http\Controllers\Public\Lists\ShowListLinkNotWorking): the API's own words where it gave them,
    and the way to sign in and choose the lists on the Mailing lists page.
--}}
<x-layouts.public :title="\App\Http\Controllers\Public\Lists\ShowListLinkNotWorking::TITLE" width="reading">
    <x-page-header :title="\App\Http\Controllers\Public\Lists\ShowListLinkNotWorking::TITLE" />
    <x-card title="What you can do" id="listNotWorkingTitle" testid="listLinkNotWorking">
        @if ($faults->pageRefusal() !== null)
            <x-refusal :refusal="$faults->pageRefusal()" />
        @endif
        <p>The link may have expired, or the sign-up it was for may be confirmed already. A member can sign in and choose their lists on the Mailing lists page.</p>
        <x-button variant="primary" :href="route('signIn.start', ['returnTo' => '/portal/lists'])">Sign in</x-button>
    </x-card>
</x-layouts.public>
