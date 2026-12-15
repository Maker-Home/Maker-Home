{{--
    New session's first step, the pick (App\Http\Controllers\Admin\Sessions\ShowNewSession, docs/design.md
    EVT-1, W-39 step 1): under the record head (<x-record-head>, the part #eventHead) with Back alone to the
    list ($steps), the title New session, Next where Create stands on the second step, drawn disabled with
    $saveWhyOff where the person may not make a session, and neither More nor Discard. The line under the head
    says that a session belongs to a program, what the program holds and what the next page asks. Its form
    (POST to admin.sessions.pick, sent as a page and as a file for a new program's picture) carries the
    idempotency key a new program is made with ($programKey) and, for Book an area, `hold`; it holds one card,
    Program: the combobox over the programs with New program… its last row, which unfolds the new program's
    fields on this page, Registration among them (admin.sessions.facts, parts `program` and `newProgram`).
    A refusal of the program, or of the form before anything is sent, is drawn above the card in the server's
    words, at its field where it names one, with what was typed and the picture asked for again.
--}}
@use('App\Http\Controllers\Admin\Sessions\PickSessionProgram')
@use('App\Support\Admin\Sessions\SessionDetailsDrawn')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@php
    $form = PickSessionProgram::FORM;
    $refusal = $faults->refusalFor($form);
    $values = ['programId' => $programChosen ?? '', 'registration' => \App\ApiClient\SessionRegistration::Here->value, 'agreementsAsked' => '1'];
    $now = SessionDetailsDrawn::now(request(), $faults, $form, true, $values);
    $currency = $organization->organization()?->currency;
@endphp
<x-layouts.admin title="New session">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/orderRows.js?v={{ (int) filemtime(public_path('assets/orderRows.js')) }}" defer></script>
        <script src="/assets/seatLimits.js?v={{ (int) filemtime(public_path('assets/seatLimits.js')) }}" defer></script>
        <script src="/assets/pillsField.js?v={{ (int) filemtime(public_path('assets/pillsField.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        @include('admin.documents.editorAssets')
    </x-slot:scripts>
    <x-record-head title="New session" :steps="$steps" part="eventHead" :form="PickSessionProgram::FORM_ID" save="Next" :save-why-off="$saveWhyOff" :changed="$faults->form === $form" />
    <div class="mh-record">
        <p class="text-secondary mh-record__line" data-testid="pickLine">A session belongs to a program. The program holds what every session of it shares: its name, description, picture, categories, who can come, how people register, prices and seats. The next page shows those and asks what is this session's own: when and where it runs, how people register, how they get in, and who teaches it.</p>
        <form id="{{ PickSessionProgram::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.sessions.pick') }}" enctype="multipart/form-data"
              data-mh-file-not-arrived="{{ app(\App\Support\Kit\FileUploads::class)->notArrived() }}" data-mh-page data-testid="pickForm">
            @csrf
            @if ($hold)
                <input type="hidden" name="hold" value="1">
            @endif
            @if ($refusal !== null)
                <div class="mh-record__refusal" data-testid="pickRefused"><x-refusal :refusal="$refusal" /></div>
            @endif
            <fieldset @disabled($saveWhyOff !== null) class="mh-record__fields" data-testid="pickFields">
                <x-card title="Program" id="pickProgramTitle" testid="programCard" :level="2">
                    @include('admin.sessions.facts', [
                        'parts' => ['program', 'newProgram'],
                        'form' => $form, 'faults' => $faults, 'values' => $values, 'now' => $now, 'session' => null, 'programKey' => $programKey,
                        'newWhoCanCome' => $newWhoCanCome, 'itemRows' => $itemRows, 'itemsWhyOff' => $itemsWhyOff, 'currency' => $currency ?? '', 'privateOffered' => false,
                    ])
                    @if ($saveWhyOff !== null)
                        <div class="form-hint" data-testid="pickNoPermission">{{ $saveWhyOff }}</div>
                    @endif
                </x-card>
            </fieldset>
        </form>
    </div>
</x-layouts.admin>
