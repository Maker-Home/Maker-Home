{{--
    Assigning a membership (App\Http\Controllers\Admin\Memberships\ShowAssignMembership, MEM-11, D309): $person
    is the person it is for, and $plans the plans the API gave, with $plansRefusal where it refused (a
    dropdown, since a plan is one of as many as the organization keeps). Payment is one of two choices:
    paid by the member, or sponsored, without charge; Reason and Ends on are for a sponsored membership and
    are sent only for one: they are hidden while Paid by the member is chosen (<x-fits>), and show with
    their hints otherwise. $idempotencyKey is the key the form sends, so a second press assigns no second
    membership. It is a form's own page (<x-modal-page>): the person's page opens it in a modal, and it is a
    page of its own with script off.
--}}
@use('App\Http\Controllers\Admin\Memberships\AssignMembership')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = AssignMembership::FORM;
    $payment = $faults->form === $form ? old('withoutCharge') : null;
    $paymentFault = $faults->fieldFor($form, 'withoutCharge');
    $payments = [
        AssignMembership::PAID => ['Paid by the member', 'An invoice for the first term is created today.'],
        AssignMembership::SPONSORED => ['Sponsored', 'No charge. It starts today.'],
    ];
@endphp
<x-layouts.admin title="Assign a membership">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page operation="assignMembership" title="Assign a membership" :id="$form" testid="assignForm" save="Assign"
                  :back="route('admin.people.show', ['personId' => $person->id])"
                  :action="route('admin.people.memberships.store', ['personId' => $person->id])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>For {{ $person->displayName }}</x-slot:line>
        @if ($plansRefusal !== null)
            <x-refusal :refusal="$plansRefusal" />
        @endif
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <x-field :form="$form" :faults="$faults" field="planId" id="assign-planId" label="Plan" type="select" required>
            <option value="">Choose a plan</option>
            @foreach ($plans as $plan)
                <option value="{{ $plan->id }}" @selected(old('planId') === $plan->id)>{{ $plan->name }}</option>
            @endforeach
        </x-field>
        <x-choices class="mb-3" data-testid="payment" name="withoutCharge" :id="$form.'-withoutCharge'" label="Payment" required stacked :hide-label="false" :value="$payment" :error="$paymentFault"
                   :choices="array_map(static fn (array $choice): string => $choice[0], $payments)" :hints="array_map(static fn (array $choice): string => $choice[1], $payments)" />
        <x-fits :when="'withoutCharge:'.AssignMembership::SPONSORED" :current="is_string($payment) && isset($payments[$payment]) ? $payment : null" data-testid="sponsoredFields">
            <x-field :form="$form" :faults="$faults" field="reason" label="Reason" type="textarea" hint="For a sponsored membership." />
            <x-field :form="$form" :faults="$faults" field="endsOn" label="Ends on" type="date" width="short" hint="For a sponsored membership. Leave empty for no end date." />
        </x-fits>
    </x-modal-page>
</x-layouts.admin>
