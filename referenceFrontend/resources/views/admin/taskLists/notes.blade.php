{{--
    A task's notes, oldest first, each with who wrote it where the API names them, and under them the form that
    adds one (QUE-2), a page of its own that opens in a modal over the task list. The form carries the
    idempotency key the page drew and the list's address, so a second press adds no second note and the task
    list comes back as it was.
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
