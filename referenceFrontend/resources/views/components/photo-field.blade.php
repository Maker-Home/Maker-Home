{{--
    The field that gives a photo of a person (docs/design.md MEM-13), the one part every form that takes
    such a photo draws: a file is chosen, or the picture is taken then with the device's camera. The file
    field (`id`, `name`, `label`), sent as a PNG, JPEG, GIF or WebP picture; `required` where the form
    needs it; `invalid` where the form's refusal is about it, and `error`, the words of a refusal of this
    field alone, drawn under it. Under the field, the part that takes a picture, drawn hidden and named for
    the tests by `testid`: public/assets/camera.js, which every page that draws this loads, shows it where
    the browser can take a picture and puts the picture taken into the field above, so the form sends it as
    it sends a chosen file. Take a picture opens a phone's own camera (`camera`: `user`, the one on the
    screen's side, or `environment`, the one on the back), or on a computer shows what the webcam sees,
    with Capture and Cancel; the picture taken is drawn, the preview, with Retake. With script off, or
    where the camera is refused, the field alone is there. The field is a picture field (`picture`, an
    App\Enums\PictureField, a person's photo unless the form says otherwise, whose limits it carries): where a picture chosen in it is longer than
    the kit draws a picture, or larger in bytes than the API takes, the same script makes it smaller before
    it is sent.
--}}
@props(['id', 'name', 'label', 'testid', 'required' => false, 'invalid' => false, 'error' => null, 'camera' => 'user', 'picture' => \App\Enums\PictureField::PersonPhoto])
@php
    $error = is_string($error) && $error !== '' ? $error : null;
    $invalid = $invalid || $error !== null;
@endphp
<div class="mb-0">
    <label @class(['form-label', 'required' => $required]) for="{{ $id }}">{{ $label }}</label>
    <input type="file" @class(['form-control', 'is-invalid' => $invalid]) id="{{ $id }}" name="{{ $name }}"
           accept="image/png,image/jpeg,image/gif,image/webp" aria-describedby="{{ $id }}-hint{{ $error !== null ? ' '.$id.'-error' : '' }}" @if ($required) required @endif @if ($invalid) aria-invalid="true" @endif
           data-mh-picture data-mh-picture-bytes="{{ $picture->mostBytes() }}" data-mh-picture-side="{{ $picture->longestSide() }}">
    <div class="form-hint" id="{{ $id }}-hint">A PNG, JPEG, GIF or WebP picture.</div>
    @if ($error !== null)
        <div class="invalid-feedback" id="{{ $id }}-error">{{ $error }}</div>
    @endif
</div>
<div class="mt-3" data-mh-camera="{{ $id }}" data-testid="{{ $testid }}" hidden>
    <input type="file" accept="image/*" capture="{{ $camera === 'environment' ? 'environment' : 'user' }}" data-mh-camera-shot tabindex="-1" aria-hidden="true" hidden>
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
