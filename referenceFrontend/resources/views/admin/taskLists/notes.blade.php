{{--
    A task's notes (App\Http\Controllers\Admin\TaskLists\ShowTaskNotes, QUE-2), the form's own page
    (<x-modal-page>) that a row's count of notes and its Add note open in the kit's modal over the task list: the
    notes, oldest first, each with who wrote it where the API names them and when, and under them Add a note,
    sent with the idempotency key the page drew (App\Support\Admin\IdempotencyKeys) and the list's assignee,
    order and cursor ($kept), so the task list comes back as it was. Add closes the modal and redraws the tasks
    with their counts; a refused note is drawn again here in the API's words.
--}}
@use('App\Http\Controllers\Admin\TaskLists\TaskForm')
@use('App\Http\Controllers\Admin\TaskLists\ShowTaskNotes')
@inject('keys', 'App\Support\Admin\IdempotencyKeys')
@php($form = TaskForm::name('note', $item->id))
@php($taskListRole = [\App\ApiClient\Relationship::TaskListRole])
<x-layouts.admin :title="ShowTaskNotes::TITLE" width="reading">
    <x-modal-page :title="ShowTaskNotes::TITLE" id="taskNotes" testid="taskNotes" save="Add" operation="addTaskNote" :relationships="$taskListRole"
                  :back="route('admin.taskLists.show', ['taskListKey' => $taskList->value, ...$kept])"
                  :action="route('admin.taskLists.note', ['taskListKey' => $taskList->value, 'taskId' => $item->id])" :refusal="$faults->refusalFor($form)">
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
