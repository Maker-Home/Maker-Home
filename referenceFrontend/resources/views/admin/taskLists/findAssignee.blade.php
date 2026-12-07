{{--
    Assign to… (App\Http\Controllers\Admin\TaskLists\FindTaskAssignee, QUE-2), from a row's More: a search
    of the roll for the person to assign the task to. The box is the kit's combobox, Name or email, whose
    source is this page with the list's assignee, order and cursor ($kept): as a person types it asks the
    page by POST and shows the rows it draws under the box. Each person found ($found, a page of listPeople,
    null before a search) is a row with their name, their email address where the API answers it, and
    Assign, a form that assigns the task to them with its version tag and goes back to the task list's page,
    where a refusal is drawn in the task's row. A refused search is drawn in place of the rows, in the
    server's words.

    The task list opens it in a modal that stays open while a search, or a page of the people found, is drawn in
    it (data-mh-modal-stays); Assign leads back to the task list. With script off it is a page of its own,
    Search draws the rows under the box with their pages, and Cancel leads back to the task list.
--}}
@use('App\Http\Controllers\Admin\TaskLists\FindTaskAssignee')
@use('App\Http\Controllers\Admin\TaskLists\TaskForm')
@use('App\Support\Search\TypedWords')
@php($back = route('admin.taskLists.show', ['taskListKey' => $taskList->value, ...$kept]))
@php($taskListRole = [\App\ApiClient\Relationship::TaskListRole])
<x-layouts.admin :title="FindTaskAssignee::TITLE" width="reading">
    <section class="mh-modal-page" data-mh-modal-body data-mh-modal-stays data-mh-modal-title="{{ FindTaskAssignee::TITLE }}" data-mh-modal-title-id="findAssigneeTitle" aria-labelledby="findAssigneeTitle" data-testid="findAssigneeBody">
        <x-notices />
        <x-modal-header :title="FindTaskAssignee::TITLE" id="findAssigneeTitle" />
        <x-combobox :source="route('admin.taskLists.findAssignee', ['taskListKey' => $taskList->value, 'taskId' => $item->id, ...$kept])" label="Name or email" :words="$words" operation="listPeople" id="find" testid="findPerson">
            @foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        </x-combobox>
        <div id="findResults" data-mh-part>
            @if ($found !== null || $refusal !== null)
                <x-combobox.rows :words="$words" :refusal="$refusal" :more="$found?->nextCursor !== null" testid="found">
                    @foreach ($found->items ?? [] as $person)
                        <x-combobox.row :id="$person->id" :name="$person->displayName" :detail="$person->email" person :photo-url="$person->photoUrl" :href="false" testid="foundPerson">
                            <form method="post" action="{{ route('admin.taskLists.assign', ['taskListKey' => $taskList->value, 'taskId' => $item->id]) }}" class="m-0" data-mh-page>
                                @csrf
                                <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), TaskForm::name('row', $item->id), $item->etag)" />
                                @foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
                                <input type="hidden" name="personId" value="{{ $person->id }}">
                                <x-button small :of="$person->displayName" data-mh-combobox-act testid="assignThisPerson" operation="setTaskAssignee" :relationships="$taskListRole">Assign</x-button>
                            </form>
                        </x-combobox.row>
                    @endforeach
                    @if ($found !== null)
                        <x-slot:pager><x-admin.pager target="findResults" :list="$found" :cursor="$found->nextCursor" :name="FindTaskAssignee::FOUND_CURSOR" :filters="[TypedWords::FIELD, ...array_keys($kept)]" label="Pages of the people found" /></x-slot:pager>
                    @endif
                </x-combobox.rows>
            @endif
        </div>
        <footer class="mh-modal__actions">
            <x-button variant="link" :href="$back" data-mh-modal-close>Cancel</x-button>
        </footer>
    </section>
</x-layouts.admin>
