{{--
    An event's section Access, as the event's page draws it (docs/design.md EVT-34, EVT-39): while people
    register here (<x-fits>, by $registrationNow, the choice the form is drawn with), what a registration lets its holder into, the one partial
    admin/shared/eventAccessFields.blade.php, as the course form draws it, carrying the signature of what it
    drew so that only a change is sent, offered from $accessChoices
    (App\Http\Controllers\Admin\Events\EventAccessChoices). It is drawn disabled with the kit's sentence
    ($accessWhyOff) for a person who may not change the event, and without it where $closed says the event is
    canceled, so nothing of it is sent. The caller leaves it
    out where the read gave no access. $access is what is set now as readEvent answered it, or on a new
    event's page what it starts with (null for none), and $form the form's name.
--}}
@use('App\ApiClient\EventRegistration')
<x-fits :when="'registration:'.EventRegistration::Here->value" :current="($registrationNow ?? '') === '' ? null : $registrationNow" data-testid="eventEditAccess">
    <fieldset @disabled($accessWhyOff !== null || ($closed ?? false)) data-testid="eventAccessGroup">
        @include('admin.shared.eventAccessFields', ['accessForm' => $form, 'accessPrefix' => \App\Support\Admin\Events\EventAccessFields::GROUP.'.', 'access' => $access, 'accessChoices' => $accessChoices, 'accessDrawn' => true])
        @if ($accessWhyOff !== null)
            <div class="form-hint mb-3" data-testid="eventAccessNoPermission">{{ $accessWhyOff }}</div>
        @endif
    </fieldset>
</x-fits>
