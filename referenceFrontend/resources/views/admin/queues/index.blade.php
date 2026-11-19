{{--
    Every queue's settings, listed (App\Http\Controllers\Admin\Queues\ListQueueSettings, QUE-3, QUE-4):
    $queues holds each catalogue key's queue as readQueue answered it, or its refusal fit to show. Each
    queue is shown by its name, which leads to its items, with how many items wait for the person, how
    many roles handle it and what it sends to chat; Settings opens its settings in a modal over this page
    (a page of its own with script off), whose save closes into this list redrawn in place
    (ListQueueSettings::LIST). On a phone each row is a block.
--}}
@use('App\Support\Admin\Words')
@use('App\Support\Api\ShownRefusal')
<x-layouts.admin title="Needs Attention">
    <x-page-header title="Needs Attention" />
    @include('admin.shared.done')
    <x-card title="Who sees each list, and what it sends to chat" id="queuesTitle" part="{{ \App\Http\Controllers\Admin\Queues\ListQueueSettings::LIST }}" flush>
        <x-table label="The lists" :headings="['List', 'Waiting', 'Handled by', 'Sends to chat', 'Actions']" actions data-testid="queueSettingsList">
            @foreach ($queues as $queueKey => $queue)
                <tr data-testid="queueSettings-{{ $queueKey }}">
                    @if ($queue instanceof ShownRefusal)
                        <td>{{ Words::of($queueKey) }}</td>
                        <td colspan="4"><x-refusal :refusal="$queue" /></td>
                    @else
                        <td><a href="{{ route('admin.queues.show', ['queueKey' => $queueKey]) }}">{{ Words::of($queueKey) }}</a></td>
                        <td data-testid="count">{{ $queue->count }}</td>
                        <td>
                            @if ($queue->roleIds === [])
                                <span class="text-warning" data-testid="givenToNoRole">No role handles it, so nobody sees its items</span>
                            @else
                                {{ count($queue->roleIds) === 1 ? 'Handled by 1 role' : 'Handled by '.count($queue->roleIds).' roles' }}
                            @endif
                        </td>
                        <td>@include('admin.queues.posting', ['mode' => $queue->posting->mode])</td>
                        <td><a class="btn btn-outline-secondary btn-sm" href="{{ route('admin.queues.settings', ['queueKey' => $queueKey]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Queues\ListQueueSettings::LIST }}">Settings<span class="visually-hidden"> of {{ Words::of($queueKey) }}</span></a></td>
                    @endif
                </tr>
            @endforeach
        </x-table>
    </x-card>
</x-layouts.admin>
