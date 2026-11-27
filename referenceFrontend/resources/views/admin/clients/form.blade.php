{{--
    The client form's fields, for registering one and changing one: its name and its exact return
    addresses, one on each line. Included inside <x-modal-page> with $client (null for a new one) and
    $refused, the refusal the last sending brought back, if any. Registering one first says what an app is
    given, since a client's token is everything its person may do.
--}}
@php
    $addressesFaults = $refused === null ? [] : array_filter($refused->fields, static fn (string $field): bool => $field === 'returnAddresses' || str_starts_with($field, 'returnAddresses.'), ARRAY_FILTER_USE_KEY);
    $addressesError = $addressesFaults === [] ? null : implode(' ', array_unique($addressesFaults));
@endphp
@if ($client === null)
    <div class="alert alert-warning" role="note" data-testid="appActsAsPerson">
        <h2 class="alert-title h4">An app acts as the person</h2>
        <p class="mb-0">Everyone who signs in through this app gives it everything they may do here, an admin's role included. Register only a frontend of this system. Signing in to another service, such as a wiki, is not available.</p>
    </div>
@endif
<x-field id="clientName" field="name" label="Name" :value="old('name', $client?->name ?? '')" required maxlength="100" :error="$refused?->fields['name'] ?? null" />
<x-field id="clientAddresses" field="returnAddresses" label="Redirect URIs" type="textarea" rows="4" required class="font-monospace" :value="old('returnAddresses', $client === null ? '' : implode(PHP_EOL, $client->returnAddresses))"
         :error="$addressesError" hint="One URL on each line, exactly as the app sends it. Sign-in fails if the app sends a URL that is not listed here exactly." />
