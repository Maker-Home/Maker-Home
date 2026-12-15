{{--
    The group Instructor pay of a program's page and of a class's page (INS-3), as $pay says
    (App\Http\Controllers\Admin\InstructorPay\InstructorPayGroup), inside the form named $form. Its fields
    are sent under `pay` (App\Http\Controllers\Admin\InstructorPay\PayArrangementInput), with the
    signature of what it drew, so a save sends the arrangement only where it changed. On a class it opens
    with the switch Use the program's pay arrangement, on while the class follows its program; while it is on
    the fields are drawn disabled, showing the program's arrangement and the split, and the kit's rule
    (<x-fits> enabledWhen) enables them while it is turned off. The type comes first, the flat fee chosen where nothing is set; the fields of the types not
    chosen hide, and only the chosen type's are sent. $shownWhen, where given, is the choice of the form the
    whole group stands for, drawn as $shownCurrent. An amount is typed in $pay['currency']. $pay['shares'], for a
    class taught by more than one, is each instructor with the percent in force, which must total 100. A
    fault is drawn on its field (`pay.amount` on the chosen type's). After a refusal of the form that kept
    what was typed, the fields hold it; otherwise they hold the arrangement as it stands. The whole group
    is drawn disabled with the kit's sentence where $pay['whyOff'] says so, so none of it is sent; $off
    disables it too, for a session of a run while another range than This session is chosen. Where
    $pay['once'] says it is the one set of a class whose attendance was submitted with none set (INS-3),
    a line under the legend says so, and the switch is not drawn.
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
    $fromProgram = $pay['fromProgram'] === null ? null : ($again ? old($group.'.'.PayArrangementInput::FROM_PROGRAM) === '1' : $pay['fromProgram']);
    $amountFault = $faults->fieldFor($form, $group.'.amount') ?? $faults->fieldFor($form, $group.'.amount.amount');
    $amountFields = [
        'flat' => 'Amount',
        'hourly' => 'Amount an hour',
        'perAttendee' => 'Amount for each person',
    ];
    $sharesFault = $faults->fieldFor($form, $group.'.'.PayArrangementInput::SHARES);
    $enteredShares = $again ? old($group.'.'.PayArrangementInput::SHARES, []) : [];
    $fieldsWhen = $fromProgram === null ? null : $group.'['.PayArrangementInput::FROM_PROGRAM.']:';
    $typeNow = $type === '' ? null : $type;
    $hoursNow = $entered('hours') === '' ? null : $entered('hours');
@endphp
<x-fits as="fieldset" class="mb-3" :disabled="$pay['whyOff'] !== null || ($off ?? false)" :when="$shownWhen ?? null" :current="$shownCurrent ?? null" data-testid="instructorPayGroup">
    <legend class="form-label">Instructor pay</legend>
    @if ($pay['once'])
        <p class="form-hint" data-testid="paySetOnce">{{ PayArrangementWords::SET_ONCE }}</p>
    @endif
    <input type="hidden" name="{{ $group }}[{{ PayArrangementInput::DRAWN }}]" value="{{ $pay['signature'] }}">
    <input type="hidden" name="{{ $group }}[{{ MoneyForms::CURRENCY }}]" value="{{ $pay['currency'] }}">
    @if ($fromProgram !== null)
        <div class="mb-3">
            <x-field :field="$group.'.'.PayArrangementInput::FROM_PROGRAM" :name="$group.'['.PayArrangementInput::FROM_PROGRAM.']'" :id="$form.'-pay-fromProgram'" label="Use the program's pay arrangement" type="switch" value="1" :checked="$fromProgram" testid="payFromProgramChoice" />
        </div>
    @endif
    <x-fits as="fieldset" :enabled-when="$fieldsWhen" :current="$fromProgram === true ? '1' : ''" data-testid="payOwnFields">
        <x-choices class="mb-3" :name="$group.'[type]'" :id="$form.'-pay-type'" label="Type" required stacked :hide-label="false" :value="$type" :choices="PayArrangementWords::TYPES" :error="$faults->fieldFor($form, $group.'.type')" />
        @foreach ($amountFields as $chosen => $label)
            @php
                $field = PayArrangementInput::AMOUNTS[$chosen];
                $inputId = $form.'-pay-'.$field;
                $fault = $type === $chosen ? $amountFault : null;
            @endphp
            <x-fits :when="$group.'[type]:'.$chosen" :current="$typeNow" :data-testid="$chosen.'Fields'">
                <x-field :field="$group.'.'.$field" :name="$group.'['.$field.']'" :id="$inputId" :label="$label" width="short" :value="$entered($field)" inputmode="decimal" autocomplete="off" :error="$fault">
                    <x-slot:suffix><span class="input-group-text">{{ $pay['currency'] }}</span></x-slot:suffix>
                </x-field>
            </x-fits>
            @if ($chosen === 'hourly')
                <x-fits class="mb-3" :when="$group.'[type]:hourly'" :current="$typeNow">
                    <x-choices :name="$group.'[hours]'" :id="$form.'-pay-hours'" label="Hours" :value="$entered('hours')" :choices="['scheduled' => 'Scheduled', 'taught' => 'Taught']" :error="$faults->fieldFor($form, $group.'.hours')" />
                    <x-fits as="p" class="form-hint mb-0" :when="$group.'[hours]:taught'" :current="$hoursNow" data-testid="taughtLine">Instructors press Start class, and submitting attendance ends it.</x-fits>
                </x-fits>
            @endif
        @endforeach
        <x-fits :when="$group.'[type]:feePercent'" :current="$typeNow" data-testid="feePercentFields">
            <x-field :form="$form" :faults="$faults" :field="$group.'.percent'" :name="$group.'[percent]'" label="Percent" type="number" width="short" :value="$drawn['percent']" required hint="1 to 100." autocomplete="off" />
            <div class="mb-3">
                <x-field :field="$group.'.materialsFeeCounts'" :name="$group.'[materialsFeeCounts]'" :id="$form.'-pay-materialsFeeCounts'" label="Count the materials fee" type="checkbox" value="1" :checked="$materials" />
            </div>
        </x-fits>
        @if ($pay['shares'] !== [])
            <fieldset class="mb-3" data-testid="sharesFields">
                <legend class="form-label required">Percent for each instructor</legend>
                <p class="form-hint">They must total 100.</p>
                @foreach ($pay['shares'] as $share)
                    @php
                        $shareId = $form.'-pay-share-'.$loop->index;
                        $typed = is_array($enteredShares) && is_scalar($enteredShares[$share['personId']] ?? null) ? (string) $enteredShares[$share['personId']] : $share['percent'];
                    @endphp
                    <x-field :field="$group.'.'.PayArrangementInput::SHARES.'.'.$share['personId']" :name="$group.'['.PayArrangementInput::SHARES.']['.$share['personId'].']'" :id="$shareId" :label="$share['name']" type="number" width="short" min="0" max="100" :value="$typed" autocomplete="off" :class="$sharesFault !== null ? 'is-invalid' : ''" />
                @endforeach
                @if ($sharesFault !== null)
                    <div class="invalid-feedback d-block">{{ $sharesFault }}</div>
                @endif
            </fieldset>
        @endif
    </x-fits>
    @if ($pay['whyOff'] !== null)
        <div class="form-hint mb-3" data-testid="instructorPayNoPermission">{{ $pay['whyOff'] }}</div>
    @endif
</x-fits>
