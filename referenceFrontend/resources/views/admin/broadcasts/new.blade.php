{{--
    New broadcast (App\Http\Controllers\Admin\Broadcasts\ShowBroadcastForm, MSG-4, MSG-5, D317), a new record's page
    that is its form: the record head (<x-record-head>, the part #broadcastNewHead) with Back alone to Broadcasts
    ($steps), Create where Save stands, the links to its two sections, and no More and no Discard; its button can
    be pressed from the start. Where the person may not make broadcasts ($saveWhyOff) the fields and Create are
    drawn disabled with the kit's words.

    The form (#broadcastNewForm) is sent as a page (data-mh-page) to admin.broadcasts.store, and Create leads to
    the new broadcast's page. It carries $idempotencyKey, so a second press makes no second broadcast, and the
    line that it is kept as a draft and nothing is sent until Send is pressed on its page. Its sections are the
    broadcast's own fields (admin.broadcasts.fields), Message and Send to, empty, choosing from $lists and
    $transports. A refusal is drawn at the top of the form, each field it names marked, with what was typed kept.
--}}
@use('App\Http\Controllers\Admin\Broadcasts\SaveBroadcast')
@use('App\Http\Controllers\Admin\Broadcasts\ShowBroadcastForm')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = SaveBroadcast::FORM;
    $refusal = $faults->refusalFor($form);
@endphp
<x-layouts.admin :title="ShowBroadcastForm::TITLE">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/pillsField.js?v={{ (int) filemtime(public_path('assets/pillsField.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="ShowBroadcastForm::TITLE" :steps="$steps" :form="ShowBroadcastForm::FORM_ID" save="Create" :save-why-off="$saveWhyOff" part="broadcastNewHead" :changed="$faults->form === $form"
                   :sections="['broadcastMessageSection' => 'Message', 'broadcastSendToSection' => 'Send to']" />
    <div class="mh-record">
        <form id="{{ ShowBroadcastForm::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.broadcasts.store') }}" data-mh-page data-testid="broadcastForm">
            @csrf
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            <p class="text-secondary mh-record__line" data-testid="broadcastLine">It is kept as a draft. Nothing is sent until you press Send on its page.</p>
            @if ($refusal !== null)
                <div class="mh-record__refusal" data-testid="broadcastRefused"><x-refusal :refusal="$refusal" /></div>
            @endif
            @if ($saveWhyOff !== null)
                <div class="form-hint mb-3" data-testid="broadcastNoPermission">{{ $saveWhyOff }}</div>
            @endif
            <fieldset @disabled($saveWhyOff !== null) class="mh-record__fields">
                @include('admin.broadcasts.fields', ['form' => $form, 'broadcast' => null, 'fieldsOpen' => $saveWhyOff === null, 'started' => false])
            </fieldset>
        </form>
    </div>
</x-layouts.admin>
