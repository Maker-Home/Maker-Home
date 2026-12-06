{{--
    The development bar (docs/design.md D236, R571): drawn by the page shell at the foot of every page for
    a signed-in person who has it on (App\Services\DevBar\DevBarChoice, a choice of Preferences), on any
    site. It lists each call to the API the page made, from the one
    recorder (App\Services\Api\RecordingApiTransport), with those of the request that redirected here
    first: the operation, the method and path, the status and a refusal's code, the time taken, and the
    server's id for the call, which its log lines carry. The path shows its own ids and a query its names
    alone; no header, token, key or body is ever here. A call sent with others in one round says so ("Sent
    with 3 others"), and one sent from the pool in a round of its own says "Sent alone"; its time is its own
    transfer's. The summary gives the time the page waited beside the sum of the calls' times: a round is
    waited for once.

    Where the call is kept for this browser's session (D275, R665), which is only where the frontend runs
    in development, its line is a link to the page that
    opens it, App\Http\Controllers\DevBar\ShowApiCall: its request and its response whole, masked. With
    script off the link opens that page; with script (assets/modal.js) the page is shown in the modal,
    over this one. The link carries the call's id and nothing else. The call's page changes nothing, so the
    link is marked a page of its own (data-mh-page) and names no part of the page under it. On any other
    site nothing is kept, and each line is the call's facts with no link.

    With script off it is a plain list at the foot of the page. With script (assets/devBar.js, with
    assets/devBar.css) it is a thin strip fixed to the foot of the window, closed until it is opened, that
    says how many calls the page made and how long they took together, marked when one was refused or
    failed; opened, the list slides up over the page. Whether it is open is remembered in the browser.
--}}
@php
    $calls = app(\App\Services\Api\ApiCallLog::class)->shown();
    $count = count($calls);
    $milliseconds = array_sum(array_map(static fn (\App\Support\Api\ApiCallRecord $call): int => $call->milliseconds, $calls));
    $waited = app(\App\Services\Api\ApiCallLog::class)->waitedMilliseconds();
    $failed = count(array_filter($calls, static fn (\App\Support\Api\ApiCallRecord $call): bool => $call->failed()));
    $summary = match ($count) {
        0 => 'No calls to the member system',
        1 => '1 call to the member system, '.\App\Support\Admin\SystemWords::number($milliseconds).' ms',
        default => $count.' calls to the member system, '.\App\Support\Admin\SystemWords::number($waited).' ms waiting, '.\App\Support\Admin\SystemWords::number($milliseconds).' ms in all',
    };
    if ($failed > 0) {
        $summary .= $failed === 1 ? ', 1 refused or failed' : ', '.$failed.' refused or failed';
    }
@endphp
<section @class(['mh-devbar', 'mh-devbar--failed' => $failed > 0]) data-mh-devbar data-testid="devBar" aria-label="Calls this page made to the member system">
    <p class="mh-devbar__strip"><span class="mh-devbar__summary" data-mh-devbar-summary>{{ $summary }}</span></p>
    <div class="mh-devbar__list" id="mhDevBarList" data-mh-devbar-list>
        @if ($count === 0)
            <p class="mh-devbar__empty">This page asked nothing of the member system.</p>
        @else
            <ol class="mh-devbar__calls">
                @foreach ($calls as $call)
                    <li @class(['mh-devbar__call', 'mh-devbar__call--failed' => $call->failed()]) data-testid="devBarCall">
                        @if ($call->keptId !== null)
                            <a class="mh-devbar__open" href="{{ route('devBar.call', ['callId' => $call->keptId]) }}" data-mh-modal data-mh-page data-testid="devBarCallOpen">
                        @endif
                        <span class="mh-devbar__operation">{{ $call->operation === '' ? 'Operation not known' : $call->operation }}</span>
                        <code class="mh-devbar__path">{{ $call->method }} {{ $call->path }}@if ($call->queryNames !== [])?{{ implode('&', $call->queryNames) }}@endif</code>
                        <span class="mh-devbar__fact">Response {{ $call->status }}@if ($call->refusalCode !== null), refused: <code>{{ $call->refusalCode }}</code>@endif</span>
                        <span class="mh-devbar__fact">{{ $call->milliseconds }} ms</span>
                        @if ($call->sentWith() !== null)
                            <span class="mh-devbar__fact" data-testid="devBarCallRound">{{ $call->sentWith() }}</span>
                        @endif
                        <span class="mh-devbar__fact">Request id @if ($call->requestId !== null)<code>{{ $call->requestId }}</code>@else none given @endif</span>
                        @if ($call->keptId !== null)
                            </a>
                        @endif
                        @if ($call->beforeRedirect)
                            <span class="mh-devbar__note">Made before the page that sent you here</span>
                        @endif
                    </li>
                @endforeach
            </ol>
        @endif
    </div>
</section>
