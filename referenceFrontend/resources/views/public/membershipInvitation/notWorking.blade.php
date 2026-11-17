{{--
    The page an invitation to take a place on a plan leads to when its link does not work
    (App\Http\Controllers\Public\MembershipInvitation\ShowMembershipInvitationNotWorking): what to do, whatever the
    cause.
--}}
<x-layouts.public :title="\App\Http\Controllers\Public\MembershipInvitation\ShowMembershipInvitationNotWorking::TITLE" width="reading">
    <x-page-header :title="\App\Http\Controllers\Public\MembershipInvitation\ShowMembershipInvitationNotWorking::TITLE" />
    <x-card title="What you can do" id="membershipInvitationNotWorkingTitle" testid="membershipInvitationNotWorking">
        <p class="mb-0">This invitation was answered or canceled, or it has run out. If you still want the place, ask the person who invited you to send it again.</p>
    </x-card>
</x-layouts.public>
