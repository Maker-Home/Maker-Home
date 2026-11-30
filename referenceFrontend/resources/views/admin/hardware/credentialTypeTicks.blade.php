{{--
    The fieldset Reads of a form of hardware (ACC-24): a tick for each type of credential, in the order of
    the client's list, each in the Access record's words, with $ticked (the types' values) ticked. $refused
    is the form's refusal, which marks the fieldset where it names the list; $idPrefix keeps the ids of two
    forms apart. The ticks are sent as credentialTypes[], every one ticked.

    A tick some types of hardware may not read (HW-2) fits the type: on a piece's own form, whose type is
    $type, it is drawn disabled where that type may not read it, with the words why
    (HardwareWords::readsOnly()); on the form that adds a piece ($type null), it is disabled, with those
    words, while a type that may not read it is chosen (data-mh-enabled-when, public/assets/formFits.js),
    and with script off stands enabled, the server refusing what does not fit.
--}}
@use('App\ApiClient\AccessCredentialType')
@use('App\ApiClient\HardwareType')
@use('App\Http\Controllers\Admin\Hardware\ChangeHardware')
@use('App\Support\Admin\AccessRecordWords')
@use('App\Support\Admin\HardwareWords')
@php($type ??= null)
<fieldset class="mb-3" aria-describedby="{{ $idPrefix }}ReadsHint{{ $refused?->concerns('credentialTypes') ? ' '.$idPrefix.'ReadsError' : '' }}" data-testid="credentialTypes">
    <legend class="form-label">Reads</legend>
    @foreach (AccessCredentialType::cases() as $credential)
        @php($reading = HardwareWords::typesReading($credential))
        @php($fits = count($reading) === count(HardwareType::cases()))
        @php($off = $type instanceof HardwareType && ! in_array($type->value, $reading, true))
        <fieldset @if (! $fits && $type === null) data-mh-enabled-when="type:{{ implode(' ', $reading) }}" @endif @disabled($off) data-testid="credentialType-{{ $credential->value }}">
            <label class="form-check mb-0">
                <input class="form-check-input" type="checkbox" name="{{ ChangeHardware::READS }}[]" value="{{ $credential->value }}" @checked(in_array($credential->value, $ticked, true))>
                <span class="form-check-label">{{ AccessRecordWords::credentialType($credential) }}</span>
            </label>
            @unless ($fits)
                <div class="form-hint mb-1" data-mh-disabled-words @unless ($off) hidden @endunless>{{ HardwareWords::readsOnly($credential) }}</div>
            @endunless
        </fieldset>
    @endforeach
    <div class="form-hint" id="{{ $idPrefix }}ReadsHint">What its maker says it reads.</div>
    <x-admin.field-error field="credentialTypes" :id="$idPrefix.'ReadsError'" />
</fieldset>
