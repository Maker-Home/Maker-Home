{{--
    The client form, for registering one and changing one: its name and its exact return addresses, one
    on each line. Included with $client (null for a new one), $action, $method and $submit.
--}}
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $refused = $refused instanceof \App\Support\Api\ShownRefusal ? $refused : null;
    $addressesAtFault = $refused !== null && array_filter(array_keys($refused->fields), static fn (string $field): bool => $field === 'returnAddresses' || str_starts_with($field, 'returnAddresses.')) !== [];
@endphp
<form method="post" action="{{ $action }}" novalidate data-testid="clientForm">
    @csrf
    @if ($method !== 'POST')
        @method($method)
    @endif
    <div class="mb-3">
        <label class="form-label required" for="clientName">Name</label>
        <input type="text" @class(['form-control', 'is-invalid' => $refused?->concerns('name')]) id="clientName" name="name" value="{{ old('name', $client?->name ?? '') }}" required maxlength="100" aria-describedby="clientNameHint clientNameError">
        <div class="form-hint" id="clientNameHint">At most 100 characters.</div>
        <x-admin.field-error field="name" id="clientNameError" />
    </div>
    <div class="mb-3">
        <label class="form-label required" for="clientAddresses">Return addresses</label>
        <textarea @class(['form-control', 'font-monospace', 'is-invalid' => $addressesAtFault]) id="clientAddresses" name="returnAddresses" rows="4" required aria-describedby="clientAddressesHint">{{ old('returnAddresses', $client === null ? '' : implode("\n", $client->returnAddresses)) }}</textarea>
        <div class="form-hint" id="clientAddressesHint">One on each line, exactly as the client sends it. An address that is not registered exactly is refused at sign-in.</div>
    </div>
    <p class="form-hint">Saving asks you to prove it is you again.</p>
    <button type="submit" class="btn btn-primary">{{ $submit }}</button>
</form>
