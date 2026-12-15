{{--
    A session's card Access, on the tab From the program of its page and of New session (docs/design.md EVT-34,
    EVT-39): what a registration lets its holder into, behind the switch Use the program's access
    (App\Http\Controllers\Admin\Sessions\SessionInput::ACCESS_FOLLOWS), after its hidden `0`. It is on where
    $accessFollows says the session's arrangement equals the program's ($programAccess), as on New session from
    the start, and as it was sent where the form is drawn again. While it is on the rows are drawn disabled,
    showing the program's, and the kit's rule (<x-fits> enabledWhen) enables them while it is turned off. The
    rows are the one partial admin/shared/sessionAccessFields.blade.php, as the program form draws it,
    carrying the signature of what it drew so that only a change is sent, offered from $accessChoices
    (App\Http\Controllers\Admin\Sessions\SessionAccessChoices). On a session's page, turning the switch on
    sends the program's arrangement as it stands now; on New session, on sends none, so the session takes its
    program's. It is drawn disabled with the kit's sentence ($accessWhyOff) for a person who may not change the
    session, and without it where $closed says the session is canceled, so nothing of it is sent. The caller
    draws it only where people register for the program here and the read gave the access. $access is what is
    set now as readSession answered it, or on New session what it starts with (null for none), and $form the
    form's name.
--}}
@use('App\Http\Controllers\Admin\Sessions\SessionInput')
@php
    $sentSwitch = $faults->form === $form ? old(SessionInput::ACCESS_FOLLOWS) : null;
    $followsNow = is_string($sentSwitch) ? $sentSwitch === '1' : ($accessFollows ?? false);
    // While it follows, the rows show the program's arrangement, which they equal on a session's page.
    $shownAccess = $followsNow && ($programAccess ?? null) !== null ? $programAccess : $access;
@endphp
<fieldset @disabled($accessWhyOff !== null || ($closed ?? false)) data-testid="eventAccessGroup">
    <div class="mb-2">
        <input type="hidden" name="{{ SessionInput::ACCESS_FOLLOWS }}" value="0">
        <x-field :form="$form" :faults="$faults" :field="SessionInput::ACCESS_FOLLOWS" label="Use the program's access" type="switch" value="1" :checked="$followsNow" testid="accessFollowsProgram" />
    </div>
    <x-fits as="fieldset" :enabled-when="SessionInput::ACCESS_FOLLOWS.':'" :current="$followsNow ? '1' : ''" data-testid="eventEditAccess">
        @include('admin.shared.sessionAccessFields', ['accessForm' => $form, 'accessPrefix' => \App\Support\Admin\Sessions\SessionAccessFields::GROUP.'.', 'access' => $shownAccess, 'accessChoices' => $accessChoices, 'accessDrawn' => true])
    </x-fits>
    @if ($accessWhyOff !== null)
        <div class="form-hint mb-3" data-testid="eventAccessNoPermission">{{ $accessWhyOff }}</div>
    @endif
</fieldset>
