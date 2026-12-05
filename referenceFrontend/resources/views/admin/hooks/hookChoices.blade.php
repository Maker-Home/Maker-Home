{{--
    The fields of a subscription's form: its address and the events of the catalogue it is told of, each in
    words with the hook's own name beside it, which the receiving system reads, with a line that says what a
    message holds. $chosen is the hooks already chosen, by name; $address is what the field holds; $refusal
    marks a field at fault.
--}}
@php
    use App\ApiClient\HookName;
    use App\Support\Admin\IntegrationWords;
    $addressAtFault = $refusal !== null && $refusal->concerns('address');
    $hooksAtFault = $refusal !== null && $refusal->concerns('hooks');
@endphp
<x-field id="subscriptionAddress" field="address" label="URL" type="url" width="long" :value="$address" required autocomplete="off" :error="$addressAtFault ? $refusal->fields['address'] : null"
         hint="Where the messages are sent. It must start with https:// and be reachable from the internet." />
<fieldset class="mb-3" @if ($hooksAtFault) aria-describedby="subscriptionHooksError" @endif>
    <legend class="form-label required">Send it a message when</legend>
    <div class="row">
        @foreach (HookName::cases() as $hook)
            <div class="col-12 col-md-6">
                <label class="form-check">
                    <input @class(['form-check-input', 'is-invalid' => $hooksAtFault]) type="checkbox" name="hooks[]" value="{{ $hook->value }}" @checked(in_array($hook->value, $chosen, true))>
                    <span class="form-check-label">{{ IntegrationWords::hook($hook) }}</span>
                </label>
            </div>
        @endforeach
    </div>
    @if ($hooksAtFault)
        <div class="invalid-feedback d-block" id="subscriptionHooksError">{{ $refusal->fields['hooks'] }}</div>
    @endif
    <div class="form-hint" data-testid="subscriptionMessageHolds">A message says which record changed and which fields, and never their values. The receiving system reads the details through the API with its own key.</div>
</fieldset>
