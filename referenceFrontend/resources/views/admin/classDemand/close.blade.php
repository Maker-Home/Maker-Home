{{--
    Close, for one open request or suggestion ($asked), behind the confirm box: Reason, which its person
    is told, and Close it. $from is the tab it is sent from, which the browser goes back to. Drawn
    disabled for a person who may not call withdrawClassRequest as an admin: closing with a reason is the admin's act alone, and a
    person withdraws their own request in the portal, with no reason. Both tabs that draw it name their
    list #classRequests, which Close redraws in place.
--}}
@use('App\Http\Controllers\Admin\ClassDemand\CloseRequest')
<x-permitted-action operation="withdrawClassRequest" label="Close" testid="close" small>
    <x-confirm-action :id="'close-'.$asked->id" testid="close" label="Close" small title="Close this request?" confirm="Close it" method="delete"
                      :action="route('admin.classDemand.requests.close', ['classRequestId' => $asked->id])" target="classRequests"
                      :etag="\App\Support\Admin\RecordTags::forForm(request(), CloseRequest::form($asked->id), $asked->etag)">
        <x-slot:fields><input type="hidden" name="from" value="{{ $from }}"></x-slot:fields>
        <div class="mb-0">
            <label class="form-label required" for="close-{{ $asked->id }}-reason">Reason</label>
            <textarea class="form-control" id="close-{{ $asked->id }}-reason" name="reason" rows="3" required></textarea>
        </div>
    </x-confirm-action>
</x-permitted-action>
