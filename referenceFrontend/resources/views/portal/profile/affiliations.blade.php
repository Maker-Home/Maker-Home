{{--
    What the section Affiliations of the person's own profile holds (App\Http\Controllers\Portal\Profile\ShowProfile,
    MEM-23), to read with no press, the section's card running to its edges: one line for each affiliation for a
    lower price, newest first, "{type}, until {day}" for one that holds, and, muted, "{type}, ended {day}" for
    one ended early or run out. Nothing of who recorded or ended it, or why. With none, "You hold no affiliations."
    Given $affiliations, the include `affiliations` of the person's read, $affiliationsZone, the organization's time zone, and $affiliationsRefused, the server's refusal, which
    the section says in its words.
--}}
@php
    $day = static fn (string $on): string => \DateTimeImmutable::createFromFormat('!Y-m-d', substr($on, 0, 10))?->format('j M Y') ?? $on;
@endphp
<div id="profileAffiliations" data-testid="profileAffiliations">
    @if (($affiliationsRefused ?? null) !== null)
        <div class="card-body"><x-refusal :refusal="$affiliationsRefused" /></div>
    @elseif ($affiliations === [])
        <div class="card-body" data-testid="noAffiliations"><p class="mb-0">You hold no affiliations.</p></div>
    @else
        <div class="list-group list-group-flush">
            @foreach ($affiliations as $affiliation)
                <div @class(['list-group-item', 'text-secondary' => ! $affiliation->holds]) data-testid="{{ $affiliation->holds ? 'affiliationLine' : 'affiliationEnded' }}">
                    @if ($affiliation->holds)
                        {{ $affiliation->affiliationType->name }}, until {{ $day($affiliation->runsOutOn) }}
                    @elseif ($affiliation->endedAt !== null)
                        {{ $affiliation->affiliationType->name }}, ended {{ $affiliation->endedAt->setTimezone($affiliationsZone)->format('j M Y') }}
                    @else
                        {{ $affiliation->affiliationType->name }}, ended {{ $day($affiliation->runsOutOn) }}
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</div>
