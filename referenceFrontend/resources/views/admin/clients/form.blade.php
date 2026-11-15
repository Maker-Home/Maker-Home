{{--
    The client form's fields, for registering one and changing one: its name and its exact return
    addresses, one on each line. Included inside <x-modal-page> with $client (null for a new one) and
    $refused, the refusal the last sending brought back, if any.
--}}
@php
    $addressesAtFault = $refused !== null && array_filter(array_keys($refused->fields), static fn (string $field): bool => $field === 'returnAddresses' || str_starts_with($field, 'returnAddresses.')) !== [];
@endphp
<div class="mb-3">
    <label class="form-label required" for="clientName">Name</label>
    <input type="text" @class(['form-control', 'is-invalid' => $refused?->concerns('name')]) id="clientName" name="name" value="{{ old('name', $client?->name ?? '') }}" required maxlength="100" aria-describedby="clientNameError">
    <x-admin.field-error field="name" id="clientNameError" />
</div>
<div class="mb-3">
    <label class="form-label required" for="clientAddresses">Sign-in return addresses</label>
    <textarea @class(['form-control', 'font-monospace', 'is-invalid' => $addressesAtFault]) id="clientAddresses" name="returnAddresses" rows="4" required aria-describedby="clientAddressesHint">{{ old('returnAddresses', $client === null ? '' : implode("\n", $client->returnAddresses)) }}</textarea>
    <div class="form-hint" id="clientAddressesHint">One web address on each line, exactly as the app sends it. Sign-in fails if the app sends an address that is not listed here exactly.</div>
</div>
