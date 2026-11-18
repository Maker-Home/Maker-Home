{{--
    What the pages that declare a closure took, sent again as hidden fields of the next form
    (App\Support\Admin\Closures\ClosureDraft): the period as typed, the reason, the announcement and, where
    $withChoices, the choice for each event. Never kept in the session, never put in an address.
--}}
@use('App\Support\Admin\Closures\ClosureDraft')
<input type="hidden" name="startsAt" value="{{ $draft->startsAt }}">
<input type="hidden" name="endsAt" value="{{ $draft->endsAt }}">
<input type="hidden" name="reason" value="{{ $draft->reason }}">
<input type="hidden" name="announcement" value="{{ $draft->announcement }}">
@if ($withChoices ?? true)
    @foreach ($draft->choices as $eventId => $choice)
        <input type="hidden" name="{{ ClosureDraft::CHOICES }}[{{ $eventId }}]" value="{{ $choice }}">
    @endforeach
@endif
