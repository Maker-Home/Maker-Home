{{--
    The group Instructor pay of a program's page and of a class's page, inside the form named $form: the type of
    arrangement, the chosen type's fields, and on a class the switch Use the program's pay arrangement (INS-3).
    $pay is the arrangement as it stands, with $pay['currency'] the currency an amount is typed in,
    $pay['shares'] each instructor's percent for a class taught by more than one, which must total 100,
    $pay['whyOff'] the kit's sentence where the whole group is drawn disabled and sends nothing, and
    $pay['once'] whether it is the one set of a class whose attendance was submitted with none set, when a line
    under the legend says so and the switch is not drawn; $shownWhen, where given, the choice of the form the
    whole group stands for, drawn as $shownCurrent; $off disables the group too, for a session of a run while
    another range than This session is chosen. The fields are sent under `pay` with the signature of what was
    drawn, so a save sends the arrangement only where it changed; the fields of the types not chosen hide and
    are not sent; while the switch is on the fields show the program's arrangement, disabled. A fault is drawn
    on its field, and after a refusal that kept what was typed the fields hold it.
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
