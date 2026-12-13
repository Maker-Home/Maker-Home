{{--
    A certification's Requirements, on its page and on a new one's (admin.certifications.show, CERT-15): its
    rows in order, none where it has none, with Remove on each and "+ Add requirement" under them (<x-repeater>,
    admin.certifications.requirementRow), each a type and the one field it takes, the agreement chosen from
    $agreements; after a refusal, or a press of Add or Remove with script off, what was typed ($typed). A fault
    the server names on the whole list is drawn above the rows. public/assets/formFits.js shows each row's field
    for its type. Where the list of agreements was refused ($agreementsRefused), the group draws the refusal and
    what the certification requires now, each in a few words (App\Support\Admin\RequirementWords), and sends
    nothing, so the certification keeps them.
--}}
@use('App\Http\Controllers\Admin\Certifications\RequirementRows')
@use('App\Support\Admin\RequirementWords')
@php($requirementsFault = $faults->fieldFor($form, RequirementRows::FIELD))
<fieldset class="mb-0" data-testid="certificationRequirementsField">
    <legend class="visually-hidden">Requirements</legend>
    <p class="form-hint mt-0">What a person must have before it is granted to them.</p>
    @if ($agreementsRefused !== null)
        <x-refusal :refusal="$agreementsRefused" />
        <ul class="list-unstyled mb-0 mt-2">
            @forelse ($certification?->requirements ?? [] as $requirement)
                <li data-testid="certificationRequirement">{{ RequirementWords::line($requirement) }}</li>
            @empty
                <li data-testid="certificationRequirementsNone">None</li>
            @endforelse
        </ul>
    @else
        <input type="hidden" name="{{ RequirementRows::DRAWN }}" value="1">
        @if ($requirementsFault !== null)
            <div class="invalid-feedback d-block mb-2" id="{{ $form }}-requirements-error">{{ $requirementsFault }}</div>
        @endif
        <x-repeater :name="RequirementRows::FIELD" thing="requirement" :rows="RequirementRows::rows($certification === null ? [] : $certification->requirements, $typed, (array) old(RequirementRows::FIELD, []))" :blank="RequirementRows::BLANK" row="admin.certifications.requirementRow" testid="requirementRow"
                    :with="['form' => $form, 'faults' => $faults, 'agreements' => $agreements]" />
    @endif
</fieldset>
