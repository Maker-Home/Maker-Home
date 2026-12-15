{{--
    Where a document is shown (CNT-1): the menu's tick, as New document, a link's and a text's Edit and
    Publish version write it. $form is the form's name, as its refusal names it, $input what the form holds
    (DocumentInput), $managesIt whether the person's roles manage the document
    (App\Http\Controllers\Admin\Documents\DocumentScreen::managesIt()), and $inCard, true where not given,
    whether a card's heading names it already, so its legend is for a screen reader alone. Where the roles do
    not manage it, the group is drawn disabled with the kit's sentence and nothing of it is sent. Its hidden "0" stands before the tick, so an
    unticked box is sent as no, told apart from a group not sent. After a refusal the tick sent is put back.
--}}
@use('App\Http\Controllers\Admin\Documents\DocumentInput')
@use('App\Support\Kit\NoPermission')
@php($inMenu = $faults->form === $form ? old(DocumentInput::IN_MENU, $input->inMenu ? '1' : '0') === '1' : $input->inMenu)
<fieldset @class(['mb-0' => $inCard ?? true, 'mb-3' => ! ($inCard ?? true)]) @disabled(! $managesIt) data-testid="menuGroup">
    <legend @class(['form-label', 'visually-hidden' => $inCard ?? true])>Where it is shown</legend>
    @if (! $managesIt)
        <div class="form-hint mb-2" data-testid="menuNoPermission">{{ NoPermission::WORDS }}</div>
    @endif
    <input type="hidden" name="{{ DocumentInput::IN_MENU }}" value="0">
    <x-field field="inMenu" :name="DocumentInput::IN_MENU" id="documentInMenu" label="Show it in the menu" type="checkbox" value="1" :checked="$inMenu" hint="Members find it on Documents and links in their menu. Left off, it is still read at its own address." testid="documentInMenu" />
</fieldset>
