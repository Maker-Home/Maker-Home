{{--
    The "are you sure" box that ends a membership early (App\Http\Controllers\Admin\Memberships\EndMembership,
    MEM-9, MEM-11), holding the reason and the last day, which asks for a recent reauthentication when it
    is sent; after a refusal it is drawn open with the API's words and what was typed. Drawn once on the
    membership's page: in its header, or beside a hold on renewal.
--}}
@use('App\Http\Controllers\Admin\Memberships\EndMembership')
<x-confirm-action id="endMembership" testid="endForm" label="End membership" title="End this membership?" confirm="End membership"
                  :action="route('admin.memberships.end', ['membershipId' => $membership->id])" :open="$faults->refusalFor(EndMembership::FORM) !== null">
    @include('admin.shared.formRefusal', ['form' => EndMembership::FORM])
    <p class="text-secondary">You can move the end date earlier, never later. Ending a membership refunds nothing: refund a payment on its own if one is owed. If a membership was assigned by mistake, end it here and assign a new one. You may be asked to confirm it is you.</p>
    @include('admin.shared.field', ['form' => EndMembership::FORM, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'required' => true, 'hint' => 'Only admins read it.', 'value' => ''])
    @include('admin.shared.field', ['form' => EndMembership::FORM, 'field' => 'endsOn', 'name' => 'endsOn', 'label' => 'Its last day', 'type' => 'date', 'hint' => 'Leave empty to end it now. Yesterday is then its last day.', 'value' => ''])
</x-confirm-action>
