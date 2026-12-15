{{--
    Interested in teaching a program (App\Http\Controllers\Portal\Teaching\ShowApplyToTeach, EVT-18, EVT-41,
    POR-12), a page of its own made for a phone (<x-modal-page>), where a person applies to teach a program
    or offers to teach what needs a teacher. Program, a dropdown ($choices, App\Support\Portal\TeachingChoice)
    in two groups: "Needs a teacher", the programs and classes that need a teacher, then "All programs", every
    other program offered, so none is listed twice; a group with no line is left out. A line that cannot be
    chosen is drawn disabled, and where none can be, the dropdown is drawn disabled with a sentence that
    says so. $chosen is chosen at the start, and what was chosen comes back after a refusal.

    Dates you can teach, drawn where a program the person may offer to teach is listed: the dates typed,
    none to start, with Remove on each and "+ Add date" under them (<x-repeater>,
    portal.teaching.offerDate), and the refusal of an offer sent with no date above them. It is shown only
    while such a program is chosen (<x-fits>), with a hint that says when it is used, and no date is
    required by the browser, so Send checks that an offer has a date. What you know about it, required, and Send. A refusal is drawn at the top in the
    server's words and at its field, what was typed kept. $idempotencyKey is the key the form sends, so a
    second press sends once.
--}}
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Portal\TeachingChoice')
@php
    $picked = $faults->form === $form ? (string) old('pick', $chosen) : $chosen;
    $groups = array_filter([
        TeachingChoice::NEEDS_TEACHER => array_values(array_filter($choices, static fn (TeachingChoice $choice): bool => $choice->needsTeacher)),
        TeachingChoice::ALL_PROGRAMS => array_values(array_filter($choices, static fn (TeachingChoice $choice): bool => ! $choice->needsTeacher)),
    ]);
    $none = array_filter($choices, static fn (TeachingChoice $choice): bool => ! $choice->disabled) === [];
    $offerPrograms = array_values(array_map(static fn (TeachingChoice $choice): string => $choice->value, array_filter($choices, static fn (TeachingChoice $choice): bool => $choice->makes === TeachingChoice::OFFER_PROGRAM && ! $choice->disabled)));
    $dates = [];
    foreach ($faults->form === $form && is_array(old('starts')) ? array_keys(old('starts')) : [] as $at) {
        $dates[(int) $at] = [];
    }
@endphp
<x-layouts.portal :title="$title" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="$title" id="applyToTeach" testid="applyToTeachForm" save="Send"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <x-field :form="$form" :faults="$faults" field="pick" id="applyToTeach-pick" label="Program" type="select" required :disabled="$none" testid="applyProgram"
                 :hint="$none ? TeachingChoice::NONE : null">
            <option value="" @selected($picked === '')>Choose a program</option>
            @foreach ($groups as $groupLabel => $group)
                <optgroup label="{{ $groupLabel }}">
                    @foreach ($group as $choice)
                        <option value="{{ $choice->value }}" @selected($picked === $choice->value) @disabled($choice->disabled)>{{ $choice->label }}</option>
                    @endforeach
                </optgroup>
            @endforeach
        </x-field>
        @if ($offerPrograms !== [])
            <x-fits as="fieldset" class="mb-3" data-testid="offerDates" :when="'pick:'.implode(' ', $offerPrograms)" :current="$picked">
                <legend class="form-label">Dates you can teach</legend>
                <div class="form-hint mb-2">For a program you teach that needs a teacher.</div>
                @if ($faults->fieldFor($form, 'starts') !== null)
                    <div class="invalid-feedback d-block mb-2" id="{{ $form }}-starts-error">{{ $faults->fieldFor($form, 'starts') }}</div>
                @endif
                <x-repeater name="starts" thing="date" :rows="$dates" :blank="[]" row="portal.teaching.offerDate" :with="['form' => $form, 'faults' => $faults]" />
            </x-fits>
        @endif
        <x-field :form="$form" :faults="$faults" field="note" label="What you know about it" type="textarea" required />
    </x-modal-page>
</x-layouts.portal>
