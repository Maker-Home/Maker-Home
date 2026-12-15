{{--
    What the pages that declare a closure took, sent again as hidden fields of the next form
    (App\Support\Admin\Closures\ClosureDraft): the period as typed, the reason, where $withAnnouncement the
    announcement's fields as the New announcement form names them, and, where $withChoices, the choice for
    each session. Never kept in the session, never put in an address.
--}}
@use('App\Support\Admin\Closures\ClosureDraft')
<input type="hidden" name="startsAt" value="{{ $draft->startsAt }}">
<input type="hidden" name="endsAt" value="{{ $draft->endsAt }}">
<input type="hidden" name="reason" value="{{ $draft->reason }}">
@if ($withAnnouncement ?? true)
    @foreach ($draft->announcement->hidden(false) as $field)
        <input type="hidden" name="{{ $field['name'] }}" value="{{ $field['value'] }}">
    @endforeach
@endif
@if ($withChoices ?? true)
    @foreach ($draft->choices as $sessionId => $choice)
        <input type="hidden" name="{{ ClosureDraft::CHOICES }}[{{ $sessionId }}]" value="{{ $choice }}">
    @endforeach
@endif
