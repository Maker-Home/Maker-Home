{{--
    The form that adds or replaces the person's photo (App\Http\Controllers\Portal\Profile\ShowPhotoForm):
    a form's own page (<x-modal-page>, sent as a file), which the profile opens in a modal over itself.
    One field that chooses a picture and one button. A refusal comes back here in the API's words.

    Under the field, the part that takes a picture with the device's camera (docs/design.md MEM-13, D296),
    drawn hidden: public/assets/camera.js, which this page and the profile load, shows it where the
    browser can take a picture, and puts the picture taken into the field above, so the form sends it as
    it sends a chosen file. Take a picture opens a phone's own camera through the field that asks for it,
    or on a computer shows what the webcam sees, with Capture and Cancel; the picture taken is drawn with
    Retake. With script off, or where the camera is refused, the field alone is there.
--}}
@use('App\Http\Controllers\Portal\Profile\SetPhoto')
@use('App\Http\Controllers\Portal\Profile\ShowPhotoForm')
@php
    $fault = $faults->refusalFor(SetPhoto::FORM);
@endphp
<x-layouts.portal :title="ShowPhotoForm::TITLE" width="reading">
    <x-slot:scripts>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="ShowPhotoForm::TITLE" id="photo" testid="photoForm" save="Save the photo" method="put" files
                  :back="$back" :action="$action" :refusal="$fault"
                  line="It replaces the photo you have. Others see it in the directory only if you choose so there.">
        <div class="mb-0">
            <label class="form-label" for="photo-file">Picture</label>
            <input type="file" @class(['form-control', 'is-invalid' => $fault !== null]) id="photo-file" name="{{ SetPhoto::FILE_FIELD }}"
                   accept="image/png,image/jpeg,image/gif,image/webp" aria-describedby="photo-file-hint" @if ($fault !== null) aria-invalid="true" @endif>
            <div class="form-hint" id="photo-file-hint">A PNG, JPEG, GIF or WebP picture.</div>
        </div>
        <div class="mt-3" data-mh-camera="photo-file" data-testid="photoCamera" hidden>
            <input type="file" accept="image/*" capture="user" data-mh-camera-shot tabindex="-1" aria-hidden="true" hidden>
            <button type="button" class="btn btn-outline-primary btn-sm" data-mh-camera-start>Take a picture</button>
            <div data-mh-camera-live hidden>
                <video class="img-fluid rounded mb-2" data-mh-camera-video aria-label="What your camera sees" muted playsinline></video>
                <div>
                    <button type="button" class="btn btn-primary btn-sm" data-mh-camera-capture>Capture</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-mh-camera-cancel>Cancel</button>
                </div>
            </div>
            <div data-mh-camera-taken hidden>
                <canvas class="img-fluid rounded mb-2" data-mh-camera-picture role="img" aria-label="The photo you took"></canvas>
                <div>
                    <button type="button" class="btn btn-outline-primary btn-sm" data-mh-camera-retake>Retake</button>
                </div>
            </div>
            <p class="form-hint mb-0" data-mh-camera-status role="status"></p>
        </div>
    </x-modal-page>
</x-layouts.portal>
