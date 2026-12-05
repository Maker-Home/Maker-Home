{{--
    The first card of the At a glance column of a person's page (ADM-2, <x-record-aside> `lead`): the
    person's photo, at the size the kit draws a person's photo on a form, where the page read it
    ($personPhoto, a data: address), and otherwise the kit's mark for a person; their email address, marked
    "Email not confirmed" where the read says it is not; and their phone. A value the read did not give, or
    that the person has none of, is left out. Its head holds Message, which opens the form that writes to the
    person (App\Http\Controllers\Admin\People\ShowSendAdminMessage) in a modal, as the Messages card's does,
    and redraws that card; it is drawn disabled for a caller who may not send it (sendAdminMessage). It is the
    part personGlance, which Save and a change of the sign-in email redraw (ShowPerson::DETAILS,
    ShowPerson::SIGN_IN).
--}}
@php
    $kept = \App\Support\Admin\Lists\OpenedFrom::keptOrSent(request());
@endphp
<x-card title="Contact" id="glanceContactTitle" part="personGlance" testid="glanceContact" :level="2">
    <x-slot:actions><x-button small :href="route('admin.people.adminMessages.create', ['personId' => $person->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\People\PersonMessagesReader::MESSAGES" operation="sendAdminMessage" testid="glanceMessage">Message</x-button></x-slot:actions>
    <div class="d-flex align-items-center gap-3">
        @if (is_string($personPhoto ?? null))
            <img class="mh-form-photo" src="{{ $personPhoto }}" alt="{{ $person->displayName }}'s photo" data-testid="glancePhoto">
        @else
            <span class="mh-form-photo mh-form-photo--none" aria-hidden="true" data-testid="glancePhotoNone"><x-icon name="user" /></span>
        @endif
        <dl class="mb-0 mh-record-aside__facts">
            @if ($person->email !== null)
                <dt class="visually-hidden">Email</dt>
                <dd class="mb-1" data-testid="glanceEmail"><a href="mailto:{{ $person->email }}">{{ $person->email }}</a>@if ($person->emailConfirmed === false) <x-status tone="warning" data-testid="glanceEmailNotConfirmed">Email not confirmed</x-status>@endif</dd>
            @endif
            @if ($person->phone !== null && $person->phone !== '')
                <dt class="visually-hidden">Phone</dt>
                <dd class="mb-0" data-testid="glancePhone"><a href="tel:{{ $person->phone }}">{{ $person->phone }}</a></dd>
            @endif
        </dl>
    </div>
</x-card>
