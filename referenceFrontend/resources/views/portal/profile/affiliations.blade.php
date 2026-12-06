{{--
    What the section Affiliations of the person's own profile holds (App\Http\Controllers\Portal\Profile\ShowProfile,
    MEM-23), to read with no press, the section's card running to its edges: one line for each affiliation for a
    lower price, newest first, "{type}, until {day}" for one that holds, and, muted, "{type}, ended {day}" for
    one ended early or run out. Nothing of who recorded or ended it, or why. With none, "You hold no affiliations."
    Given $affiliations, the include `affiliations` of the person's read, $affiliationsZone, the organization's time zone, and $affiliationsRefused, the server's refusal, which
    the section says in its words.
--}}
@use('App\Support\Admin\MembershipWords')
<div id="profileAffiliations" data-testid="profileAffiliations">
    @if (($affiliationsRefused ?? null) !== null)
        <div class="card-body"><x-refusal :refusal="$affiliationsRefused" /></div>
    @elseif ($affiliations === [])
        <div class="card-body"><x-empty testid="noAffiliations">You hold no affiliations.</x-empty></div>
    @else
        <div class="list-group list-group-flush">
            @foreach ($affiliations as $affiliation)
                <div @class(['list-group-item', 'text-secondary' => ! $affiliation->holds]) data-testid="{{ $affiliation->holds ? 'affiliationLine' : 'affiliationEnded' }}">
                    @if ($affiliation->holds)
                        {{ $affiliation->affiliationType->name }}, until {{ MembershipWords::day(substr($affiliation->runsOutOn, 0, 10)) }}
                    @elseif ($affiliation->endedAt !== null)
                        {{ $affiliation->affiliationType->name }}, ended <x-moment :at="$affiliation->endedAt" day />
                    @else
                        {{ $affiliation->affiliationType->name }}, ended {{ MembershipWords::day(substr($affiliation->runsOutOn, 0, 10)) }}
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</div>
