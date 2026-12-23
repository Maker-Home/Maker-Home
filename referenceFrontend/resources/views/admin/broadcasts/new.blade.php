{{--
    New broadcast, a new record's page that is its form, whose Create leads to the new broadcast's page (MSG-4,
    MSG-5). $steps is the way back, $saveWhyOff why Create is drawn disabled, $lists and $transports
    what the fields choose from, and $idempotencyKey the key the form sends, so a second press makes no second
    broadcast. Create can be pressed from the start; the line over the fields says the broadcast is kept as a
    draft until Send is pressed on its page, and a refusal is drawn at the top of the form with each field it
    names marked and what was typed kept.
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
