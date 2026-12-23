{{--
    The section Certifications of a profile (App\Support\Portal\CertificationLines, POR-9, CERT-6, CERT-8),
    the person's own or a child's their guardian reads, as the part $part, its card running to its edges
    (<x-record-section card flush>). $certifications are the lines, counting first; $own whether they are the
    reader's own, when the line under a certification a role of theirs needs says the role stops working;
    $name whose they are otherwise; $certificationsRefused the server's refusal, said in its words. Each
    document a certification carries is linked by its title (portal.documents.carried) while the certification
    can still be theirs. With none, a sentence and a link to the Classes page.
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
                            When it expires you also lose:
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
                        <div><a href="{{ $certification['renew']['href'] }}" data-testid="renewCertification">Renew: {{ $certification['renew']['program'] }}</a></div>
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</div>
