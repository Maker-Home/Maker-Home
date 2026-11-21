{{--
    The form that puts a reader in a demonstration (App\Http\Controllers\Admin\Hardware\ShowStartDemonstration).
    It carries the piece's version tag as it was read (App\Support\Admin\RecordTags). It is a form's own page (<x-modal-page>): the Hardware page opens it in a modal, and it is a page of its
    own with script off. Which demonstration is a choice of the reference reader's ($suggested, each name
    with its title) or another, whose name is typed; formFits.js shows that field only while another is
    chosen, and with script off it always shows. When it ends may be left empty, and the server then ends
    it by itself after its usual time. The server asks the person to confirm it is them.
--}}
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $another = \App\Http\Controllers\Admin\Hardware\StartDemonstration::ANOTHER;
    $chosen = (string) old('choice', $hardware->demonstration !== null && ! array_key_exists($hardware->demonstration->name, $suggested) ? $another : ($hardware->demonstration?->name ?? array_key_first($suggested)));
    $otherName = (string) old('otherName', $chosen === $another ? ($hardware->demonstration?->name ?? '') : '');
@endphp
<x-layouts.admin title="Start a demonstration" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page title="Start a demonstration" id="startDemonstration" testid="demonstrationForm" save="Start the demonstration" method="put"
                  :back="route('admin.hardware.index')"
                  :action="route('admin.hardware.demonstrate', ['hardwareId' => $hardware->id])"
                  :refusal="$refused" :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Hardware\StartDemonstration::FORM, $hardware->etag)">
        <x-slot:line>{{ $hardware->name }} plays the demonstration by itself and lets nobody in until it ends. You may be asked to confirm it is you.</x-slot:line>
        <fieldset class="mb-3" @if ($refused?->concerns('name')) aria-describedby="demonstrationNameError" @endif>
            <legend class="form-label required">Which demonstration</legend>
            @foreach ($suggested as $name => $title)
                <label class="form-check">
                    <input class="form-check-input" type="radio" name="choice" value="{{ $name }}" @checked($chosen === $name)>
                    <span class="form-check-label">{{ $title }}</span>
                </label>
            @endforeach
            <label class="form-check">
                <input class="form-check-input" type="radio" name="choice" value="{{ $another }}" @checked($chosen === $another)>
                <span class="form-check-label">Another demonstration</span>
            </label>
            <div class="mt-2" data-mh-shown-when="choice:{{ $another }}">
                <label class="form-label" for="demonstrationName">Name</label>
                <input type="text" @class(['form-control', 'is-invalid' => $refused?->concerns('name')]) id="demonstrationName" name="otherName" value="{{ $otherName }}" maxlength="32" aria-describedby="demonstrationNameHint demonstrationNameError">
                <div class="form-hint" id="demonstrationNameHint">The name the reader knows it by: a letter, then letters and digits, with no spaces. The choices above are the ones the reader that comes with this system knows. Another reader may know others.</div>
            </div>
            <x-admin.field-error field="name" id="demonstrationNameError" />
        </fieldset>
        <div class="mb-3">
            <label class="form-label" for="demonstrationEndsAt">Until</label>
            <input type="datetime-local" @class(['form-control', 'is-invalid' => $refused?->concerns('endsAt')]) id="demonstrationEndsAt" name="endsAt" value="{{ old('endsAt', '') }}" aria-describedby="demonstrationEndsAtHint demonstrationEndsAtError">
            <div class="form-hint" id="demonstrationEndsAtHint">Local time, at most a day from now. Left empty, it ends by itself after the usual time, two hours unless that has been changed.</div>
            <x-admin.field-error field="endsAt" id="demonstrationEndsAtError" />
        </div>
    </x-modal-page>
</x-layouts.admin>
