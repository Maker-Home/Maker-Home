{{--
    A session's card Access, on the tab From the program of its page and of New session: what a registration
    lets its holder into, behind the switch Use the program's access (EVT-34, EVT-39). $form is the form's name;
    $access what is set now as the session's read answered it, or on New session what it starts with, null for
    none; $programAccess the program's arrangement; $accessFollows whether the session's equals the program's,
    when the switch is on, as on New session from the start, and as sent where the form is drawn again;
    $accessChoices the areas and tools offered; $accessWhyOff the kit's sentence where the card is drawn
    disabled for a person who may not change the session; $closed whether the session is canceled, when it is
    drawn disabled without a sentence and nothing of it is sent. The rows are the shared access fields, carrying
    the signature of what was drawn so that only a change is sent; while the switch is on they show the
    program's, disabled. On a session's page turning the switch on sends the program's arrangement as it stands
    now; on New session on sends none, so the session takes its program's. The caller draws the card only where
    people register for the program here and the read gave the access.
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
