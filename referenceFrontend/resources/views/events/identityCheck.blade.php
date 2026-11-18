{{--
    The ID check step of a class's roster (App\Services\Events\RosterIdentityCheck, CERT-15, MEM-18), in
    the layout of the roster it was opened from ($layout). It is a form's own page (<x-modal-page>, sent as
    a file): the roster opens it in a modal, and it is a page of its own with script off. The person's name
    ($name) under the title. Check ID holds Document type, a choice among the server's values ($types), as
    it was sent where the form was refused, with the form's idempotency key ($key), then the orientation
    photo, not required, where it is offered ($offersPhoto: a person with no orientation photo, or a caller who may replace one), and Save, sent to $action as a POST. Photo ($photoAlone) holds the photo alone,
    sent as a PUT. A refusal ($refusal) is drawn in the server's words. Where the roster could not be read
    ($readRefused) the server's words stand in the form's place.

    Under the photo's field, the part that takes a picture with the device's camera, drawn hidden, exactly
    as the person's own photo form draws it: public/assets/camera.js, which this page and the roster load,
    shows it where the browser can take a picture and puts the picture into the field above.
--}}
@use('App\Support\Admin\IdempotencyKeys')
<x-dynamic-component :component="$layout" :title="$title" width="reading">
    <x-slot:scripts>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
    </x-slot:scripts>
    @if ($readRefused !== null)
        <x-page-header :title="$title" :back="$back" back-label="Roster" />
        <div data-testid="identityCheckRefused"><x-refusal :refusal="$readRefused" /></div>
    @else
        @php
            $chosen = $refusal !== null ? (string) old($typeField, '') : '';
        @endphp
        <x-modal-page :title="$title" id="identityCheck" testid="identityCheckForm" save="Save" :method="$photoAlone ? 'put' : 'post'" files
                      :back="$back" :action="$action" :refusal="$refusal">
            <x-slot:line>{{ $name }}</x-slot:line>
            @if (! $photoAlone)
                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
                <div class="mb-3">
                    <label class="form-label" for="identityCheck-type">Document type</label>
                    <select class="form-select" id="identityCheck-type" name="{{ $typeField }}" required>
                        @foreach ($types as $value => $words)
                            <option value="{{ $value }}" @selected($chosen === $value)>{{ $words }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            @if ($offersPhoto)
            <div class="mb-0">
                <label class="form-label" for="identityCheck-photo">Orientation photo</label>
                <input type="file" @class(['form-control', 'is-invalid' => $photoAlone && $refusal !== null]) id="identityCheck-photo" name="{{ $photoField }}"
                       accept="image/png,image/jpeg,image/gif,image/webp" aria-describedby="identityCheck-photo-hint" @if ($photoAlone) required @endif @if ($photoAlone && $refusal !== null) aria-invalid="true" @endif>
                <div class="form-hint" id="identityCheck-photo-hint">A PNG, JPEG, GIF or WebP picture.</div>
            </div>
            <div class="mt-3" data-mh-camera="identityCheck-photo" data-testid="identityCheckCamera" hidden>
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
            @endif
        </x-modal-page>
    @endif
</x-dynamic-component>
