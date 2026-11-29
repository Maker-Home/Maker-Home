{{--
    What the section Certifications of a profile holds (App\Support\Portal\CertificationLines), the person's
    own or a child's their guardian reads, to read with no press, the section's card running to its edges
    (<x-record-section card flush>), as the part $part: one line for each certification held that
    counts now, with "Expires {day}" or "Does not expire", then each that has stopped counting, muted, with
    "Expired {day}" or "Revoked {day}". Where it may be renewed now, the line links its refresher course's
    page, and under one that carries permissions what the person also loses when it runs out, one to a line; on the
    reader's own card, under one that a role of theirs needs, that the role stops working when it runs out; and each document it carries that the server gives,
    a link to its page by its title (portal.documents.carried), while the certification can still be
    theirs. With none, a sentence and a link to the Classes page. Given $certifications, the lines; $own,
    whether they are the reader's own; $name, whose they are otherwise; $part, the card's part; and
    $certificationsRefused, the server's refusal, which the section says in its words.
--}}
<div id="{{ $part }}" data-mh-part data-testid="{{ $part }}">
    @if (($certificationsRefused ?? null) !== null)
        <div class="card-body"><x-refusal :refusal="$certificationsRefused" /></div>
    @elseif ($certifications === [])
        <div class="card-body" data-testid="noCertifications">
            <p>{{ $own ? 'You hold no certifications yet.' : $name.' holds no certifications yet.' }}</p>
            <a href="{{ route('portal.classes') }}">See the classes</a>
        </div>
    @else
        <div class="list-group list-group-flush">
            @foreach ($certifications as $certification)
                <div @class(['list-group-item', 'text-secondary' => ! $certification['counts']]) data-testid="{{ $certification['counts'] ? 'certificationLine' : 'certificationStopped' }}">
                    <span class="fw-bold">{{ $certification['name'] }}</span>@if ($certification['when'] !== ''): {{ $certification['when'] }}@endif
                    @if (($certification['loses'] ?? null) !== null)
                        <div class="small" data-testid="certificationLoses">
                            When it runs out you also lose:
                            <ul class="mb-0">
                                @foreach ($certification['loses'] as $lost)
                                    <li>{{ $lost }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                    @if ($own)
                        @foreach ($certification['roles'] ?? [] as $stops)
                            <div class="small" data-testid="certificationStopsRole">{{ $stops }}</div>
                        @endforeach
                    @endif
                    @include('portal.documents.carried', ['documents' => $certification['documents'] ?? [], 'layout' => 'lines', 'testid' => 'certificationDocuments'])
                    @if ($certification['renew'] !== null)
                        <div><a href="{{ $certification['renew']['href'] }}" data-testid="renewCertification">Renew: {{ $certification['renew']['course'] }}</a></div>
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</div>
