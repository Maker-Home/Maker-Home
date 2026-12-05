{{--
    What the box that ends a membership early asks (admin.memberships.endForm): the refusal of the last end
    sent, in the API's words, what ending does, and the reason and the last day, with what was typed after a
    refusal.
--}}
@use('App\Http\Controllers\Admin\Memberships\EndMembership')
@include('admin.shared.formRefusal', ['form' => EndMembership::FORM])
<p class="text-secondary">You can move the end date earlier, never later. Ending a membership refunds nothing: refund a payment on its own if one is owed. If a membership was assigned by mistake, end it here and assign a new one. You may be asked to confirm it is you.</p>
<x-field :form="EndMembership::FORM" :faults="$faults" field="reason" label="Reason" type="textarea" value="" required hint="Only admins read it." />
<x-field :form="EndMembership::FORM" :faults="$faults" field="endsOn" label="Its last day" type="date" width="short" value="" hint="Leave empty to end it now. Yesterday is then its last day." />
