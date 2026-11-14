{{--
    The confirm of a queue's settings that give it to no role (App\Http\Controllers\Admin\Queues\ChangeQueue,
    QUE-3, D155): it names the queue and says nobody will then see its items, since its work comes by a
    queue's role alone. $queue is the queue; $mode and $places the posting that is sent with it; $sent
    the form as it was sent, as hidden fields that send it again with the confirm.
--}}
@use('App\ApiClient\PostingMode')
@use('App\Http\Controllers\Admin\Queues\ChangeQueue')
@use('App\Support\Admin\Words')
<x-layouts.admin :title="Words::of($queue).': give it to no role?'">
    <div class="page-header d-print-none">
        <div class="page-pretitle"><a href="{{ route('admin.queues.settings', ['queueKey' => $queue->value]) }}">{{ Words::of($queue) }}: settings</a></div>
        <h1 class="page-title">Give {{ Words::of($queue) }} to no role?</h1>
    </div>
    <section class="card" aria-labelledby="confirmTitle" data-testid="confirmNoRole">
        <div class="card-header"><h2 class="card-title" id="confirmTitle">Nobody will see its items</h2></div>
        <div class="card-body">
            <p>No role is ticked. A person works a queue only through one of its roles, so once this is saved nobody is shown the items of {{ Words::of($queue) }} until a role is given it again.</p>
            <p class="mb-0">It will post: {{ match ($mode) { PostingMode::None => 'nothing', PostingMode::DailySummary => 'a daily summary', PostingMode::EachItem => 'each new item', PostingMode::AlertPlace => 'each new item to the alert place' } }}{{ $places === [] ? '.' : ', to '.count($places).' '.(count($places) === 1 ? 'place' : 'places').'.' }}</p>
        </div>
        <div class="card-footer">
            <form method="post" action="{{ route('admin.queues.change', ['queueKey' => $queue->value]) }}" class="btn-list">
                @csrf
                @foreach ($sent as $field)
                    <input type="hidden" name="{{ $field['name'] }}" value="{{ $field['value'] }}">
                @endforeach
                <input type="hidden" name="{{ ChangeQueue::CONFIRMED }}" value="1">
                <button type="submit" class="btn btn-danger">Give it to no role</button>
                <a class="btn btn-outline-secondary" href="{{ route('admin.queues.settings', ['queueKey' => $queue->value]) }}">Back to the settings</a>
            </form>
        </div>
    </section>
</x-layouts.admin>
