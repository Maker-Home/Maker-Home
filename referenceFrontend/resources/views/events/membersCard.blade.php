{{--
    The card beside a visitor's calendar that leads members in, as the approved sketch has it: members
    take classes at the member price, the way to join (App\Http\Controllers\Public\Join\ShowPlans), and
    Sign in. The sentence is the system's own, true of any install. $signInHref is the sign-in page, with
    this page to come back to where it asks one.
--}}
<x-card plain title="Members pay less" id="membersTitle" level="3" testid="membersCard">
    <p>Members take classes at the member price.</p>
    <x-slot:actions>
        <a class="btn btn-sm mh-btn--soft" href="{{ route('join') }}" data-testid="membersJoin">See membership</a>
        <a class="btn btn-sm mh-btn--soft" href="{{ $signInHref }}" data-testid="membersSignIn">Sign in</a>
    </x-slot:actions>
</x-card>
