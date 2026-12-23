{{--
    Finding the person to assign a task to (QUE-2): a combobox that asks this page as a person types, each
    person found a row with Assign, which sends the task's version tag and goes back to the task list's page,
    where a refusal is drawn in the task's row. The modal stays open while a search or a page of the people
    found is drawn in it, and a refused search is drawn in place of the rows, in the server's words.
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
                        <x-slot:pager><x-pager target="findResults" :list="$found" :cursor="$found->nextCursor" :name="FindTaskAssignee::FOUND_CURSOR" :filters="[TypedWords::FIELD, ...array_keys($kept)]" label="Pages of the people found" /></x-slot:pager>
                    @endif
                </x-combobox.rows>
            @endif
        </div>
        <footer class="mh-modal__actions">
            <x-button variant="link" :href="$back" data-mh-modal-close>Cancel</x-button>
        </footer>
    </section>
</x-layouts.admin>
