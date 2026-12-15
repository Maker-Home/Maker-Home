{{--
    A session's section Access, as the session's page draws it (docs/design.md EVT-34, EVT-39): while people
    register here (<x-fits>, by $registrationNow, the choice the form is drawn with), what a registration lets its holder into, the one partial
    admin/shared/sessionAccessFields.blade.php, as the program form draws it, carrying the signature of what it
    drew so that only a change is sent, offered from $accessChoices
    (App\Http\Controllers\Admin\Sessions\SessionAccessChoices). It is drawn disabled with the kit's sentence
    ($accessWhyOff) for a person who may not change the session, and without it where $closed says the session is
    canceled, so nothing of it is sent. The caller leaves it
    out where the read gave no access. $access is what is set now as readSession answered it, or on a new
    session's page what it starts with (null for none), and $form the form's name.
--}}
@use('App\ApiClient\SessionRegistration')
<x-fits :when="'registration:'.SessionRegistration::Here->value" :current="($registrationNow ?? '') === '' ? null : $registrationNow" data-testid="eventEditAccess">
    <fieldset @disabled($accessWhyOff !== null || ($closed ?? false)) data-testid="eventAccessGroup">
        @include('admin.shared.sessionAccessFields', ['accessForm' => $form, 'accessPrefix' => \App\Support\Admin\Sessions\SessionAccessFields::GROUP.'.', 'access' => $access, 'accessChoices' => $accessChoices, 'accessDrawn' => true])
        @if ($accessWhyOff !== null)
            <div class="form-hint mb-3" data-testid="eventAccessNoPermission">{{ $accessWhyOff }}</div>
        @endif
    </fieldset>
</x-fits>
