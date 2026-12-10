{{--
    The page a visitor is shown where a page for members is opened (App\Http\Controllers\Public\MembersOnly):
    "For members", the sentence $line that says whose members it is for, then the two sides of the
    registration panel as at an event (public/events/membersPanel.blade.php): on the left the side that
    offers joining (public/events/joinSide.blade.php, $join), on the right the member's side with the
    frontend's own sign-in, which comes back to $here, the address that was opened. Nothing of the thing
    opened is drawn.
--}}
@use('App\Http\Controllers\Public\MembersOnly')
<x-layouts.public :title="MembersOnly::TITLE" :site-name="$organizationName" :sign-in-return-to="$here">
    <x-page-header :title="MembersOnly::TITLE"><span data-testid="membersOnlyLine">{{ $line }}</span></x-page-header>
    <x-feature::events.register id="membersOnlyRegister" label="Become a member or sign in" testid="membersOnlyRegister" :signed-in="false">
        <x-slot:nonmember>
            @include('public.events.joinSide')
        </x-slot:nonmember>
        <x-slot:member>
            <x-feature::events.register.side id="membersOnlyMemberTitle" title="I am a member" level="2">
                <x-feature::events.register.sign-in id="membersOnlySignIn" :return-to="$here" level="3" />
            </x-feature::events.register.side>
        </x-slot:member>
    </x-feature::events.register>
</x-layouts.public>
