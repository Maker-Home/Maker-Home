{{--
    An item's notes (App\Http\Controllers\Admin\Queues\ShowQueueItemNotes, QUE-2), the form's own page
    (<x-modal-page>) that a row's count of notes and its Add note open in the kit's modal over the queue: the
    notes, oldest first, each with who wrote it where the API names them and when, and under them Add a note,
    sent with the idempotency key the page drew (App\Support\Admin\IdempotencyKeys) and the list's assignee,
    order and cursor ($kept), so the queue comes back as it was. Add closes the modal and redraws the items
    with their counts; a refused note is drawn again here in the API's words.
--}}
@use('App\Http\Controllers\Admin\Queues\QueueItemForm')
@use('App\Http\Controllers\Admin\Queues\ShowQueueItemNotes')
@inject('keys', 'App\Support\Admin\IdempotencyKeys')
@php($form = QueueItemForm::name('note', $item->id))
@php($queueRole = [\App\ApiClient\Relationship::QueueRole])
<x-layouts.admin :title="ShowQueueItemNotes::TITLE" width="reading">
    <x-modal-page :title="ShowQueueItemNotes::TITLE" id="queueItemNotes" testid="queueItemNotes" save="Add" operation="addQueueItemNote" :relationships="$queueRole"
                  :back="route('admin.queues.show', ['queueKey' => $queue->value, ...$kept])"
                  :action="route('admin.queues.note', ['queueKey' => $queue->value, 'queueItemId' => $item->id])" :refusal="$faults->refusalFor($form)">
        @if ($item->notes === [])
            <p class="text-secondary" data-testid="noNotes">No notes yet.</p>
        @else
            <ul class="list-unstyled mb-3" data-testid="notes">
                @foreach ($item->notes as $note)
                    <li class="mb-2">
                        <div class="text-secondary small">@if ($note->by !== null){{ $note->by->name }}, @endif<x-moment :at="$note->at" /></div>
                        <div>{{ $note->text }}</div>
                    </li>
                @endforeach
            </ul>
        @endif
        @foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $keys->forForm(request(), $form) }}">
        <x-field :form="$form" :faults="$faults" field="text" label="Add a note" type="textarea" value="" required />
    </x-modal-page>
</x-layouts.admin>
