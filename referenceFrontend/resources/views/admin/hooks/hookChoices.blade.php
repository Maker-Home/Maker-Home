{{--
    The fields of a subscription's form: its address, the hooks of the catalogue it is sent, and whether
    it carries personal data. $chosen is the hooks already chosen, by name; $address and $carries are
    what the fields hold; $refusal marks a field at fault.
--}}
@php
    use App\ApiClient\HookName;
    $addressAtFault = $refusal !== null && $refusal->concerns('address');
    $hooksAtFault = $refusal !== null && $refusal->concerns('hooks');
    $carriesAtFault = $refusal !== null && $refusal->concerns('carriesPersonalData');
@endphp
<div class="mb-3">
    <label class="form-label required" for="subscriptionAddress">Address</label>
    <input type="url" @class(['form-control', 'is-invalid' => $addressAtFault]) id="subscriptionAddress" name="address" value="{{ $address }}" autocomplete="off" required aria-describedby="subscriptionAddressHint{{ $addressAtFault ? ' subscriptionAddressError' : '' }}" @if ($addressAtFault) aria-invalid="true" @endif>
    <div class="form-hint" id="subscriptionAddressHint">Where each hook is sent. Where it may point is checked at every delivery.</div>
    @if ($addressAtFault)
        <div class="invalid-feedback" id="subscriptionAddressError">{{ $refusal->fields['address'] }}</div>
    @endif
</div>
<fieldset class="mb-3" @if ($hooksAtFault) aria-describedby="subscriptionHooksError" @endif>
    <legend class="form-label required">The hooks it is sent</legend>
    <div class="row">
        @foreach (HookName::cases() as $hook)
            <div class="col-12 col-md-6">
                <label class="form-check">
                    <input @class(['form-check-input', 'is-invalid' => $hooksAtFault]) type="checkbox" name="hooks[]" value="{{ $hook->value }}" @checked(in_array($hook->value, $chosen, true))>
                    <span class="form-check-label">{{ $hook->value }}</span>
                </label>
            </div>
        @endforeach
    </div>
    @if ($hooksAtFault)
        <div class="invalid-feedback d-block" id="subscriptionHooksError">{{ $refusal->fields['hooks'] }}</div>
    @endif
</fieldset>
<label class="form-check mb-1">
    <input @class(['form-check-input', 'is-invalid' => $carriesAtFault]) type="checkbox" name="carriesPersonalData" value="1" @checked($carries) aria-describedby="subscriptionCarriesHint">
    <span class="form-check-label">It carries personal data</span>
</label>
<div class="form-hint mb-3" id="subscriptionCarriesHint">Otherwise a delivery carries ids and the names of the fields that changed, and no personal values. Carrying personal data needs the permission to export it, each delivery counts as an export, and the board is told.</div>
@if ($carriesAtFault)
    <div class="invalid-feedback d-block mb-3">{{ $refusal->fields['carriesPersonalData'] }}</div>
@endif
