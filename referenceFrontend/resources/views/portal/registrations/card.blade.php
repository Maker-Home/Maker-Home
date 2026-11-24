{{--
    The card "Yours" on the member's home (App\Support\Portal\PortalSlots, POR-8), beside the calendar
    under the month as the approved sketch has it: the next two events the person is registered for, each
    with when and how it stands, and the way to their page of registrations. It reads them itself
    (App\Http\Controllers\Portal\Registrations\RegistrationsReader::next()), from the calendar the home
    already read where that holds them for sure, and draws nothing where the person is registered for
    nothing coming up, or where the server could not say.
--}}
@inject('registrationsReader', 'App\Http\Controllers\Portal\Registrations\RegistrationsReader')
@php
    $yoursComing = $registrationsReader->next(2);
    $yoursNext = is_array($yoursComing) ? $yoursComing : [];
@endphp
@if ($yoursNext !== [])
    <x-card plain title="Yours" id="yoursTitle" level="2" testid="yoursCard">
        <ul class="list-unstyled mb-0">
            @foreach ($yoursNext as $row)
                <li @class(['mb-2' => ! $loop->last]) data-testid="yoursNext">
                    <a class="fw-bold" href="{{ $row['href'] }}">{{ $row['title'] }}</a>
                    <span class="d-block text-secondary">{{ $row['when'] }} · {{ $row['paying'] ? 'Payment going through' : 'Registered' }}</span>
                </li>
            @endforeach
        </ul>
        <x-slot:actions>
            <a class="btn btn-sm mh-btn--soft" href="{{ route('portal.registrations') }}" data-testid="yoursAll">My registrations</a>
        </x-slot:actions>
    </x-card>
@endif
