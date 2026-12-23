{{--
    The fieldset Reads of a form of hardware: a tick for each type of credential, in the order of the
    client's list, each in the Access record's words, with $ticked ticked, sent as credentialTypes[]
    (ACC-24). $refused is the form's refusal, which marks the fieldset where it names the list; $idPrefix
    keeps the ids of two forms apart. A tick some types may not read is drawn disabled with the words why,
    on a piece's own form by its $type and on the form that adds a piece while such a type is chosen
    ($typeChosen), the server refusing what does not fit (HW-2).
--}}
@use('App\ApiClient\AccessCredentialType')
@use('App\ApiClient\HardwareType')
@use('App\Http\Controllers\Admin\Hardware\ChangeHardware')
@use('App\Support\Admin\AccessRecordWords')
@use('App\Support\Admin\HardwareWords')
@php($type ??= null)
@php($typeChosen ??= null)
<fieldset class="mb-3" aria-describedby="{{ $idPrefix }}ReadsHint{{ $refused?->concerns('credentialTypes') ? ' '.$idPrefix.'ReadsError' : '' }}" data-testid="credentialTypes">
    <legend class="form-label">Reads</legend>
    @foreach (AccessCredentialType::cases() as $credential)
        @php($reading = HardwareWords::typesReading($credential))
        @php($fits = count($reading) === count(HardwareType::cases()))
        @php($off = $type instanceof HardwareType && ! in_array($type->value, $reading, true))
        <x-fits as="fieldset" :enabled-when="! $fits && $type === null ? 'type:'.implode(' ', $reading) : null" :current="$typeChosen" :disabled="$off" data-testid="credentialType-{{ $credential->value }}">
            <label class="form-check mb-0">
                <input class="form-check-input" type="checkbox" name="{{ ChangeHardware::READS }}[]" value="{{ $credential->value }}" @checked(in_array($credential->value, $ticked, true))>
                <span class="form-check-label">{{ AccessRecordWords::credentialType($credential) }}</span>
            </label>
            @unless ($fits)
                <x-fits.words class="form-hint mb-1">{{ HardwareWords::readsOnly($credential) }}</x-fits.words>
            @endunless
        </x-fits>
    @endforeach
    <div class="form-hint" id="{{ $idPrefix }}ReadsHint">What its maker says it reads.</div>
    <x-field-error field="credentialTypes" :id="$idPrefix.'ReadsError'" />
</fieldset>
