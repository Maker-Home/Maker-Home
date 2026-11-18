{{--
    The ID check step of a class's roster (App\Services\Events\RosterIdentityCheck, CERT-15, MEM-18), in
    the layout of the roster it was opened from ($layout). It is a form's own page (<x-modal-page>, sent as
    a file): the roster opens it in a modal, and it is a page of its own with script off. The person's name
    ($name) under the title. Check ID holds Document type, a choice among the server's values ($types), as
    it was sent where the form was refused, with the form's idempotency key ($key), then the orientation
    photo, not required, where it is offered ($offersPhoto: a person with no orientation photo, or a caller who may replace one), and Save, sent to $action as a POST. Photo ($photoAlone) holds the photo alone,
    sent as a PUT. A refusal ($refusal) is drawn in the server's words. Where the roster could not be read
    ($readRefused) the server's words stand in the form's place.

    The photo's field is the kit's one photo field (<x-photo-field>, MEM-13), as the person's own photo
    form draws it: a file chosen, or a picture taken with the device's camera by public/assets/camera.js,
    which this page and the roster load.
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
                <x-photo-field id="identityCheck-photo" :name="$photoField" label="Orientation photo" testid="identityCheckCamera"
                               :required="$photoAlone" :invalid="$photoAlone && $refusal !== null" />
            @endif
        </x-modal-page>
    @endif
</x-dynamic-component>
