{{--
    The visitor's home (App\Http\Controllers\Public\ShowHome): the organization's name, the calendar at
    the page's centre (<x-calendar>), and the card that leads members in, which stands under the month on
    a wide screen and under the calendar on a phone. No operation answers events yet, so the calendar is
    drawn with none and says so. The organization's own sentence under its name waits for a setting that
    can be read publicly, and plans and prices on the members' card wait for a public reading of the
    plans: neither is written here in their place.
--}}
<x-layouts.public title="Home" :site-name="$organizationName">
    <x-page-header :title="$organizationName" data-testid="welcome">
        Classes and events, and the way in for members.
    </x-page-header>
    <x-calendar title="Coming up" :page="url('/').'/'">
        <x-card title="Members" id="membersTitle" testid="membersCard">
            <p>Members sign in to see their membership, their badge and their certifications.</p>
            <a class="btn btn-primary" href="{{ route('signIn.start') }}">Sign in</a>
        </x-card>
    </x-calendar>
</x-layouts.public>
