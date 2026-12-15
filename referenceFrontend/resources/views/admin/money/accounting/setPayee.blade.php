{{--
    Set vendor, or Set customer (App\Http\Controllers\Admin\Accounting\ShowSetAccountingPayee, QBO-4, W-150):
    the person's vendor, or customer, in the books, picked from the accounting plugin's list of vendors, or
    of customers ($list), by the kit's combobox, which searches it as a person types, drawn disabled with the
    kit's words for a person who may not read the plugin's lists. A refusal, as a vendor already another
    person's (takenByAnother), stands in the modal in the server's words. It is a form's own page
    (<x-modal-page>): a posting that waits on the page Accounting postings opens it in a modal, and its save
    redraws the list. Its address carries the list's ($kept), which its action keeps, and Cancel goes back to
    it ($back). It carries $idempotencyKey and the type. A refusal comes back here in the server's words.
--}}
@use('App\Http\Controllers\Admin\Accounting\SetAccountingPayee')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="createAccountingPayee" :title="$title" id="setAccountingPayee" testid="setAccountingPayeeForm" save="Set" :back="$back"
                  :action="route('admin.people.accountingPayees.create', ['personId' => $personId, ...$kept])" :refusal="$faults->refusalFor(SetAccountingPayee::FORM)">
        <x-slot:line>Every later posting of {{ $personName }} goes to the one picked here.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ SetAccountingPayee::TYPE }}" value="{{ $type }}">
        <x-combobox :source="route('admin.plugins.choices', ['pluginId' => $pluginId, 'list' => $list])" :value="SetAccountingPayee::REFERENCE" :name="SetAccountingPayee::NAME"
                    :label="ucfirst($type)" method="post" before="rows" :fewest="1" width="long" operation="listPluginSettingChoices" :form="SetAccountingPayee::FORM" :field="SetAccountingPayee::REFERENCE"
                    :hint="'Pick the '.$type.' in '.$pluginName.'.'" id="setAccountingPayeePick" testid="payeePick" />
    </x-modal-page>
</x-layouts.admin>
