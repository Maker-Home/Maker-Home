{{--
    The "are you sure" box that ends a membership early (App\Http\Controllers\Admin\Memberships\EndMembership,
    MEM-9, MEM-11), a line of the head's More on the membership's page, holding the reason and the last day,
    which asks for a recent reauthentication when it is sent; after a refusal it is opened again with the
    API's words and what was typed. Confirm acts in place and redraws the membership's page
    (ShowMembership::FROM_HEAD); its question and fields are admin.memberships.endFields. It carries the
    membership's version tag as the page read it (App\Support\Admin\RecordTags).
--}}
@use('App\Http\Controllers\Admin\Memberships\EndMembership')
<x-confirm-action item id="endMembership" testid="endForm" label="End membership" title="End this membership?" confirm="End membership"
                  :action="route('admin.memberships.end', ['membershipId' => $membership->id, ...$kept])" :opens="$faults->refusalFor(EndMembership::FORM) !== null"
                  :target="\App\Http\Controllers\Admin\Memberships\ShowMembership::FROM_HEAD"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), EndMembership::FORM, $membership->etag)">
    <x-slot:fields>@foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
    @include('admin.memberships.endFields')
</x-confirm-action>
