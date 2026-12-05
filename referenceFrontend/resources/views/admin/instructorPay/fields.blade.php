{{--
    The group Instructor pay of a course's page and of a class's page (INS-3), as $pay says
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
        <div class="mb-3">
            <x-field :field="$group.'.'.PayArrangementInput::FROM_COURSE" :name="$group.'['.PayArrangementInput::FROM_COURSE.']'" :id="$form.'-pay-fromCourse'" label="From the course" type="checkbox" value="1" :checked="$fromCourse" testid="payFromCourseChoice" />
        </div>
    @endif
    <div @if ($fieldsWhen !== null) data-mh-shown-when="{{ $fieldsWhen }}"@endif data-testid="payOwnFields">
        <x-choices class="mb-3" :name="$group.'[type]'" :id="$form.'-pay-type'" label="Type" required stacked :hide-label="false" :value="$type" :choices="PayArrangementWords::TYPES" :error="$faults->fieldFor($form, $group.'.type')" />
        @foreach ($amountFields as $chosen => $label)
            @php
                $field = PayArrangementInput::AMOUNTS[$chosen];
                $inputId = $form.'-pay-'.$field;
                $fault = $type === $chosen ? $amountFault : null;
            @endphp
            <div data-mh-shown-when="{{ $group }}[type]:{{ $chosen }}" data-testid="{{ $chosen }}Fields">
                <x-field :field="$group.'.'.$field" :name="$group.'['.$field.']'" :id="$inputId" :label="$label" width="short" :value="$entered($field)" inputmode="decimal" autocomplete="off" :error="$fault">
                    <x-slot:suffix><span class="input-group-text">{{ $pay['currency'] }}</span></x-slot:suffix>
                </x-field>
            </div>
            @if ($chosen === 'flat')
                <div data-mh-shown-when="{{ $group }}[type]:flat">
                    <x-choices class="mb-3" :name="$group.'[per]'" :id="$form.'-pay-per'" label="Paid for" :value="$entered('per')" :choices="['class' => 'The class', 'meeting' => 'Each meeting']" :error="$faults->fieldFor($form, $group.'.per')" />
                </div>
            @elseif ($chosen === 'hourly')
                <div class="mb-3" data-mh-shown-when="{{ $group }}[type]:hourly">
                    <x-choices :name="$group.'[hours]'" :id="$form.'-pay-hours'" label="Hours" :value="$entered('hours')" :choices="['scheduled' => 'Scheduled', 'taught' => 'Taught']" :error="$faults->fieldFor($form, $group.'.hours')" />
                    <p class="form-hint mb-0" data-mh-shown-when="{{ $group }}[hours]:taught" data-testid="taughtLine">Instructors press Start class, and submitting attendance ends it.</p>
                </div>
            @endif
        @endforeach
        <div data-mh-shown-when="{{ $group }}[type]:feePercent" data-testid="feePercentFields">
            <x-field :form="$form" :faults="$faults" :field="$group.'.percent'" :name="$group.'[percent]'" label="Percent" type="number" width="short" :value="$drawn['percent']" required hint="1 to 100." autocomplete="off" />
            <div class="mb-3">
                <x-field :field="$group.'.materialsFeeCounts'" :name="$group.'[materialsFeeCounts]'" :id="$form.'-pay-materialsFeeCounts'" label="Count the materials fee" type="checkbox" value="1" :checked="$materials" />
            </div>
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
                    <x-field :field="$group.'.'.PayArrangementInput::SHARES.'.'.$share['personId']" :name="$group.'['.PayArrangementInput::SHARES.']['.$share['personId'].']'" :id="$shareId" :label="$share['name']" type="number" width="short" min="0" max="100" :value="$typed" autocomplete="off" :class="$sharesFault !== null ? 'is-invalid' : ''" />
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
