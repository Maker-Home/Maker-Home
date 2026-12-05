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
        <x-alert tone="success" data-testid="done">{{ $sampleDone }}</x-alert>
    @endif
    <div class="btn-list mb-3">
        <x-button variant="primary" :href="route('kit.modal')" modal testid="openSampleForm" data-mh-page>Open a sample form</x-button>
        <x-confirm-action id="sampleConfirm" testid="sampleConfirm" label="Remove the sample" title="Remove the sample?" confirm="Remove it" :action="route('kit.modal.save')" page>
            <x-slot:fields><input type="hidden" name="name" value="The sample"></x-slot:fields>
            <p>The sample is removed for good.</p>
        </x-confirm-action>
    </div>
    <div class="mh-kit-samples">
        <div class="mh-kit-sample">
            <h3 class="mh-kit-sample__title">A form's own page</h3>
            <x-modal-page title="Change the sample" id="sampleFormPlain" level="4" save="Save" :back="route('kit.components')" :action="route('kit.modal.save')">
                <x-slot:line>For Sample Person</x-slot:line>
                <x-field form="sampleFormPlain" field="name" label="Name" width="long" value="Sample Person" autocomplete="off" />
            </x-modal-page>
        </div>
        <div class="mh-kit-sample">
            <h3 class="mh-kit-sample__title">Refused, in the server's words</h3>
            <x-modal-page title="Change the email address" id="sampleFormRefused" level="4" save="Save" :back="route('kit.components')" :action="route('kit.modal.save')" :refusal="$refusal">
                <x-field form="sampleFormRefused" field="email" label="Email address" type="email" width="long" value="someone" autocomplete="off" error="This is not an email address." />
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
