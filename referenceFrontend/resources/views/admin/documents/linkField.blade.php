{{--
    The web address of a document that is a link (CNT-7), as New document and a link's Edit write it: $form
    is the form's name, as its refusal names it, $input what the form holds (DocumentInput), and $required
    whether it must be given, as it must where the document is a link already. The server's refusal of the
    address is drawn at the field in its words.
--}}
@use('App\Http\Controllers\Admin\Documents\DocumentInput')
<x-field :form="$form" :faults="$faults" :field="DocumentInput::LINK_ADDRESS" :name="DocumentInput::LINK_ADDRESS" label="Web address" width="long" :value="$input->linkAddress" :required="$required" hint="It starts with http:// or https://, and opens in a new tab." autocomplete="off" maxlength="2000" testid="linkAddress" />
