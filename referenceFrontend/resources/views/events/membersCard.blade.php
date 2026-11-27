{{--
    The card beside a visitor's calendar that leads members in, as the approved sketch has it: members
    take classes at the member price, the way to join (App\Http\Controllers\Public\Join\ShowPlans), and
    Sign in. The sentence is the system's own, true of any install. $signInHref is the sign-in page, with
    this page to come back to where it asks one.
--}}
<x-card plain title="Members pay less" id="membersTitle" level="3" testid="membersCard">
    <p>Members take classes at the member price.</p>
    <x-slot:actions>
        <x-button variant="soft" small :href="route('join')" testid="membersJoin">See membership</x-button>
        <x-button variant="soft" small :href="$signInHref" testid="membersSignIn">Sign in</x-button>
    </x-slot:actions>
</x-card>
