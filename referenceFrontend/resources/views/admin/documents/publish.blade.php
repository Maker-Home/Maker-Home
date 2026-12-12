{{--
    Publish version N of an agreement (App\Http\Controllers\Admin\Documents\ShowPublishDocumentVersion,
    App\Http\Controllers\Admin\Documents\DocumentForm::drawPublish(), AGR-1, AGR-3), an act's page under the
    record head: "Publish version N of" and the agreement's title, Back alone to the document by its title
    ($steps, keeping the list the document's page was opened from), and the act's button, Publish version N,
    with no More and no Discard, drawn disabled with $saveWhyOff where the document says the person may not
    publish it. Its line says the version takes effect at once. It is a page of its own, not a field of the
    document's page, since a version of an agreement takes effect at once, may ask everyone to sign again,
    and cannot be taken back.

    Its form (#documentForm, sent as a page and as multipart form data to admin.documents.versions.store,
    with the document's version tag $etag and the idempotency key $idempotencyKey) is one section: the card
    Text, with Type (Text or PDF, starting at the document's own or, after a refusal, at the one sent),
    Title, and the text with its editor and Preview (admin.documents.textFields) while Text is chosen or the
    PDF file while PDF is, which is never put back after a refusal, as its hint says; beside it the card
    Signing again (admin.documents.signAgain), whether everyone who signed an earlier version must sign this
    one, and by which day, no earlier than $tomorrow. Where it is shown is a field of the agreement's own
    page. Where someone else changed the document since, the refusal is drawn in the server's words
    with "Open the current version", which opens the document's page in a new tab, and what was typed is put
    back with the tag it was sent with.
--}}
@use('App\Http\Controllers\Admin\Documents\DocumentForm')
@use('App\Http\Controllers\Admin\Documents\DocumentInput')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = DocumentForm::FORM;
    $next = $document->version + 1;
    $chosenType = $faults->form === $form ? old(DocumentInput::BODY_TYPE, $input->bodyType) : $input->bodyType;
    $chosenType = $chosenType === DocumentInput::PDF ? DocumentInput::PDF : DocumentInput::TEXT;
    $pdfFault = $faults->fieldFor($form, DocumentInput::PDF) ?? $faults->fieldFor($form, DocumentInput::PDF_BASE64);
    $address = static fn (string $fileId): string => route('admin.documents.file', ['documentId' => $document->id, 'fileId' => $fileId]);
    $refusal = $faults->refusalFor($form);
@endphp
<x-layouts.admin :title="'Publish version '.$next.' of '.$document->title">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        @include('admin.documents.editorAssets')
    </x-slot:scripts>
    <x-record-head :title="'Publish version '.$next.' of '.$document->title" :steps="$steps" :form="DocumentForm::FORM_ID" :save="'Publish version '.$next" :save-why-off="$saveWhyOff" part="publishHead" :changed="$faults->form === $form" />
    <div class="mh-record">
        <p class="text-secondary mh-record__line" data-testid="publishLine">It takes effect immediately, and people sign it from then on.</p>
        <form id="{{ DocumentForm::FORM_ID }}" class="mh-record__form" method="post" enctype="multipart/form-data" data-mh-page data-testid="publishForm"
              action="{{ route('admin.documents.versions.store', ['documentId' => $document->id, ...$fromList]) }}"
              data-mh-file-not-arrived="{{ app(\App\Support\Kit\FileUploads::class)->notArrived() }}">
            @csrf
            <x-record-tag :etag="$etag" />
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            @if ($refusal !== null)
                <div class="mh-record__refusal" data-testid="documentRefused"><x-refusal :refusal="$refusal" /></div>
                @if (in_array($refusal->knownCode(), [\App\ApiClient\RefusalCode::ChangedSinceRead, \App\ApiClient\RefusalCode::IfMatchNeeded], true))
                    <p class="mb-3"><a href="{{ route('admin.documents.show', ['documentId' => $document->id]) }}" target="_blank" rel="noopener" data-testid="openCurrentVersion">Open the current version</a></p>
                @endif
            @endif
            @if ($saveWhyOff !== null)
                <div class="form-hint mb-3" data-testid="publishNoPermission">{{ $saveWhyOff }}</div>
            @endif
            <fieldset @disabled($saveWhyOff !== null) class="mh-record__fields">
                <x-record-section id="publishVersion" :title="'Version '.$next" testid="sectionVersion">
                    <x-card title="Text" id="publishTextTitle" testid="pageBody" :level="3">
                        <x-choices class="mb-3" :name="DocumentInput::BODY_TYPE" :id="$form.'-bodyType'" label="Type" :value="$chosenType" testid="bodyType"
                                   :choices="[DocumentInput::TEXT => 'Text', DocumentInput::PDF => 'PDF']" />
                        <x-field :form="$form" :faults="$faults" :field="DocumentInput::TITLE" :name="DocumentInput::TITLE" label="Title" width="long" :value="$input->title" required autocomplete="off" />
                        <x-fits :when="DocumentInput::BODY_TYPE.':'.DocumentInput::PDF" :current="$chosenType">
                            <x-field :form="$form" :faults="$faults" field="pdf" :name="DocumentInput::PDF" :id="$form.'-pdf'" label="PDF file" type="file" accept="application/pdf" :error="$pdfFault" hint="A PDF, up to 5 MB. If the form comes back, choose the file again." testid="pdfFile" />
                        </x-fits>
                        <x-fits :when="DocumentInput::BODY_TYPE.':'.DocumentInput::TEXT" :current="$chosenType" data-testid="documentText">
                            @include('admin.documents.textFields', ['form' => $form])
                        </x-fits>
                    </x-card>
                    <x-slot:side>
                        <x-card title="Signing again" id="publishSignAgainTitle" testid="signAgainCard" :level="3">
                            @include('admin.documents.signAgain', ['form' => $form, 'tomorrow' => $tomorrow])
                        </x-card>
                    </x-slot:side>
                </x-record-section>
            </fieldset>
        </form>
    </div>
</x-layouts.admin>
