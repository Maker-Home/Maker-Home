{{--
    The box that gives a membership free months (App\Http\Controllers\Admin\Memberships\GiveFreeMonths,
    PAY-73), a line of the head's More on the membership's page: how many, 1 to 12, and the reason the member reads on their
    invoice, with the idempotency key the page drew ($giveKey), so a second press gives nothing twice. It
    asks for a recent reauthentication when it is sent; after a refusal it is opened again with the API's
    words and what was typed. Give acts in place and redraws the head, the lines under it and the card of free
    months (ShowMembership::FROM_GIVE).
--}}
@use('App\Http\Controllers\Admin\Memberships\GiveFreeMonths')
@use('App\Support\Admin\IdempotencyKeys')
<x-confirm-action item id="giveFreeMonths" testid="giveFreeMonthsForm" label="Give free months" title="Give free months" confirm="Give free months" tone="primary"
                  :action="route('admin.memberships.giveFreeMonths', ['membershipId' => $membership->id, ...$kept])" :opens="$faults->refusalFor(GiveFreeMonths::FORM) !== null"
                  :target="\App\Http\Controllers\Admin\Memberships\ShowMembership::FROM_GIVE">
    <x-slot:fields>
        @foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $giveKey }}">
    </x-slot:fields>
    @include('admin.shared.formRefusal', ['form' => GiveFreeMonths::FORM])
    <p class="text-secondary">Each free month covers one renewal. You may be asked to confirm it is you.</p>
    <x-field :form="GiveFreeMonths::FORM" :faults="$faults" field="months" label="Months" type="number" width="short" value="1" required hint="From 1 to 12." />
    <x-field :form="GiveFreeMonths::FORM" :faults="$faults" field="reason" label="Reason" type="textarea" value="" required hint="The member sees the reason on their invoice." maxlength="500" />
</x-confirm-action>
