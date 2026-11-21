{{--
    The box that gives a membership free months (App\Http\Controllers\Admin\Memberships\GiveFreeMonths,
    PAY-73), in the membership page's header: how many, 1 to 12, and the reason the member reads on their
    invoice, with the idempotency key the page drew ($giveKey), so a second press gives nothing twice. It
    asks for a recent reauthentication when it is sent; after a refusal it is drawn open with the API's
    words and what was typed. Give acts in place and redraws the header and the card of free months
    (ShowMembership::FROM_GIVE).
--}}
@use('App\Http\Controllers\Admin\Memberships\GiveFreeMonths')
@use('App\Support\Admin\IdempotencyKeys')
<x-confirm-action id="giveFreeMonths" testid="giveFreeMonthsForm" label="Give free months" title="Give free months" confirm="Give free months" tone="primary"
                  :action="route('admin.memberships.giveFreeMonths', ['membershipId' => $membership->id])" :open="$faults->refusalFor(GiveFreeMonths::FORM) !== null"
                  :target="\App\Http\Controllers\Admin\Memberships\ShowMembership::FROM_GIVE">
    <x-slot:fields>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $giveKey }}">
    </x-slot:fields>
    @include('admin.shared.formRefusal', ['form' => GiveFreeMonths::FORM])
    <p class="text-secondary">Each free month covers one renewal. You may be asked to confirm it is you.</p>
    @include('admin.shared.field', ['form' => GiveFreeMonths::FORM, 'field' => 'months', 'name' => 'months', 'label' => 'Months', 'type' => 'number', 'required' => true, 'hint' => 'From 1 to 12.', 'value' => '1'])
    @include('admin.shared.field', ['form' => GiveFreeMonths::FORM, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'required' => true, 'maxlength' => 500, 'hint' => 'The member sees the reason on their invoice.', 'value' => ''])
</x-confirm-action>
