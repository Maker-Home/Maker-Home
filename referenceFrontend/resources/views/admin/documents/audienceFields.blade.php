{{--
    The choice of who can read a document, for the form that creates one and the form Change
    (App\Http\Controllers\Admin\Documents\DocumentForm, CNT-1, CNT-7): $form is the form's name on its page,
    $input what the form holds (DocumentInput), and $choices the plans, roles and certifications to choose
    from, each list by id, or its refusal, drawn in the server's words in place of its choices. The plan,
    the role or the certification is asked for the choice that names one; formFits.js shows only the list
    the choice takes, and with script off every list shows. After a refusal the choice sent is put back.
    The people registered for a class of its course follow the courses that carry the document: where
    $carriedByCourse is not given true, its choice says that nobody reads it until a course carries it.
--}}
@use('App\Http\Controllers\Admin\Documents\DocumentInput')
@use('App\Http\Controllers\Admin\Documents\DocumentWords')
@use('App\Support\Api\ShownRefusal')
@php
    $typed = $faults->form === $form;
    $chosen = $typed ? (string) old(DocumentInput::AUDIENCE, $input->audience) : $input->audience;
    $audienceFault = $faults->fieldFor($form, DocumentInput::AUDIENCE);
    $recordFault = $faults->fieldFor($form, DocumentInput::RECORD_FIELD);
    $lists = [
        DocumentInput::PLAN => ['label' => 'Plan', 'set' => 'onPlan', 'choices' => $choices['plans'], 'chosen' => $typed ? (string) old(DocumentInput::PLAN, $input->planId) : $input->planId, 'now' => 'The plan it is for now'],
        DocumentInput::ROLE => ['label' => 'Role', 'set' => 'roleHolders', 'choices' => $choices['roles'], 'chosen' => $typed ? (string) old(DocumentInput::ROLE, $input->roleId) : $input->roleId, 'now' => 'The role it is for now'],
        DocumentInput::CERTIFICATION => ['label' => 'Certification', 'set' => 'certificationHolders', 'choices' => $choices['certifications'],
            'chosen' => $typed ? (string) old(DocumentInput::CERTIFICATION, $input->certificationId) : $input->certificationId, 'now' => 'The certification it is for now'],
    ];
@endphp
<fieldset class="mb-3">
    <legend class="form-label required">Who can read it</legend>
    @foreach (DocumentWords::AUDIENCES as $value => $label)
        <label class="form-check">
            <input @class(['form-check-input', 'is-invalid' => $audienceFault !== null]) type="radio" name="{{ DocumentInput::AUDIENCE }}" value="{{ $value }}" @checked($chosen === $value)>
            <span class="form-check-label">{{ $label }}</span>
            @if ($value === 'courseRegistrants' && ! ($carriedByCourse ?? false))
                <span class="form-hint d-block" data-testid="noCourseYet">{{ DocumentWords::NO_COURSE_YET }}</span>
            @endif
        </label>
    @endforeach
    <div class="form-hint">Everyone means anyone, signed in or not. A member who is not in the audience is told who the document is for.</div>
    @if ($audienceFault !== null)
        <div class="invalid-feedback d-block">{{ $audienceFault }}</div>
    @endif
</fieldset>
@foreach ($lists as $field => $list)
    <div class="mb-3" data-mh-shown-when="{{ DocumentInput::AUDIENCE }}:{{ $list['set'] }}" data-testid="audienceList-{{ $list['set'] }}">
        <label class="form-label" for="{{ $form }}-{{ $field }}">{{ $list['label'] }}</label>
        @if ($list['choices'] instanceof ShownRefusal)
            <x-refusal :refusal="$list['choices']" />
            @if ($list['chosen'] !== '')
                <input type="hidden" name="{{ $field }}" value="{{ $list['chosen'] }}">
            @endif
        @else
            <select @class(['form-select', 'is-invalid' => $recordFault !== null && $chosen === $list['set']]) id="{{ $form }}-{{ $field }}" name="{{ $field }}">
                <option value="">Choose one</option>
                @if ($list['chosen'] !== '' && ! array_key_exists($list['chosen'], $list['choices']))
                    <option value="{{ $list['chosen'] }}" selected>{{ $list['now'] }}</option>
                @endif
                @foreach ($list['choices'] as $recordId => $name)
                    <option value="{{ $recordId }}" @selected($list['chosen'] === (string) $recordId)>{{ $name }}</option>
                @endforeach
            </select>
            @if ($recordFault !== null && $chosen === $list['set'])
                <div class="invalid-feedback">{{ $recordFault }}</div>
            @endif
        @endif
    </div>
@endforeach
