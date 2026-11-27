{{--
    The required tick box above the full name on a page that signs an agreement for an adult
    (App\Support\Portal\AgreementTick): "I have read this and I agree." $form is the form's name on its
    page; $agreeLabel, where given, is said in place of those words. The box is marked when its form was refused
    for it, and is put back ticked after a refusal of the same form for anything else.
--}}
@use('App\Support\Portal\AgreementTick')
<div class="mb-3">
    <x-field :form="$form" :faults="$faults" :field="AgreementTick::FIELD" :label="$agreeLabel ?? AgreementTick::LABEL" type="checkbox" :value="AgreementTick::TICKED" required testid="agreementTick" />
</div>
