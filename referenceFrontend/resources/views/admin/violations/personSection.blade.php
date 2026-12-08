{{--
    The Violations section of a person's page (App\Http\Controllers\Admin\People\PersonViolationsReader, VIO-10,
    ADM-2), drawn only for a caller who may read violations. First, the whole width of the section, the card
    Violations (the part #personViolations): Record violation in its head, which leads to its page, drawn
    disabled where the caller may not record violations (recordViolation); $violations a page of the person's
    violations, the newest that happened first, or its refusal fit to show; each row the day it happened, the
    type, the points, the status, Counting with the day it counts until, No longer counts, or Withdrawn with the
    reason, what happened cut short, who recorded it, and Open, which leads to the violation's page, and
    Withdraw for one not withdrawn, which opens its form in a modal, drawn disabled where the caller may not
    withdraw violations (withdrawViolation). A withdrawn or expired row is greyed. Its pager keeps the page's
    other cursors (ShowPerson::KEPT) and redraws every paged card (ShowPerson::PAGED).

    Under it, side by side from the medium breakpoint (<x-grid two>): the card Tally (the part #personViolationTally), from
    the person's read ($person->violations): the points now, the suspension and ending thresholds ($suspendAt,
    $endAt, "Not shown" where the settings could not be read), how many count, and a badge where a threshold is
    reached; Review in its head opens the form of a review of the newest counting violation, for the board,
    while one counts, drawn disabled where the caller may not review violations (reviewViolation). And the card
    Last review (the part #personLastReview): the newest review among the person's newest violations, the first page's ($lastReviewed) with who and when, or
    that there is none. Withdraw and Review redraw the three cards, the Summary and the activity
    (PersonViolationsReader::PARTS). Each press carries the list the person's page was opened from.
--}}
@use('App\Http\Controllers\Admin\People\PersonViolationsReader')
@use('App\Http\Controllers\Admin\People\ShowPerson')
@use('App\Http\Controllers\Admin\Violations\ViolationModals')
@use('App\Support\Admin\PersonSections')
@use('App\Support\Admin\ViolationWords')
@use('App\Support\Api\ShownRefusal')
@php
    $violationList = \App\Support\Admin\Lists\ListAddress::keptFrom(request());
    $onPerson = [...$violationList, ViolationModals::ON => ViolationModals::PERSON];
    $tally = $person->violations;
    $threshold = $tally === null ? null : ViolationWords::threshold($tally->thresholdReached);
@endphp
<x-record-section :id="PersonSections::VIOLATIONS" title="Violations" testid="sectionViolations">
    <x-card title="Violations" id="personViolationsTitle" part="personViolations" flush testid="personViolations" :level="3">
        <x-slot:actions>
            <x-button variant="primary" small :href="route('admin.people.violations.create', ['personId' => $person->id, ...$violationList])" operation="recordViolation" testid="recordViolation">Record violation</x-button>
        </x-slot:actions>
        @if ($violations instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$violations" /></div>
        @elseif ($violations === null || $violations->items === [])
            <x-empty testid="noPersonViolations">No violation is recorded on them.</x-empty>
        @else
            <x-table label="Violations of the person" :headings="['Day', 'Type', 'Points', 'Status', 'What happened', 'Recorded by', 'Actions']" actions>
                @foreach ($violations->items as $violation)
                    @php($counts = ViolationWords::counts($violation))
                    <tr data-testid="personViolation" @class(['text-secondary' => ! $counts])>
                        <td><x-moment :at="$violation->occurredAt" day /></td>
                        <td>{{ $violation->violationType->name }}</td>
                        <td>{{ $violation->points ?? '—' }}</td>
                        <td>
                            <x-status :tone="ViolationWords::tone($violation->status)">{{ ViolationWords::status($violation->status) }}</x-status>
                            @if ($counts)
                                <span class="d-block small text-secondary">until <x-moment :at="$violation->countsUntil" day /></span>
                            @elseif (ViolationWords::withdrawn($violation) && $violation->withdrawReason !== null)
                                <span class="d-block small" data-testid="withdrawReason">{{ $violation->withdrawReason }}</span>
                            @endif
                        </td>
                        <td>{{ ViolationWords::shortly($violation->happened) }}</td>
                        <td>{{ ViolationWords::recordedBy($violation) ?? '—' }}</td>
                        <td>
                            <div class="btn-list">
                                <x-button small :href="route('admin.violations.show', ['violationId' => $violation->id, \App\Support\Admin\Lists\ListAddress::FIELD => route(ShowPerson::ROUTE, ['personId' => $person->id], false)])" testid="openViolation" :of="$violation->violationType->name">Open</x-button>
                                @unless (ViolationWords::withdrawn($violation))
                                    <x-button small :href="route('admin.violations.withdraw', ['violationId' => $violation->id, ...$onPerson])" modal :target="\App\Http\Controllers\Admin\People\PersonViolationsReader::PARTS" operation="withdrawViolation" testid="withdrawViolation" :of="$violation->violationType->name">Withdraw</x-button>
                                @endunless
                            </div>
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        @if ($violations !== null && ! $violations instanceof ShownRefusal)
            <x-admin.pager :list="$violations" :target="\App\Http\Controllers\Admin\People\ShowPerson::PAGED" footer
                           :first="$violationsCursor !== null ? route(ShowPerson::ROUTE, ['personId' => $person->id, ...ShowPerson::kept(request(), [PersonViolationsReader::CURSOR => null])]) : null"
                           :previous="$violations->previousCursor !== null ? route(ShowPerson::ROUTE, ['personId' => $person->id, ...ShowPerson::kept(request(), [PersonViolationsReader::CURSOR => $violations->previousCursor])]) : null"
                           :next="$violations->nextCursor !== null ? route(ShowPerson::ROUTE, ['personId' => $person->id, ...ShowPerson::kept(request(), [PersonViolationsReader::CURSOR => $violations->nextCursor])]) : null" label="Pages of the violations" />
        @endif
    </x-card>
    <x-grid class="mt-3" two>
        <x-card title="Tally" id="personViolationTallyTitle" part="personViolationTally" testid="violationTally" :level="3">
            @if ($tally !== null && $tally->counting > 0)
                <x-slot:actions>
                    <x-button small :href="route('admin.people.violations.review', ['personId' => $person->id, ...$violationList])" modal :target="\App\Http\Controllers\Admin\People\PersonViolationsReader::PARTS" operation="reviewViolation" testid="reviewNewestViolation">Review</x-button>
                </x-slot:actions>
            @endif
            @if ($tally === null)
                <x-empty testid="noTally">{{ \App\Support\Kit\NoPermission::WORDS }}</x-empty>
            @else
                <dl class="mb-0">
                    <dt>Points now</dt><dd data-testid="tallyPoints" @class(['text-danger' => $threshold !== null])>{{ $tally->points }}</dd>
                    <dt>Suspension at</dt><dd data-testid="tallySuspendAt">{{ $suspendAt === null ? 'Not shown' : ViolationWords::points($suspendAt) }}</dd>
                    <dt>Ending the membership at</dt><dd data-testid="tallyEndAt">{{ $endAt === null ? 'Not shown' : ViolationWords::points($endAt) }}</dd>
                    <dt>Counting violations</dt><dd data-testid="tallyCounting">{{ $tally->counting }}</dd>
                </dl>
                @if ($threshold !== null)
                    <div class="mt-2"><x-status tone="danger" data-testid="tallyThreshold">{{ $threshold }}</x-status></div>
                    <p class="small text-secondary mt-2 mb-0">The points reach this threshold. Suspend is in More at the top; Review records that the board decided otherwise.</p>
                @endif
            @endif
        </x-card>
        <x-card title="Last review" id="personLastReviewTitle" part="personLastReview" testid="lastReview" :level="3">
            @if ($lastReviewed?->review !== null)
                <p class="mb-1" data-testid="lastReviewWords">{{ $lastReviewed->review->words }}</p>
                <p class="small text-secondary mb-0">{{ $lastReviewed->review->reviewedBy?->name ?? $lastReviewed->review->reviewedByIntegrationKey?->name ?? 'The board' }}, <x-moment :at="$lastReviewed->review->reviewedAt" day />, on {{ $lastReviewed->violationType->name }}</p>
            @else
                <x-empty testid="noLastReview">The board has not reviewed a violation of theirs.</x-empty>
            @endif
        </x-card>
    </x-grid>
</x-record-section>
