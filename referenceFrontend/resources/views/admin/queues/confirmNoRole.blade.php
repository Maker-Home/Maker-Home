{{--
    The "are you sure" of queue settings that give it to no role (App\Http\Controllers\Admin\Queues\ChangeQueue,
    QUE-3, D155): it names the queue and says nobody will then see its items, since its work comes by a
    queue's role alone. $queue is the queue; $mode and $places the posting that is sent with it; $sent
    the form as it was sent, as hidden fields that send it again with the confirm, and $etag the version
    tag it was sent with (App\Support\Admin\RecordTags). It is a form's own
    page (<x-modal-page>), so a form sent from the modal of the queue's settings is answered with it in
    the same modal, and with script off it is a page of its own.
--}}
@use('App\Http\Controllers\Admin\Queues\ChangeQueue')
@use('App\Support\Admin\Words')
<x-layouts.admin :title="'Leave '.Words::of($queue).' with no role?'" width="reading">
    <x-modal-page operation="changeQueue" :title="'Leave '.Words::of($queue).' with no role?'" id="confirmNoRole" testid="confirmNoRole" save="Save"
                  :back="route('admin.queues.settings', ['queueKey' => $queue->value])"
                  :action="route('admin.queues.change', ['queueKey' => $queue->value])" :etag="$etag">
        @foreach ($sent as $field)
            <input type="hidden" name="{{ $field['name'] }}" value="{{ $field['value'] }}">
        @endforeach
        <input type="hidden" name="{{ ChangeQueue::CONFIRMED }}" value="1">
        <p>No role is ticked. If you save this, nobody will see the items in {{ Words::of($queue) }} until a role is ticked again.</p>
        <p class="mb-0">{{ trim(view('admin.queues.posting', ['mode' => $mode])->render()) }}{{ $places === [] ? '.' : ', in '.count($places).' '.(count($places) === 1 ? 'channel' : 'channels').'.' }}</p>
    </x-modal-page>
</x-layouts.admin>
