{{--
    The form that puts a reader in a demonstration (App\Http\Controllers\Admin\Hardware\ShowStartDemonstration).
    It carries the piece's version tag as it was read (App\Support\Admin\RecordTags). It is a form's own page (<x-modal-page>): a piece's page opens it in a modal, keeping where that page was opened from in its addresses, and it is a page of its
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
                  :back="route('admin.hardware.show', ['hardwareId' => $hardware->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])"
                  :action="route('admin.hardware.demonstrate', ['hardwareId' => $hardware->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])"
                  :refusal="$refused" :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Hardware\StartDemonstration::FORM, $hardware->etag)">
        <x-slot:line>{{ $hardware->name }} plays the demonstration by itself and lets nobody in until it ends. You may be asked to confirm it is you.</x-slot:line>
        @foreach (\App\Support\Admin\Lists\OpenedFrom::kept(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <x-choices class="mb-3" name="choice" id="demonstrationChoice" label="Which demonstration" required stacked :hide-label="false" :value="$chosen"
                   :choices="$suggested + [$another => 'Another demonstration']" />
        <div data-mh-shown-when="choice:{{ $another }}">
            <x-field field="otherName" id="demonstrationName" label="Name" :value="$otherName" maxlength="32" :error="$refused?->fields['name'] ?? null"
                     hint="The name the reader knows it by: a letter, then letters and digits, with no spaces. The choices above are the ones the reader that comes with this system knows. Another reader may know others." />
        </div>
        <x-field field="endsAt" id="demonstrationEndsAt" label="Until" type="datetime-local" :value="old('endsAt', '')" :error="$refused?->fields['endsAt'] ?? null"
                 hint="Local time, at most a day from now. Left empty, it ends by itself after the usual time, two hours unless that has been changed." />
    </x-modal-page>
</x-layouts.admin>
