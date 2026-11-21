{{--
    The form for what a registration for an event lets its holder into
    (App\Http\Controllers\Admin\Events\ShowEventAccess, EVT-34): a form's own page (<x-modal-page>), which
    the event's Access card opens in a modal and which is a page of its own with script off. Its fields
    are the one partial admin/shared/eventAccessFields.blade.php, drawn from $event's access and offered
    from $choices. $idempotencyKey is the key the form sends. A refusal is drawn above the fields in the
    server's words, and each field's at its place.
--}}
@use('App\Http\Controllers\Admin\Events\SetEventAccess')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin title="Access" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page title="Access" id="eventAccessForm" testid="eventAccessForm" save="Save the access" method="put"
                  :back="route('admin.events.show', ['eventId' => $event->id])"
                  :action="route('admin.events.setAccess', ['eventId' => $event->id])"
                  :refusal="$faults->refusalFor(SetEventAccess::FORM)"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), SetEventAccess::FORM, $event->etag)">
        <x-slot:line>{{ $event->title }}. The doors and tools a registration opens, and when.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @include('admin.shared.eventAccessFields', ['accessForm' => SetEventAccess::FORM, 'accessPrefix' => '', 'access' => $event->access, 'accessChoices' => $choices, 'accessDrawn' => false, 'accessNote' => null])
    </x-modal-page>
</x-layouts.admin>
