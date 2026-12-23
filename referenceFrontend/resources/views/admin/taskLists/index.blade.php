{{--
    Every task list, with how many tasks wait, how many roles handle it and what it sends to chat (QUE-3,
    QUE-4), each leading to its tasks and to its settings, which open in a modal whose save redraws this list
    in place. A task list the API refused shows its refusal in its row.
--}}
@use('App\Support\Admin\Words')
@use('App\Support\Api\ShownRefusal')
<x-layouts.admin :title="\App\Http\Controllers\Admin\TaskLists\ListTaskListSettings::TITLE">
    <x-slot:scripts>
        <script src="/assets/pillsField.js?v={{ (int) filemtime(public_path('assets/pillsField.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="\App\Http\Controllers\Admin\TaskLists\ListTaskListSettings::TITLE" />
    <x-card title="Who sees each list, and what it sends to chat" id="taskListsTitle" part="{{ \App\Http\Controllers\Admin\TaskLists\ListTaskListSettings::LIST }}" flush>
        <x-table label="The lists" :headings="['List', 'Waiting', 'Handled by', 'Sends to chat', 'Actions']" actions data-testid="taskListSettingsList">
            @foreach ($taskLists as $taskListKey => $taskList)
                <tr data-testid="taskListSettings-{{ $taskListKey }}">
                    @if ($taskList instanceof ShownRefusal)
                        <td>{{ Words::of($taskListKey) }}</td>
                        <td colspan="4"><x-refusal :refusal="$taskList" /></td>
                    @else
                        <td><a href="{{ route('admin.taskLists.show', ['taskListKey' => $taskListKey]) }}">{{ Words::of($taskListKey) }}</a></td>
                        <td data-testid="count">{{ $taskList->count }}</td>
                        <td>
                            @if ($taskList->roleIds === [])
                                <span class="text-warning" data-testid="givenToNoRole">No role handles it, so nobody sees its tasks</span>
                            @else
                                {{ count($taskList->roleIds) === 1 ? 'Handled by 1 role' : 'Handled by '.count($taskList->roleIds).' roles' }}
                            @endif
                        </td>
                        <td>@include('admin.taskLists.posting', ['mode' => $taskList->posting->mode])</td>
                        <td><x-button small :href="route('admin.taskLists.settings', ['taskListKey' => $taskListKey])" :of="'of '.(Words::of($taskListKey))" modal :target="\App\Http\Controllers\Admin\TaskLists\ListTaskListSettings::LIST">Settings</x-button></td>
                    @endif
                </tr>
            @endforeach
        </x-table>
    </x-card>
</x-layouts.admin>
