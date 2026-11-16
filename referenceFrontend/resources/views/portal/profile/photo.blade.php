{{--
    The form that adds or replaces the person's photo (App\Http\Controllers\Portal\Profile\ShowPhotoForm):
    a form's own page (<x-modal-page>, sent as a file), which the profile opens in a modal over itself.
    One field that chooses a picture and one button. A refusal comes back here in the API's words.
--}}
@use('App\Http\Controllers\Portal\Profile\SetPhoto')
@use('App\Http\Controllers\Portal\Profile\ShowPhotoForm')
@php
    $fault = $faults->refusalFor(SetPhoto::FORM);
@endphp
<x-layouts.portal :title="ShowPhotoForm::TITLE" width="reading">
    <x-modal-page :title="ShowPhotoForm::TITLE" id="photo" testid="photoForm" save="Save the photo" method="put" files
                  :back="$back" :action="$action" :refusal="$fault"
                  line="It replaces the photo you have. Others see it in the directory only if you choose so there.">
        <div class="mb-0">
            <label class="form-label" for="photo-file">Picture</label>
            <input type="file" @class(['form-control', 'is-invalid' => $fault !== null]) id="photo-file" name="{{ SetPhoto::FILE_FIELD }}"
                   accept="image/png,image/jpeg,image/gif,image/webp" aria-describedby="photo-file-hint" @if ($fault !== null) aria-invalid="true" @endif>
            <div class="form-hint" id="photo-file-hint">A PNG, JPEG, GIF or WebP picture.</div>
        </div>
    </x-modal-page>
</x-layouts.portal>
