{{--
    The form that gives the payment company's own id for the charge of a payment the import brought
    (App\Http\Controllers\Admin\Money\Payments\ShowProviderReferenceForm, PAY-10, D217): $payment is the
    payment. It asks the charge's id, and carries the payment's version tag as the form was drawn
    (App\Support\Admin\RecordTags) and where the payment's page was opened from. After a refusal it offers
    to refund the payment at the company and record that here. A form's own page (<x-modal-page>), which
    Check a charge on the payment's card Refund from here opens in a modal; its save redraws the payment's
    acts (ShowPayment::ACTS). The API asks a recent reauthentication.
--}}
@use('App\Http\Controllers\Admin\Money\Payments\ShowProviderReferenceForm')
@use('App\Http\Controllers\Admin\Money\Payments\ShowPayment')
@use('App\Support\Admin\Lists\OpenedFrom')
@use('App\Support\Admin\RecordTags')
@php
    $form = ShowPayment::PROVIDER_REFERENCE_FORM;
    $kept = OpenedFrom::kept(request());
    $refusal = $faults->refusalFor($form);
@endphp
<x-layouts.admin :title="ShowProviderReferenceForm::TITLE" width="reading">
    <x-modal-page operation="setPaymentProviderReference" :title="ShowProviderReferenceForm::TITLE" id="providerReference" testid="providerReferenceForm" save="Check this charge"
                  :back="route('admin.payments.show', ['paymentId' => $payment->id, ...$kept])" :action="route('admin.payments.providerReference', ['paymentId' => $payment->id, ...$kept])" :refusal="$refusal">
        <x-slot:line>Copy the charge's ID from the payment company's dashboard. You may be asked to confirm it is you.</x-slot:line>
        @foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <x-record-tag :etag="RecordTags::forForm(request(), $form, $payment->etag)" />
        <x-field :form="$form" :faults="$faults" field="providerReference" label="Charge ID" width="long" value="" required />
        @if ($refusal !== null)
            <p data-testid="providerReferenceExternal">You can also refund it on the payment company's dashboard and <a href="{{ route('admin.payments.externalRefund', ['paymentId' => $payment->id, ...$kept]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Money\Payments\ShowPayment::ACTS }}">record it here</a>.</p>
        @endif
    </x-modal-page>
</x-layouts.admin>
