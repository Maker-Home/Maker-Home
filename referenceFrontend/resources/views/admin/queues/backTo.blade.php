{{-- The assignee, the order and the page of the list an item form was sent from, so the answer comes back to them. --}}
@foreach (\App\Http\Controllers\Admin\Queues\QueueItemForm::kept(request()->query()) as $keptField => $keptValue)<input type="hidden" name="{{ $keptField }}" value="{{ $keptValue }}">@endforeach
