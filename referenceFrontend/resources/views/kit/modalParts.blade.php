{{--
    The modal and the "are you sure" box on the component page (kit/parts.blade.php), in each state. With
    script, the first button opens a sample form's own page (/components/modal) in the modal: it can be
    refused (leave the name empty), saved, closed with Cancel, Escape or Back, and seen filling a phone's
    screen. Then each part as it is drawn without script: a form's own page, plain and refused, and the
    box, closed and open. Nothing here is kept. The opening link and the box are marked as answered by a
    page drawn whole (data-mh-page), the way a form that is a page by the rules is answered, so the
    modal's whole-page answer can be seen here; the answers that act in place are on the page of the
    parts that act in place (/components/inPlace).
--}}
@php
    $sampleDone = app(\App\Services\Admin\AdminFeedback::class)->notice();
@endphp
<section class="mh-kit-part" aria-labelledby="modalTitle" data-testid="modal">
    <h2 class="mh-kit-part__title" id="modalTitle">Adding and editing in a modal</h2>
    <p class="mh-kit-part__line">A form's own page, shown over the page it was opened from. With JavaScript disabled the button opens the page itself.</p>
    @if ($sampleDone !== null)
        <div class="alert alert-success" role="status" data-testid="done">{{ $sampleDone }}</div>
    @endif
    <div class="btn-list mb-3">
        <a class="btn btn-primary" href="{{ route('kit.modal') }}" data-mh-modal data-testid="openSampleForm" data-mh-page>Open a sample form</a>
        <x-confirm-action id="sampleConfirm" testid="sampleConfirm" label="Remove the sample" title="Remove the sample?" confirm="Remove it" :action="route('kit.modal.save')" page>
            <x-slot:fields><input type="hidden" name="name" value="The sample"></x-slot:fields>
            <p>The sample is removed for good.</p>
        </x-confirm-action>
    </div>
    <div class="mh-kit-samples">
        <div class="mh-kit-sample">
            <h3 class="mh-kit-sample__title">A form's own page</h3>
            <x-modal-page title="Change the sample" id="sampleFormPlain" level="4" save="Save the change" :back="route('kit.components')" :action="route('kit.modal.save')">
                <x-slot:line>For Sample Person</x-slot:line>
                <div class="mb-3">
                    <label class="form-label" for="sampleFormPlain-name">Name</label>
                    <input type="text" class="form-control" id="sampleFormPlain-name" name="name" value="Sample Person" autocomplete="off">
                </div>
            </x-modal-page>
        </div>
        <div class="mh-kit-sample">
            <h3 class="mh-kit-sample__title">Refused, in the server's words</h3>
            <x-modal-page title="Change the email address" id="sampleFormRefused" level="4" save="Save the change" :back="route('kit.components')" :action="route('kit.modal.save')" :refusal="$refusal">
                <div class="mb-3">
                    <label class="form-label" for="sampleFormRefused-email">Email address</label>
                    <input type="email" class="form-control is-invalid" id="sampleFormRefused-email" name="email" value="someone" autocomplete="off" aria-invalid="true" aria-describedby="sampleFormRefused-email-error">
                    <div class="invalid-feedback d-block" id="sampleFormRefused-email-error">This is not an email address.</div>
                </div>
            </x-modal-page>
        </div>
        <div class="mh-kit-sample">
            <h3 class="mh-kit-sample__title">Are you sure, opened in place</h3>
            <x-confirm-action id="sampleConfirmOpen" testid="sampleConfirmOpen" level="4" label="End the role" title="End the role?" confirm="End it" :action="route('kit.modal.save')" open page>
                <x-slot:fields><input type="hidden" name="name" value="The sample"></x-slot:fields>
                <p class="mb-0">Sample Person loses what the role gives immediately.</p>
            </x-confirm-action>
        </div>
    </div>
</section>
