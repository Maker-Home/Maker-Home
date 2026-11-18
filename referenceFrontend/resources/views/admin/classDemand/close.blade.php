{{--
    Close, for one open request or suggestion ($asked), behind the confirm box: Reason, which its person
    is told, and Close it. $from is the tab it is sent from, which the browser goes back to. Drawn
    disabled for a person who may not manage the requests ($mayManage).
--}}
@use('App\Http\Controllers\Admin\ClassDemand\CloseRequest')
@if ($mayManage)
    <x-confirm-action :id="'close-'.$asked->id" testid="close" label="Close" small title="Close this request?" confirm="Close it" method="delete"
                      :action="route('admin.classDemand.requests.close', ['classRequestId' => $asked->id])">
        <x-slot:fields><input type="hidden" name="from" value="{{ $from }}"></x-slot:fields>
        <div class="mb-0">
            <label class="form-label required" for="close-{{ $asked->id }}-reason">Reason</label>
            <textarea class="form-control" id="close-{{ $asked->id }}-reason" name="reason" rows="3" required></textarea>
        </div>
    </x-confirm-action>
@else
    @include('admin.classDemand.disabled', ['label' => 'Close', 'testid' => 'close'])
@endif
