{{--
    The confirm of task list settings that give it to no role (QUE-3): it names the task list and says nobody
    will then see its tasks, since a task list's work comes by its roles alone. It carries the form as it was
    sent, as hidden fields that send it again with the confirm, and is a page of its own that opens in the
    settings' modal where script is on.
--}}
@use('App\Http\Controllers\Admin\TaskLists\ChangeTaskList')
@use('App\Support\Admin\Words')
<x-layouts.admin :title="'Leave '.Words::of($taskList).' with no role?'" width="reading">
    <x-modal-page operation="changeTaskList" :title="'Leave '.Words::of($taskList).' with no role?'" id="confirmNoRole" testid="confirmNoRole" save="Save"
                  :back="route('admin.taskLists.settings', ['taskListKey' => $taskList->value])"
                  :action="route('admin.taskLists.change', ['taskListKey' => $taskList->value])" :etag="$etag">
        @foreach ($sent as $field)
            <input type="hidden" name="{{ $field['name'] }}" value="{{ $field['value'] }}">
        @endforeach
        <input type="hidden" name="{{ ChangeTaskList::CONFIRMED }}" value="1">
        <p>No role handles it. If you save this, nobody will see the tasks in {{ Words::of($taskList) }} until a role is added again.</p>
        <p class="mb-0">{{ trim(view('admin.taskLists.posting', ['mode' => $mode])->render()) }}{{ $destinations === [] ? '.' : ', in '.count($destinations).' '.(count($destinations) === 1 ? 'channel' : 'channels').'.' }}</p>
    </x-modal-page>
</x-layouts.admin>
