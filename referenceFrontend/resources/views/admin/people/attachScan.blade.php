{{--
    Attaching the scan of an agreement signed on paper that has none (App\Http\Controllers\Admin\People\ShowAttachScan,
    AGR-7): one field that chooses the file and one button. $back is the person's page and $action the
    address the scan is sent to. A refusal comes back here in the API's words. It is a form's own page
    (<x-modal-page>, sent as a file), which the person's page opens in a modal. It carries $etag, the
    version tag of the signature it was drawn with (App\Support\Admin\RecordTags).
--}}
@use('App\Http\Controllers\Admin\People\AttachScan')
@use('App\Http\Controllers\Admin\People\RecordPaperSignature')
@use('App\Http\Controllers\Admin\People\ShowAttachScan')
@php
    $scanFault = $faults->fieldFor(AttachScan::FORM, RecordPaperSignature::FILE_FIELD);
@endphp
<x-layouts.admin :title="ShowAttachScan::TITLE">
    <x-modal-page :title="ShowAttachScan::TITLE" id="attachScan" testid="attachScanForm" save="Attach it" method="put" files
                  :back="$back" :action="$action" :refusal="$faults->refusalFor(AttachScan::FORM)" :etag="$etag"
                  line="A scan is attached once and cannot be replaced.">
        <div class="mb-0">
            <label class="form-label required" for="attachScan-scan">Scan</label>
            <input type="file" @class(['form-control', 'is-invalid' => $scanFault !== null]) id="attachScan-scan" name="{{ RecordPaperSignature::FILE_FIELD }}" required
                   accept="application/pdf,image/jpeg,image/png" aria-describedby="attachScan-scan-hint{{ $scanFault !== null ? ' attachScan-scan-error' : '' }}" @if ($scanFault !== null) aria-invalid="true" @endif>
            <div class="form-hint" id="attachScan-scan-hint">A PDF, JPEG or PNG of the signed paper.</div>
            @if ($scanFault !== null)
                <div class="invalid-feedback" id="attachScan-scan-error">{{ $scanFault }}</div>
            @endif
        </div>
    </x-modal-page>
</x-layouts.admin>
