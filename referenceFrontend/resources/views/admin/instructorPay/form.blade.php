{{--
    The Instructor pay form of a course or of a class (App\Http\Controllers\Admin\InstructorPay\ShowCoursePayArrangement,
    ShowEventPayArrangement, INS-3), a form's own page (<x-modal-page>) that is sent to $action and leads
    back to $back. $drawn is what its fields hold when it opens (PayArrangementInput::drawn()), and after a
    refusal of this form what was entered. The type comes first, the flat fee chosen where nothing is set;
    the fields of the types not chosen hide with script on (data-mh-shown-when, assets/formFits.js), and with
    script off every field is drawn and only the chosen type's are sent. An amount is typed in $currency.
    $shares, for a class taught by more than one, is each instructor with the percent in force, which must
    total 100; empty otherwise. A fault the API names is drawn on its field: `amount` on the chosen type's.
    $etag is the course's or the class's version tag as the page read it (App\Support\Admin\RecordTags).
--}}
@use('App\Http\Controllers\Admin\InstructorPay\PayArrangementInput')
@use('App\Http\Controllers\Admin\InstructorPay\PayArrangementWords')
@use('App\Http\Controllers\Admin\Money\MoneyForms')
@php
    $form = PayArrangementInput::FORM;
    $again = $faults->form === $form;
    $entered = static function (string $field) use ($again, $drawn): string {
        $value = $again ? old($field, '') : ($drawn[$field] ?? '');

        return is_scalar($value) ? (string) $value : '';
    };
    $type = $entered('type');
    $materials = $again ? old('materialsFeeCounts') === '1' : $drawn['materialsFeeCounts'];
    $amountFault = $faults->fieldFor($form, 'amount') ?? $faults->fieldFor($form, 'amount.amount');
    $amountFields = [
        'flat' => 'Amount',
        'hourly' => 'Amount an hour',
        'perAttendee' => 'Amount for each person',
    ];
    $sharesFault = $faults->fieldFor($form, 'shares');
    $enteredShares = $again ? old('shares', []) : [];
@endphp
<x-layouts.admin title="Instructor pay" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page title="Instructor pay" id="instructorPay" testid="instructorPayForm" save="Save" method="put" :back="$back" :action="$action" :refusal="$faults->refusalFor($form)"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $etag)">
        <input type="hidden" name="{{ MoneyForms::CURRENCY }}" value="{{ $currency }}">
        <fieldset class="mb-3">
            <legend class="form-label required">Type</legend>
            @foreach (PayArrangementWords::TYPES as $value => $words)
                <label class="form-check">
                    <input class="form-check-input" type="radio" name="type" value="{{ $value }}" @checked($type === $value)>
                    <span class="form-check-label">{{ $words }}</span>
                </label>
            @endforeach
            @if ($faults->fieldFor($form, 'type') !== null)
                <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'type') }}</div>
            @endif
        </fieldset>
        @foreach ($amountFields as $chosen => $label)
            @php
                $field = PayArrangementInput::AMOUNTS[$chosen];
                $inputId = $form.'-'.$field;
                $fault = $type === $chosen ? $amountFault : null;
            @endphp
            <div class="mb-3" data-mh-shown-when="type:{{ $chosen }}" data-testid="{{ $chosen }}Fields">
                <label class="form-label required" for="{{ $inputId }}">{{ $label }}</label>
                <div class="input-group has-validation">
                    <input type="text" inputmode="decimal" @class(['form-control', 'is-invalid' => $fault !== null]) id="{{ $inputId }}" name="{{ $field }}" value="{{ $entered($field) }}" autocomplete="off"
                           @if ($fault !== null) aria-invalid="true" aria-describedby="{{ $inputId }}-error" @endif>
                    <span class="input-group-text">{{ $currency }}</span>
                    @if ($fault !== null)
                        <div class="invalid-feedback" id="{{ $inputId }}-error">{{ $fault }}</div>
                    @endif
                </div>
            </div>
            @if ($chosen === 'flat')
                <div class="mb-3" data-mh-shown-when="type:flat">
                    <x-choices name="per" :id="$form.'-per'" label="Paid for" :value="$entered('per')" :choices="['class' => 'The class', 'meeting' => 'Each meeting']" />
                    @if ($faults->fieldFor($form, 'per') !== null)
                        <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'per') }}</div>
                    @endif
                </div>
            @elseif ($chosen === 'hourly')
                <div class="mb-3" data-mh-shown-when="type:hourly">
                    <x-choices name="hours" :id="$form.'-hours'" label="Hours" :value="$entered('hours')" :choices="['scheduled' => 'Scheduled', 'taught' => 'Taught']" />
                    <p class="form-hint mb-0" data-mh-shown-when="hours:taught" data-testid="taughtLine">Instructors press Start class, and submitting attendance ends it.</p>
                    @if ($faults->fieldFor($form, 'hours') !== null)
                        <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'hours') }}</div>
                    @endif
                </div>
            @endif
        @endforeach
        <div data-mh-shown-when="type:feePercent" data-testid="feePercentFields">
            @include('admin.shared.field', ['form' => $form, 'field' => 'percent', 'name' => 'percent', 'label' => 'Percent', 'type' => 'number', 'required' => true, 'autocomplete' => 'off', 'value' => $drawn['percent'], 'hint' => '1 to 100.'])
            <label class="form-check mb-3">
                <input class="form-check-input" type="checkbox" name="materialsFeeCounts" value="1" @checked($materials)>
                <span class="form-check-label">Count the materials fee</span>
            </label>
        </div>
        @if ($shares !== [])
            <fieldset class="mb-3" data-testid="sharesFields">
                <legend class="form-label required">Percent for each instructor</legend>
                <p class="form-hint">They must total 100.</p>
                @foreach ($shares as $share)
                    @php
                        $shareId = $form.'-share-'.$loop->index;
                        $typed = is_array($enteredShares) && is_scalar($enteredShares[$share['personId']] ?? null) ? (string) $enteredShares[$share['personId']] : $share['percent'];
                    @endphp
                    <div class="mb-2">
                        <label class="form-label" for="{{ $shareId }}">{{ $share['name'] }}</label>
                        <input type="number" min="0" max="100" @class(['form-control', 'is-invalid' => $sharesFault !== null]) id="{{ $shareId }}" name="shares[{{ $share['personId'] }}]" value="{{ $typed }}" autocomplete="off">
                    </div>
                @endforeach
                @if ($sharesFault !== null)
                    <div class="invalid-feedback d-block">{{ $sharesFault }}</div>
                @endif
            </fieldset>
        @endif
    </x-modal-page>
</x-layouts.admin>
