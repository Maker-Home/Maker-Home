{{--
    The Proofs card of a person's page (App\Http\Controllers\Admin\People\ShowPerson, MEM-23), in its side
    column under the ID check: $proofs is the include `proofs` of the person's read, newest first; null where
    the caller may not be given it, which draws no card; an IncludeStatus where it waits or could not be
    read. Each proof is a line, its type and the day it runs out, with who recorded it under it; one ended
    early is greyed with the day and the reason, and one run out is greyed. "No proofs." where none. Record a
    proof opens its form in a modal, drawn disabled without recordProof, and on the caller's own record
    ($own), where the card says that nobody records their own. End is drawn on each proof that holds, disabled
    without endProof. The card is the part proofs, and each save redraws it (ShowPerson::PROOFS).
--}}
@use('App\Support\Admin\IncludeStatus')
@php
    $day = static fn (string $on): string => \DateTimeImmutable::createFromFormat('!Y-m-d', substr($on, 0, 10))?->format('j M Y') ?? $on;
    $moment = static fn (\DateTimeImmutable $at): string => $at->setTimezone($zone)->format('j M Y');
    $ownWords = "You can't record your own proof. Another person records it.";
    $list = $fromList ?? [];
@endphp
@if ($proofs !== null)
    <section class="card" aria-labelledby="proofsTitle" data-testid="proofs" id="proofs" data-mh-part>
        <div class="card-header">
            <h2 class="card-title" id="proofsTitle">Proofs</h2>
            <div class="card-actions">
                <x-button :href="route('admin.people.proofs.create', ['personId' => $person->id, ...$list])" modal :target="\App\Http\Controllers\Admin\People\ShowPerson::PROOFS" testid="recordProof" operation="recordProof" :when="! $own">Record a proof</x-button>
            </div>
        </div>
        <div class="card-body">
            @if ($own)
                <p class="text-secondary small" data-testid="ownProofs">{{ $ownWords }}</p>
            @endif
            @if ($proofs instanceof IncludeStatus)
                <p class="mb-0" data-testid="proofsNotShown">{{ $proofs->sentence() }}</p>
            @elseif ($proofs->items === [])
                <p class="mb-0" data-testid="noProofs">No proofs.</p>
            @else
                <ul class="list-unstyled mb-0">
                    @foreach ($proofs->items as $proof)
                        <li @class(['mb-2', 'text-secondary' => ! $proof->holds]) data-testid="proof">
                            <div class="d-flex align-items-start justify-content-between gap-2">
                                <span data-testid="proofLine">{{ $proof->proofType->name }} · runs out {{ $day($proof->runsOutOn) }}</span>
                                @if ($proof->holds)
                                    <x-button small :href="route('admin.people.proofs.end', ['personId' => $person->id, 'proofId' => $proof->id, ...$list])" modal :target="\App\Http\Controllers\Admin\People\ShowPerson::PROOFS" testid="endProof" operation="endProof">End</x-button>
                                @endif
                            </div>
                            @if ($proof->recordedBy !== null)
                                <small class="d-block text-secondary" data-testid="recordedBy">Recorded by {{ $proof->recordedBy->name }}</small>
                            @endif
                            @if ($proof->endedAt !== null)
                                <small class="d-block" data-testid="ended">Ended {{ $moment($proof->endedAt) }}@if ($proof->endReason !== null): {{ $proof->endReason }}@endif</small>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </section>
@else
    <div id="proofs" data-mh-part hidden></div>
@endif
