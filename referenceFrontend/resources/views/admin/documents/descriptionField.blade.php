{{--
    A document's description on its page (CNT-7): one line, under its title, saved by changeDocument with who
    can read it, so it writes no version. $form is the form's name; $input what the form holds
    (DocumentInput); $editable whether the person may change the document's properties ($fieldsOpen's
    `audience`), where not the field is drawn disabled, with the kit's sentence where the document is not
    deleted ($live).
--}}
@use('App\Http\Controllers\Admin\Documents\DocumentForm')
@use('App\Http\Controllers\Admin\Documents\DocumentInput')
<fieldset class="mb-0" @disabled(! $editable) data-testid="descriptionGroup">
    <legend class="visually-hidden">Description</legend>
    <x-field :form="$form" :faults="$faults" :field="DocumentInput::DESCRIPTION" :name="DocumentInput::DESCRIPTION" label="Description" width="long" :value="$input->description" :hint="DocumentForm::DESCRIPTION_HINT" :no-permission="! $editable && $live" autocomplete="off" testid="documentDescriptionField" />
</fieldset>
