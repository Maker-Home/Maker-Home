{{--
    The form that publishes a new version of an agreement
    (App\Http\Controllers\Admin\Agreements\ShowPublishAgreementVersion, AGR-1, AGR-3, W-18): its text, which
    starts as $currentText, the text people sign now, whether everyone must sign again and by which day,
    no earlier than $tomorrow (admin.agreements.signAgain), and whether signatures expire
    (admin.agreements.expires), which starts as $agreement says now, so with "no" chosen where they never
    expire. $idempotencyKey is the key the form sends, so a second press publishes no second version. It is
    a form's own page (<x-modal-page>): the list opens it in a modal, and it is a page of its
    own with script off.
--}}
@use('App\Http\Controllers\Admin\Agreements\PublishAgreementVersion')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = PublishAgreementVersion::FORM;
    $next = $agreement->currentVersion->number + 1;
    $title = 'Publish a new version of '.$agreement->name;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="$title" id="agreementVersion" testid="agreementVersionForm" :save="'Publish version '.$next"
                  :back="route('admin.agreements.index')" :action="route('admin.agreements.publish', ['agreementKey' => $agreement->key])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>It takes effect immediately, and people sign it from then on.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @include('admin.shared.field', ['form' => $form, 'field' => 'text', 'name' => 'text', 'label' => 'Text', 'type' => 'textarea', 'rows' => 12, 'required' => true, 'value' => $currentText, 'hint' => 'Starts as the text people sign now. Exactly what people sign. Each line is a paragraph.'])
        @include('admin.agreements.signAgain', ['form' => $form, 'tomorrow' => $tomorrow])
        @include('admin.agreements.expires', ['form' => $form, 'days' => $agreement->signatureLifetimeDays])
    </x-modal-page>
</x-layouts.admin>
