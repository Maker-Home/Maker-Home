{{--
    Close, for one open request or suggestion ($asked), behind the confirm box: Reason, which its person
    is told, and Close it. $from is the tab it is sent from, which the browser goes back to. Drawn
    disabled for a person who may not call withdrawSessionRequest as an admin: closing with a reason is the admin's act alone, and a
    person withdraws their own request in the portal, with no reason. Both tabs that draw it name their
    list #sessionRequests, which Close redraws in place.
--}}
@use('App\Http\Controllers\Admin\Demand\CloseRequest')
<x-permitted-action operation="withdrawSessionRequest" label="Close" testid="close" small>
    <x-confirm-action :id="'close-'.$asked->id" testid="close" label="Close" small title="Close this request?" confirm="Close it" method="delete"
                      :action="route('admin.demand.requests.close', ['sessionRequestId' => $asked->id])" target="sessionRequests"
                      :etag="\App\Support\Admin\RecordTags::forForm(request(), CloseRequest::form($asked->id), $asked->etag)">
        <x-slot:fields><input type="hidden" name="from" value="{{ $from }}"></x-slot:fields>
        <x-field field="reason" :id="'close-'.$asked->id.'-reason'" label="Reason" type="textarea" required />
    </x-confirm-action>
</x-permitted-action>
