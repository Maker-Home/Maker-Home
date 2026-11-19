{{--
    One person on the first page of onboarding (App\Http\Controllers\Portal\Onboarding\ShowOnboarding):
    $row is their display name, their legal name under it where the two differ, the day they joined,
    Onboarded where they hold every certification entering requires, and Open, the link to their page.
--}}
<li class="list-group-item d-flex flex-wrap align-items-center gap-2" data-testid="onboardingPerson" data-person-id="{{ $row['id'] }}">
    <span class="me-auto">
        <span class="d-block fw-medium" data-testid="personName">{{ $row['name'] }}</span>
        @if ($row['legalName'] !== null)
            <span class="d-block text-secondary" data-testid="personLegalName">{{ $row['legalName'] }}</span>
        @endif
        @if ($row['joined'] !== null)
            <span class="d-block text-secondary" data-testid="personJoined">{{ $row['joined'] }}</span>
        @endif
    </span>
    @if ($row['onboarded'])
        <span class="badge bg-success-lt" data-testid="personOnboarded">Onboarded</span>
    @endif
    <a class="btn btn-outline-primary" href="{{ $row['open'] }}" data-testid="personOpen">Open<span class="visually-hidden"> {{ $row['name'] }}</span></a>
</li>
