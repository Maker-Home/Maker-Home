{{--
    Every queue's settings, listed (App\Http\Controllers\Admin\Queues\ListQueueSettings, QUE-3, QUE-4):
    $queues holds each catalogue key's queue as readQueue answered it, or its refusal fit to show.
--}}
@use('App\ApiClient\PostingMode')
@use('App\Support\Admin\Words')
@use('App\Support\Api\ShownRefusal')
<x-layouts.admin title="Queues">
    <div class="page-header d-print-none">
        <h1 class="page-title">Queues</h1>
    </div>
    <section class="card" aria-labelledby="queuesTitle">
        <div class="card-header"><h2 class="card-title" id="queuesTitle">Who works each queue, and where it posts</h2></div>
        <ul class="list-group list-group-flush" data-testid="queueSettingsList">
            @foreach ($queues as $key => $queue)
                <li class="list-group-item" data-testid="queueSettings-{{ $key }}">
                    @if ($queue instanceof ShownRefusal)
                        <div class="mb-1">{{ Words::of($key) }}</div>
                        <x-refusal :refusal="$queue" />
                    @else
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <a href="{{ route('admin.queues.settings', ['queueKey' => $key]) }}">{{ Words::of($key) }}</a>
                            <span class="text-secondary">
                                @if ($queue->roleIds === [])
                                    <span class="text-warning" data-testid="givenToNoRole">Given to no role, so nobody sees its items</span> ·
                                @else
                                    {{ count($queue->roleIds) === 1 ? 'Given to 1 role' : 'Given to '.count($queue->roleIds).' roles' }} ·
                                @endif
                                {{ match ($queue->posting->mode) { PostingMode::DailySummary => 'Posts a daily summary', PostingMode::EachItem => 'Posts each new item', PostingMode::AlertPlace => 'Posts each new item to the alert place', PostingMode::None => 'Posts nothing', default => 'Posts as '.$queue->posting->mode } }}
                            </span>
                        </div>
                    @endif
                </li>
            @endforeach
        </ul>
    </section>
</x-layouts.admin>
