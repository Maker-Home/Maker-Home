{{--
    The "are you sure" of task list settings that give it to no role (App\Http\Controllers\Admin\TaskLists\ChangeTaskList,
    QUE-3, D155): it names the task list and says nobody will then see its tasks, since its work comes by a
    task list's role alone. $taskList is the task list; $mode and $destinations the posting that is sent with it; $sent
    the form as it was sent, as hidden fields that send it again with the confirm, and $etag the version
    tag it was sent with (App\Support\Admin\RecordTags). It is a form's own
    page (<x-modal-page>), so a form sent from the modal of the task list's settings is answered with it in
    the same modal, and with script off it is a page of its own.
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
        <p>No role is ticked. If you save this, nobody will see the tasks in {{ Words::of($taskList) }} until a role is ticked again.</p>
        <p class="mb-0">{{ trim(view('admin.taskLists.posting', ['mode' => $mode])->render()) }}{{ $destinations === [] ? '.' : ', in '.count($destinations).' '.(count($destinations) === 1 ? 'channel' : 'channels').'.' }}</p>
    </x-modal-page>
</x-layouts.admin>
