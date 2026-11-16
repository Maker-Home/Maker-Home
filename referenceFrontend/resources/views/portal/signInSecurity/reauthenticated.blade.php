{{--
    In place of the reauthentication inside a portal security form, where the post before gave the reauthentication and
    the change was then refused (App\Services\Portal\SecurityForms::reauthenticated()): the reauthentication given still
    counts for the change for a few minutes, so no way is drawn and the form sends the change alone. $button
    is what the form's own button says.
--}}
<p data-testid="reauthenticated">You confirmed it is you a moment ago, and that still counts for this change for a few minutes. Send the change again. If it is asked again, open this page anew.</p>
<button type="submit" class="btn btn-primary">{{ $button }}</button>
