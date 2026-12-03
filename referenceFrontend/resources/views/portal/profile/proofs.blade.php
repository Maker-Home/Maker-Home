{{--
    What the section Proofs of the person's own profile holds (App\Http\Controllers\Portal\Profile\ShowProfile,
    MEM-23), to read with no press, the section's card running to its edges: one line for each proof for a
    lower price, newest first, "{type}, until {day}" for one that holds, and, muted, "{type}, ended {day}" for
    one ended early or run out. Nothing of who recorded or ended it, or why. With none, "You hold no proofs."
    Given $proofs, the include `proofs` of the person's read, $proofsZone, the organization's time zone, and $proofsRefused, the server's refusal, which
    the section says in its words.
--}}
@php
    $day = static fn (string $on): string => \DateTimeImmutable::createFromFormat('!Y-m-d', substr($on, 0, 10))?->format('j M Y') ?? $on;
@endphp
<div id="profileProofs" data-testid="profileProofs">
    @if (($proofsRefused ?? null) !== null)
        <div class="card-body"><x-refusal :refusal="$proofsRefused" /></div>
    @elseif ($proofs === [])
        <div class="card-body" data-testid="noProofs"><p class="mb-0">You hold no proofs.</p></div>
    @else
        <div class="list-group list-group-flush">
            @foreach ($proofs as $proof)
                <div @class(['list-group-item', 'text-secondary' => ! $proof->holds]) data-testid="{{ $proof->holds ? 'proofLine' : 'proofEnded' }}">
                    @if ($proof->holds)
                        {{ $proof->proofType->name }}, until {{ $day($proof->runsOutOn) }}
                    @elseif ($proof->endedAt !== null)
                        {{ $proof->proofType->name }}, ended {{ $proof->endedAt->setTimezone($proofsZone)->format('j M Y') }}
                    @else
                        {{ $proof->proofType->name }}, ended {{ $day($proof->runsOutOn) }}
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</div>
