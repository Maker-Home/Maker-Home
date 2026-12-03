{{--
    Whom a discount code applies to, for its page and the new code's page (PAY-17, MEM-23): $form the form's
    name, $proofTypes the types of proof not retired by id, $proofTypeId the type it is limited to now, or ''
    for anyone, with $proofTypeName its name where that type is retired and so not offered, and $byItself
    whether it applies by itself. Limited to holders of is "Anyone" then each type; Applies by itself says
    that holders get it with no code typed and that it has no number of uses, which the uses fields of its
    limits disable for. Where $off is true each is drawn disabled with the kit's sentence.
--}}
@php
    $off = ($off ?? false) === true;
    $options = ['' => 'Anyone', ...$proofTypes];
    if ($proofTypeId !== '' && ! isset($options[$proofTypeId])) {
        $options[$proofTypeId] = ($proofTypeName ?? 'A retired type').' (retired)';
    }
@endphp
<x-field :form="$form" :faults="$faults" field="proofTypeId" label="Limited to holders of" type="select" :options="$options" :value="$proofTypeId" testid="proofTypeId" :no-permission="$off" />
<x-field :form="$form" :faults="$faults" field="appliesByItself" label="Applies by itself" type="checkbox" value="1" :checked="$byItself" hint="Holders get it with no code typed. It has no number of uses." testid="appliesByItself" :no-permission="$off" />
