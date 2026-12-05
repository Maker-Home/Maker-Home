{{--
    The two parts of a paper form of a person under 18 (docs/design.md AGR-8), drawn inside the forms that
    record paper (admin.people.paperSignature, portal.onboarding.paperSignature): "The member's signature",
    the name the person wrote, and "A parent or guardian's signature", a guardian on record chosen among
    $guardians or one not on record, with the name they wrote. Either part may be left empty, where the
    paper carries only the other. $form is the form's name on its page; what was entered comes back after
    a refusal of this form, at the field the refusal names. The form marks itself a minor's with the field
    `minor`, so its press sends the two parts.
--}}
<input type="hidden" name="minor" value="1">
<fieldset class="mb-3" data-testid="paperMemberPart">
    <legend class="form-label fw-bold">The member's signature</legend>
    <x-field :form="$form" :faults="$faults" field="nameAsSigned" label="Name as signed" width="long" hint="As it is written on the paper. Leave it empty where only a parent or guardian signed." autocomplete="off" testid="nameAsSigned" />
</fieldset>
<fieldset class="mb-3" data-testid="paperGuardianPart">
    <legend class="form-label fw-bold">A parent or guardian's signature</legend>
    <x-field :form="$form" :faults="$faults" field="guardianPersonId" label="Parent or guardian" type="select" testid="guardianPersonId"
             :options="['' => 'Not on record'] + collect($guardians)->mapWithKeys(static fn ($guardian): array => [$guardian->id => $guardian->name])->all()" />
    <x-field :form="$form" :faults="$faults" field="guardianNameAsSigned" label="Name as signed" width="long" hint="As it is written on the paper. Leave it empty where the member signed alone." autocomplete="off" testid="guardianNameAsSigned" />
</fieldset>
