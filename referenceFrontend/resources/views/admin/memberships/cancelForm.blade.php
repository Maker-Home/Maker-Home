{{--
    The "are you sure" box that cancels a membership for its payer (App\Http\Controllers\Admin\Memberships\CancelMembership,
    MEM-9), a line of the head's More on the membership's page, for one that renews. It asks for a recent
    reauthentication when it is sent; after a refusal it is opened again with the API's words. Confirm acts in
    place and redraws the membership's page (ShowMembership::FROM_HEAD). It carries the membership's version
    tag as the page read it (App\Support\Admin\RecordTags).
--}}
@use('App\Http\Controllers\Admin\Memberships\CancelMembership')
<x-confirm-action item id="cancelMembership" testid="cancelForm" label="Cancel membership" title="Cancel this membership?" confirm="Cancel membership" keep-label="Keep membership"
                  :action="route('admin.memberships.cancel', ['membershipId' => $membership->id, ...$kept])" :opens="$faults->refusalFor(CancelMembership::FORM) !== null"
                  :target="\App\Http\Controllers\Admin\Memberships\ShowMembership::FROM_HEAD"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), CancelMembership::FORM, $membership->etag)">
    <x-slot:fields>@foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
    @include('admin.shared.formRefusal', ['form' => CancelMembership::FORM])
    <p class="text-secondary">It runs to the end of what is paid and then ends, and it is not charged again. Nothing is refunded: refund a payment on its own if one is owed. Everyone over 18 on the plan is told, and it can be kept until its last day. You may be asked to confirm it is you.</p>
</x-confirm-action>
