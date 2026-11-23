{{--
    The group Instructor pay of a course's Edit and of a class's Edit (INS-3), as $pay says
    (App\Http\Controllers\Admin\InstructorPay\InstructorPayGroup), inside the form named $form. Its fields
    are sent under `pay` (App\Http\Controllers\Admin\InstructorPay\PayArrangementInput), with the
    signature of what it drew, so a save sends the arrangement only where it changed. On a class it opens
    with From the course, ticked while the class follows its course; the fields hide while it is ticked
    (data-mh-shown-when, assets/formFits.js). The type comes first, the flat fee chosen where nothing is
    set; the fields of the types not chosen hide with script on, and with script off every field is drawn
    and only the chosen type's are sent. An amount is typed in $pay['currency']. $pay['shares'], for a
    class taught by more than one, is each instructor with the percent in force, which must total 100. A
    fault is drawn on its field (`pay.amount` on the chosen type's). After a refusal of the form that kept
    what was typed, the fields hold it; otherwise they hold the arrangement as it stands. The whole group
    is drawn disabled with the kit's sentence where $pay['whyOff'] says so, so none of it is sent; $off
    disables it too, for an event of a run while another range than This event is chosen. Where
    $pay['once'] says it is the one set of a class whose attendance was submitted with none set (INS-3),
    a line under the legend says so, and From the course is not drawn.
--}}
@use('App\Http\Controllers\Admin\InstructorPay\PayArrangementInput')
@use('App\Http\Controllers\Admin\InstructorPay\PayArrangementWords')
@use('App\Http\Controllers\Admin\Money\MoneyForms')
@php
    $group = PayArrangementInput::GROUP;
    $drawn = $pay['drawn'];
    $again = $faults->form === $form && is_array(old($group));
    $entered = static function (string $field) use ($again, $drawn, $group): string {
        $value = $again ? old($group.'.'.$field, '') : ($drawn[$field] ?? '');

        return is_scalar($value) ? (string) $value : '';
    };
    $type = $entered('type');
    $materials = $again ? old($group.'.materialsFeeCounts') === '1' : $drawn['materialsFeeCounts'];
    $fromCourse = $pay['fromCourse'] === null ? null : ($again ? old($group.'.'.PayArrangementInput::FROM_COURSE) === '1' : $pay['fromCourse']);
    $amountFault = $faults->fieldFor($form, $group.'.amount') ?? $faults->fieldFor($form, $group.'.amount.amount');
    $amountFields = [
        'flat' => 'Amount',
        'hourly' => 'Amount an hour',
        'perAttendee' => 'Amount for each person',
    ];
    $sharesFault = $faults->fieldFor($form, $group.'.'.PayArrangementInput::SHARES);
    $enteredShares = $again ? old($group.'.'.PayArrangementInput::SHARES, []) : [];
    $fieldsWhen = $fromCourse === null ? null : $group.'['.PayArrangementInput::FROM_COURSE.']:';
@endphp
<fieldset class="mb-3" @disabled($pay['whyOff'] !== null || ($off ?? false)) @if (isset($shownWhen)) data-mh-shown-when="{{ $shownWhen }}"@endif data-testid="instructorPayGroup">
    <legend class="form-label">Instructor pay</legend>
    @if ($pay['once'])
        <p class="form-hint" data-testid="paySetOnce">{{ PayArrangementWords::SET_ONCE }}</p>
    @endif
    <input type="hidden" name="{{ $group }}[{{ PayArrangementInput::DRAWN }}]" value="{{ $pay['signature'] }}">
    <input type="hidden" name="{{ $group }}[{{ MoneyForms::CURRENCY }}]" value="{{ $pay['currency'] }}">
    @if ($fromCourse !== null)
        <label class="form-check mb-3">
            <input class="form-check-input" type="checkbox" name="{{ $group }}[{{ PayArrangementInput::FROM_COURSE }}]" value="1" data-testid="payFromCourseChoice" @checked($fromCourse)>
            <span class="form-check-label">From the course</span>
        </label>
    @endif
    <div @if ($fieldsWhen !== null) data-mh-shown-when="{{ $fieldsWhen }}"@endif data-testid="payOwnFields">
        <fieldset class="mb-3">
            <legend class="form-label required">Type</legend>
            @foreach (PayArrangementWords::TYPES as $value => $words)
                <label class="form-check">
                    <input class="form-check-input" type="radio" name="{{ $group }}[type]" value="{{ $value }}" @checked($type === $value)>
                    <span class="form-check-label">{{ $words }}</span>
                </label>
            @endforeach
            @if ($faults->fieldFor($form, $group.'.type') !== null)
                <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, $group.'.type') }}</div>
            @endif
        </fieldset>
        @foreach ($amountFields as $chosen => $label)
            @php
                $field = PayArrangementInput::AMOUNTS[$chosen];
                $inputId = $form.'-pay-'.$field;
                $fault = $type === $chosen ? $amountFault : null;
            @endphp
            <div class="mb-3" data-mh-shown-when="{{ $group }}[type]:{{ $chosen }}" data-testid="{{ $chosen }}Fields">
                <label class="form-label required" for="{{ $inputId }}">{{ $label }}</label>
                <div class="input-group has-validation">
                    <input type="text" inputmode="decimal" @class(['form-control', 'is-invalid' => $fault !== null]) id="{{ $inputId }}" name="{{ $group }}[{{ $field }}]" value="{{ $entered($field) }}" autocomplete="off"
                           @if ($fault !== null) aria-invalid="true" aria-describedby="{{ $inputId }}-error" @endif>
                    <span class="input-group-text">{{ $pay['currency'] }}</span>
                    @if ($fault !== null)
                        <div class="invalid-feedback" id="{{ $inputId }}-error">{{ $fault }}</div>
                    @endif
                </div>
            </div>
            @if ($chosen === 'flat')
                <div class="mb-3" data-mh-shown-when="{{ $group }}[type]:flat">
                    <x-choices :name="$group.'[per]'" :id="$form.'-pay-per'" label="Paid for" :value="$entered('per')" :choices="['class' => 'The class', 'meeting' => 'Each meeting']" />
                    @if ($faults->fieldFor($form, $group.'.per') !== null)
                        <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, $group.'.per') }}</div>
                    @endif
                </div>
            @elseif ($chosen === 'hourly')
                <div class="mb-3" data-mh-shown-when="{{ $group }}[type]:hourly">
                    <x-choices :name="$group.'[hours]'" :id="$form.'-pay-hours'" label="Hours" :value="$entered('hours')" :choices="['scheduled' => 'Scheduled', 'taught' => 'Taught']" />
                    <p class="form-hint mb-0" data-mh-shown-when="{{ $group }}[hours]:taught" data-testid="taughtLine">Instructors press Start class, and submitting attendance ends it.</p>
                    @if ($faults->fieldFor($form, $group.'.hours') !== null)
                        <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, $group.'.hours') }}</div>
                    @endif
                </div>
            @endif
        @endforeach
        <div data-mh-shown-when="{{ $group }}[type]:feePercent" data-testid="feePercentFields">
            @include('admin.shared.field', ['form' => $form, 'field' => $group.'.percent', 'name' => $group.'[percent]', 'label' => 'Percent', 'type' => 'number', 'required' => true, 'autocomplete' => 'off', 'value' => $drawn['percent'], 'hint' => '1 to 100.'])
            <label class="form-check mb-3">
                <input class="form-check-input" type="checkbox" name="{{ $group }}[materialsFeeCounts]" value="1" @checked($materials)>
                <span class="form-check-label">Count the materials fee</span>
            </label>
        </div>
        @if ($pay['shares'] !== [])
            <fieldset class="mb-3" data-testid="sharesFields">
                <legend class="form-label required">Percent for each instructor</legend>
                <p class="form-hint">They must total 100.</p>
                @foreach ($pay['shares'] as $share)
                    @php
                        $shareId = $form.'-pay-share-'.$loop->index;
                        $typed = is_array($enteredShares) && is_scalar($enteredShares[$share['personId']] ?? null) ? (string) $enteredShares[$share['personId']] : $share['percent'];
                    @endphp
                    <div class="mb-2">
                        <label class="form-label" for="{{ $shareId }}">{{ $share['name'] }}</label>
                        <input type="number" min="0" max="100" @class(['form-control', 'is-invalid' => $sharesFault !== null]) id="{{ $shareId }}" name="{{ $group }}[{{ PayArrangementInput::SHARES }}][{{ $share['personId'] }}]" value="{{ $typed }}" autocomplete="off">
                    </div>
                @endforeach
                @if ($sharesFault !== null)
                    <div class="invalid-feedback d-block">{{ $sharesFault }}</div>
                @endif
            </fieldset>
        @endif
    </div>
    @if ($pay['whyOff'] !== null)
        <div class="form-hint mb-3" data-testid="instructorPayNoPermission">{{ $pay['whyOff'] }}</div>
    @endif
</fieldset>
