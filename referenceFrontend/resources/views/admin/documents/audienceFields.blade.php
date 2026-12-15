{{--
    The choice of who can read a document, for the form that creates one and the form Change
    (App\Http\Controllers\Admin\Documents\DocumentForm, CNT-1, CNT-7): $form is the form's name on its page,
    $input what the form holds (DocumentInput), and $choices the plans, roles and certifications to choose
    from, each list by id, or its refusal, drawn in the server's words in place of its choices. The plan,
    the role or the certification is asked for the choice that names one, and only the list the choice
    takes is shown (<x-fits>). After a refusal the choice sent is put back.
    The people registered for a class of its program follow the programs that carry the document: where
    $carriedByProgram is not given true, its choice says that nobody reads it until a program carries it.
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
<x-choices class="mb-3" :name="DocumentInput::AUDIENCE" :id="$form.'-audience'" label="Who can read it" required stacked :hide-label="false" :choices="DocumentWords::AUDIENCES" :value="$chosen"
           :hints="($carriedByProgram ?? false) ? [] : ['programRegistrants' => DocumentWords::NO_PROGRAM_YET]" :error="$audienceFault"
           hint="Everyone means anyone, signed in or not. A member who is not in the audience is told who the document is for." />
@foreach ($lists as $field => $list)
    <x-fits class="mb-3" :when="DocumentInput::AUDIENCE.':'.$list['set']" :current="$chosen === '' ? null : $chosen" :data-testid="'audienceList-'.$list['set']">
        @if ($list['choices'] instanceof ShownRefusal)
            <label class="form-label" for="{{ $form }}-{{ $field }}">{{ $list['label'] }}</label>
            <x-refusal :refusal="$list['choices']" />
            @if ($list['chosen'] !== '')
                <input type="hidden" name="{{ $field }}" value="{{ $list['chosen'] }}">
            @endif
        @else
            <x-field :field="$field" :id="$form.'-'.$field" :label="$list['label']" type="select" :error="$chosen === $list['set'] ? $recordFault : null">
                <option value="">Choose one</option>
                @if ($list['chosen'] !== '' && ! array_key_exists($list['chosen'], $list['choices']))
                    <option value="{{ $list['chosen'] }}" selected>{{ $list['now'] }}</option>
                @endif
                @foreach ($list['choices'] as $recordId => $name)
                    <option value="{{ $recordId }}" @selected($list['chosen'] === (string) $recordId)>{{ $name }}</option>
                @endforeach
            </x-field>
        @endif
    </x-fits>
@endforeach
