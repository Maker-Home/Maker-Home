{{--
    The field that takes an access card's number (docs/design.md ACC-6, ACC-18), the one every form that
    assigns a card draws: an admin's Assign card and Replace, and onboarding's Assign card. $form is the
    form's name on its page, which names the field's id and reads the refusal's words for `number`; $hint
    is the line under it. The number is a member's secret (App\Support\SecretFields::CARD_NAMES): the field
    is always drawn empty, even after a refusal, the browser is asked to keep nothing of it, and it
    is focused, so a desk's card reader types the number into it and its Enter sends the form.
--}}
@use('App\Http\Controllers\Admin\People\AssignAccessCard')
<x-field field="number" :name="AssignAccessCard::NUMBER" :id="$form.'-number'" :error="$faults->fieldFor($form, 'number')" value="" label="Card number" width="medium" required :hint="$hint" testid="cardNumber"
         autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" maxlength="64" autofocus />
