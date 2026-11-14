{{-- The filter and the page of the list an item form was sent from, so the answer comes back to them. --}}
@if ($takenFilter !== null)<input type="hidden" name="taken" value="{{ $takenFilter }}">@endif
@if ($cursor !== null)<input type="hidden" name="cursor" value="{{ $cursor }}">@endif
