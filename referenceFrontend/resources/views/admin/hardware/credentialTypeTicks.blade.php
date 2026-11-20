{{--
    The fieldset Reads of a form of hardware (ACC-24): a tick for each type of credential, in the order of
    the client's list, each in the Access record's words, with $ticked (the types' values) ticked. $refused
    is the form's refusal, which marks the fieldset where it names the list; $idPrefix keeps the ids of two
    forms apart. The ticks are sent as credentialTypes[], every one ticked.
--}}
@use('App\ApiClient\AccessCredentialType')
@use('App\Http\Controllers\Admin\Hardware\SetCredentialTypes')
@use('App\Support\Admin\AccessRecordWords')
<fieldset class="mb-3" aria-describedby="{{ $idPrefix }}ReadsHint{{ $refused?->concerns('credentialTypes') ? ' '.$idPrefix.'ReadsError' : '' }}" data-testid="credentialTypes">
    <legend class="form-label">Reads</legend>
    @foreach (AccessCredentialType::cases() as $type)
        <label class="form-check">
            <input class="form-check-input" type="checkbox" name="{{ SetCredentialTypes::FIELD }}[]" value="{{ $type->value }}" @checked(in_array($type->value, $ticked, true))>
            <span class="form-check-label">{{ AccessRecordWords::credentialType($type) }}</span>
        </label>
    @endforeach
    <div class="form-hint" id="{{ $idPrefix }}ReadsHint">What its maker says it reads.</div>
    <x-admin.field-error field="credentialTypes" :id="$idPrefix.'ReadsError'" />
</fieldset>
