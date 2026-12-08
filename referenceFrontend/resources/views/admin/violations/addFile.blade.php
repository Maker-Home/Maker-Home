{{--
    The form that adds a file to a violation (App\Http\Controllers\Admin\Violations\ShowAddViolationFile, VIO-2):
    one file field, a picture or a PDF, which sends $fileKey once; a refusal is drawn in the API's words where
    the box draws one, and beside the field where it names the field. A form's own page (<x-modal-page>), sent as
    multipart form data, which Add file on the violation's card Files opens where the browser runs no script; its
    save redraws the card and the head. It carries the list the violation's page was opened from ($fromList).
--}}
@use('App\Http\Controllers\Admin\Violations\AddViolationFile')
@use('App\Http\Controllers\Admin\Violations\ShowAddViolationFile')
@use('App\Http\Controllers\Admin\Violations\ShowViolation')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin :title="ShowAddViolationFile::TITLE" width="reading">
    <x-modal-page operation="addViolationFile" :title="ShowAddViolationFile::TITLE" id="violationFile" testid="addViolationFileForm" save="Add file" files :refusal="$faults->refusalFor(ShowViolation::FILE_FORM)"
                  :back="route('admin.violations.show', ['violationId' => $violationId, ...$fromList])" :action="route('admin.violations.files.add', ['violationId' => $violationId, ...$fromList])">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $fileKey }}">
        <x-field id="violation-file" :field="AddViolationFile::FILE_FIELD" label="File" type="file" accept="image/jpeg,image/png,image/webp,application/pdf" required testid="violationFileField" :error="$faults->fieldFor(ShowViolation::FILE_FORM, AddViolationFile::FILE_FIELD)"
                 hint="A picture or a PDF. A violation holds up to ten." />
    </x-modal-page>
</x-layouts.admin>
