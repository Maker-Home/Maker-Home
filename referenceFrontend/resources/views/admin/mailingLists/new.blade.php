{{--
    New mailing list (App\Http\Controllers\Admin\MailingLists\ShowMailingListForm, MSG-3, D317), a new record's page
    that is its form: the record head (<x-record-head>, the part #mailingListNewHead) with Back alone to Mailing
    lists ($steps), Create where Save stands, and no More and no Discard; its button can be pressed from the
    start. Where the person may not make a list ($saveWhyOff) the fields and Create are drawn disabled with the
    kit's words. It is one section, Mailing list, so the head draws no links: the list's fields
    (admin.mailingLists.fields), with $sets and $records for a computed list. The form (#mailingListNewForm) is
    sent as a page (data-mh-page), since its answer is the new list's page, and carries $idempotencyKey, the key
    its save sends, so a second press makes no second list. A refusal is drawn at the top of the form, and each
    field it names is marked, with what was typed kept.
--}}
@use('App\Http\Controllers\Admin\MailingLists\SaveMailingList')
@use('App\Http\Controllers\Admin\MailingLists\ShowMailingListForm')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = SaveMailingList::FORM;
    $refusal = $faults->refusalFor($form);
@endphp
<x-layouts.admin :title="ShowMailingListForm::TITLE">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="ShowMailingListForm::TITLE" :steps="$steps" :form="ShowMailingListForm::FORM_ID" save="Create" :save-why-off="$saveWhyOff" part="mailingListNewHead" :changed="$faults->form === $form" />
    <div class="mh-record">
        <form id="{{ ShowMailingListForm::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.mailingLists.add') }}" data-mh-page data-testid="mailingListForm">
            @csrf
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            @if ($refusal !== null)
                <div class="mh-record__refusal" data-testid="mailingListRefused"><x-refusal :refusal="$refusal" /></div>
            @endif
            <fieldset @disabled($saveWhyOff !== null) class="mh-record__fields">
                <x-record-section id="mailingListNewSection" title="Mailing list" card testid="sectionMailingList">
                    @if ($saveWhyOff !== null)
                        <div class="form-hint mb-3" data-testid="mailingListNoPermission">{{ $saveWhyOff }}</div>
                    @endif
                    @include('admin.mailingLists.fields', ['form' => $form, 'list' => null, 'sets' => $sets, 'records' => $records])
                </x-record-section>
            </fieldset>
        </form>
    </div>
</x-layouts.admin>
