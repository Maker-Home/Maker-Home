{{--
    Whom a discount code applies to, for its page and the new code's page (PAY-17, MEM-23): $form the form's
    name, $affiliationTypes the affiliation types not retired by id, $affiliationTypeId the type it is limited to now, or ''
    for anyone, with $affiliationTypeName its name where that type is retired and so not offered, and $byItself
    whether it applies by itself. Eligible affiliations is "Anyone" then each type; Applies by itself says
    that anyone with the affiliation gets it with no code typed and that it has no number of uses, which the uses fields of its
    limits disable for. Where $off is true each is drawn disabled with the kit's sentence.
--}}
@php
    $off = ($off ?? false) === true;
    $options = ['' => 'Anyone', ...$affiliationTypes];
    if ($affiliationTypeId !== '' && ! isset($options[$affiliationTypeId])) {
        $options[$affiliationTypeId] = ($affiliationTypeName ?? 'A retired type').' (retired)';
    }
@endphp
<x-field :form="$form" :faults="$faults" field="affiliationTypeId" label="Eligible affiliations" type="select" :options="$options" :value="$affiliationTypeId" testid="affiliationTypeId" :no-permission="$off" />
<x-field :form="$form" :faults="$faults" field="appliesByItself" label="Applies by itself" type="checkbox" value="1" :checked="$byItself" hint="Anyone with the affiliation gets it with no code typed. It has no number of uses." testid="appliesByItself" :no-permission="$off" />
