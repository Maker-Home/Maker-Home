{{--
    The Affiliations card of a person's page (App\Http\Controllers\Admin\People\ShowPerson, MEM-23), in its side
    column under the ID check: $affiliations is the include `affiliations` of the person's read, newest first; null where
    the caller may not be given it, which draws no card; an IncludeStatus where it waits or could not be
    read. Each affiliation is a line, its type and the day it runs out, with who recorded it under it; one ended
    early is greyed with the day and the reason, and one run out is greyed. "No affiliations." where none. Record an
    affiliation opens its form in a modal, drawn disabled without recordAffiliation, and on the caller's own record
    ($own), where the card says that nobody records their own. End is drawn on each affiliation that holds, disabled
    without endAffiliation. The card is the part affiliations, and each save redraws it (ShowPerson::AFFILIATIONS).
--}}
@use('App\Support\Admin\IncludeStatus')
@php
    $day = static fn (string $on): string => \DateTimeImmutable::createFromFormat('!Y-m-d', substr($on, 0, 10))?->format('j M Y') ?? $on;
    $moment = static fn (\DateTimeImmutable $at): string => $at->setTimezone($zone)->format('j M Y');
    $ownWords = "You can't record your own affiliation. Another person records it.";
    $list = $fromList ?? [];
@endphp
@if ($affiliations !== null)
    <section class="card" aria-labelledby="affiliationsTitle" data-testid="affiliations" id="affiliations" data-mh-part>
        <div class="card-header">
            <h2 class="card-title" id="affiliationsTitle">Affiliations</h2>
            <div class="card-actions">
                <x-button :href="route('admin.people.affiliations.create', ['personId' => $person->id, ...$list])" modal :target="\App\Http\Controllers\Admin\People\ShowPerson::AFFILIATIONS" testid="recordAffiliation" operation="recordAffiliation" :when="! $own">Record an affiliation</x-button>
            </div>
        </div>
        <div class="card-body">
            @if ($own)
                <p class="text-secondary small" data-testid="ownAffiliations">{{ $ownWords }}</p>
            @endif
            @if ($affiliations instanceof IncludeStatus)
                <p class="mb-0" data-testid="affiliationsNotShown">{{ $affiliations->sentence() }}</p>
            @elseif ($affiliations->items === [])
                <p class="mb-0" data-testid="noAffiliations">No affiliations.</p>
            @else
                <ul class="list-unstyled mb-0">
                    @foreach ($affiliations->items as $affiliation)
                        <li @class(['mb-2', 'text-secondary' => ! $affiliation->holds]) data-testid="affiliation">
                            <div class="d-flex align-items-start justify-content-between gap-2">
                                <span data-testid="affiliationLine">{{ $affiliation->affiliationType->name }} · runs out {{ $day($affiliation->runsOutOn) }}</span>
                                @if ($affiliation->holds)
                                    <x-button small :href="route('admin.people.affiliations.end', ['personId' => $person->id, 'affiliationId' => $affiliation->id, ...$list])" modal :target="\App\Http\Controllers\Admin\People\ShowPerson::AFFILIATIONS" testid="endAffiliation" operation="endAffiliation">End</x-button>
                                @endif
                            </div>
                            @if ($affiliation->recordedBy !== null)
                                <small class="d-block text-secondary" data-testid="recordedBy">Recorded by {{ $affiliation->recordedBy->name }}</small>
                            @endif
                            @if ($affiliation->endedAt !== null)
                                <small class="d-block" data-testid="ended">Ended {{ $moment($affiliation->endedAt) }}@if ($affiliation->endReason !== null): {{ $affiliation->endReason }}@endif</small>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </section>
@else
    <div id="affiliations" data-mh-part hidden></div>
@endif
