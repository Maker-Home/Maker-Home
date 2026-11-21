{{--
    The "are you sure" box that ends a membership early (App\Http\Controllers\Admin\Memberships\EndMembership,
    MEM-9, MEM-11), holding the reason and the last day, which asks for a recent reauthentication when it
    is sent; after a refusal it is drawn open with the API's words and what was typed. Drawn once on the
    membership's page: in its header, or beside a hold on renewal ($besideHold). Confirm acts in place and
    redraws the membership's page, the part it is drawn in first (ShowMembership::FROM_HEAD,
    ShowMembership::FROM_STATE); its question and fields are admin.memberships.endFields. It carries the membership's version tag as
    the page read it (App\Support\Admin\RecordTags).
--}}
@if ($besideHold)
    <x-confirm-action id="endMembership" testid="endForm" label="End membership" title="End this membership?" confirm="End membership"
                      :action="route('admin.memberships.end', ['membershipId' => $membership->id])" :open="$faults->refusalFor(\App\Http\Controllers\Admin\Memberships\EndMembership::FORM) !== null"
                      :target="\App\Http\Controllers\Admin\Memberships\ShowMembership::FROM_STATE"
                      :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Memberships\EndMembership::FORM, $membership->etag)">
        @include('admin.memberships.endFields')
    </x-confirm-action>
@else
    <x-confirm-action id="endMembership" testid="endForm" label="End membership" title="End this membership?" confirm="End membership"
                      :action="route('admin.memberships.end', ['membershipId' => $membership->id])" :open="$faults->refusalFor(\App\Http\Controllers\Admin\Memberships\EndMembership::FORM) !== null"
                      :target="\App\Http\Controllers\Admin\Memberships\ShowMembership::FROM_HEAD"
                      :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Memberships\EndMembership::FORM, $membership->etag)">
        @include('admin.memberships.endFields')
    </x-confirm-action>
@endif
