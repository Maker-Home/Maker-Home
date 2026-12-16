{{--
    The development bar (docs/design.md D236, R571, section 5.4): drawn by the page shell at the foot of every
    page for a signed-in person who has it on (App\Services\DevBar\DevBarChoice, a choice of Preferences), on
    any site. It is a table of each call to the API the page made, from the one recorder
    (App\Services\Api\RecordingApiTransport), on one timeline (App\Services\DevBar\DevBarTimeline): the
    number, the operation, the request (method and path, a query by its names alone), the status and a
    refusal's code, the time, the call's bar on the timeline, and the server's id for the call, which its
    log lines carry. A renewal of the person's token is a call of its own, `renewToken`, where it ran. No
    header, token, key or body is ever here.

    The timeline's head is its axis, the page's time. Each call's bar stands where the call went out: the
    server's boot, the server's work with the database's time as a strip along it, and the wire, as the
    answer's Server-Timing header gives them (App\Support\Api\ServerTiming); its hover gives the exact
    numbers. A refused or failed call is red. The Page row under the calls gives the page's time, its bar with
    the frontend's own time at either end of the calls' span, and the server's, the database's and the
    frontend's time. A legend names the colours. The calls of the request that redirected here stand first,
    under a group row of their own, on that request's own timeline, then the group row of this page; the
    numbering runs through both.

    A bar's place and width are a share of its timeline in data attributes, which assets/devBar.js sets on
    the element, inside the content security policy: with script off the bars draw nothing and the table
    stands without them, the times in the Time column and each bar's hover in its row.

    Where the call is kept for this browser's session (docs/design.md section 5.4), its operation and its
    request are each a link to the page that opens it, App\Http\Controllers\DevBar\ShowApiCall: its request and its response whole,
    masked. With script off the link opens that page; with script (assets/modal.js) the page is shown in the
    modal, over this one. The link carries the call's id and nothing else. The call's page changes nothing,
    so the link is marked a page of its own (data-mh-page) and names no part of the page under it.

    With script off it is a plain table at the foot of the page. With script (assets/devBar.js, with
    assets/devBar.css) it is a thin strip fixed to the foot of the window, closed until it is opened, that
    gives the page's time, the calls' count and the time the page waited for them, and a small stacked bar of
    the page, marked when a call was refused or failed; opened, the table slides up over the page. Whether it
    is open is remembered in the browser.
--}}
@php
    $timeline = \App\Services\DevBar\DevBarTimeline::of(app(\App\Services\Api\ApiCallLog::class));
@endphp
<section @class(['mh-devbar', 'mh-devbar--failed' => $timeline->failed > 0]) data-mh-devbar data-testid="devBar" aria-label="Calls this page made to the member system">
    <p class="mh-devbar__strip"><span class="mh-devbar__summary" data-mh-devbar-summary data-testid="devBarSummary"><span class="mh-devbar__page">{{ $timeline->pageWords() }}</span> <span class="mh-devbar__sep" aria-hidden="true">·</span> <span>{{ $timeline->callWords() }}</span>@if ($timeline->failed > 0) <span class="mh-devbar__refused" data-testid="devBarRefused">{{ $timeline->failed }} refused</span>@endif
        @if ($timeline->strip !== [])
            <span class="mh-devbar__mini" title="{{ $timeline->stripTitle }}" data-testid="devBarMini">@foreach ($timeline->strip as $segment)<i class="mh-devbar__seg mh-devbar__seg--{{ $segment['phase'] }}" data-mh-start="{{ $segment['start'] }}" data-mh-width="{{ $segment['width'] }}"></i>@endforeach</span>
        @endif
        <span class="mh-devbar__chevron" aria-hidden="true"></span></span></p>
    <div class="mh-devbar__list" id="mhDevBarList" data-mh-devbar-list>
        @if ($timeline->count === 0)
            <p class="mh-devbar__empty">This page asked nothing of the member system.</p>
        @else
            <table class="mh-devbar__table" data-testid="devBarTable">
                <thead>
                    <tr>
                        <th class="mh-devbar__number" scope="col"><span class="visually-hidden">Call</span></th>
                        <th class="mh-devbar__operation-head" scope="col">Operation</th>
                        <th class="mh-devbar__request mh-devbar__wide" scope="col">Request</th>
                        <th class="mh-devbar__status" scope="col">Status</th>
                        <th class="mh-devbar__time" scope="col">Time</th>
                        <th class="mh-devbar__timeline" scope="col"><span class="visually-hidden">Timeline</span><span class="mh-devbar__axis" aria-hidden="true" data-testid="devBarAxis">@foreach ($timeline->ticks as $index => $tick)<span class="mh-devbar__tick mh-devbar__tick--{{ $index }}">{{ $tick['label'] }}</span>@endforeach</span></th>
                        <th class="mh-devbar__id mh-devbar__wide" scope="col">Request id</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($timeline->groups() as $group)
                        @if ($group['heading'] !== null)
                            <tr class="mh-devbar__group" data-testid="devBarGroup"><td colspan="7">{{ $group['heading'] }}</td></tr>
                        @endif
                        @foreach ($group['rows'] as $row)
                            @php($call = $row['call'])
                            <tr @class(['mh-devbar__call', 'mh-devbar__call--failed' => $call->failed()]) data-testid="devBarCall">
                                <td class="mh-devbar__number">{{ $row['number'] }}</td>
                                <td class="mh-devbar__operation">@if ($call->keptId !== null)<a class="mh-devbar__open" href="{{ route('devBar.call', ['callId' => $call->keptId]) }}" data-mh-modal data-mh-page data-testid="devBarCallOpen">{{ \App\Services\DevBar\DevBarTimeline::operation($call) }}</a>@else{{ \App\Services\DevBar\DevBarTimeline::operation($call) }}@endif</td>
                                <td class="mh-devbar__request mh-devbar__wide">@if ($call->keptId !== null)<a class="mh-devbar__open" href="{{ route('devBar.call', ['callId' => $call->keptId]) }}" data-mh-modal data-mh-page data-testid="devBarCallOpenRequest">@endif<code>{{ $call->method }} {{ $call->path }}@if ($call->queryNames !== [])?{{ implode('&', $call->queryNames) }}@endif</code>@if ($call->keptId !== null)</a>@endif</td>
                                <td class="mh-devbar__status">{{ $call->status }}@if ($call->refusalCode !== null) <code>{{ $call->refusalCode }}</code>@endif</td>
                                <td class="mh-devbar__time">{{ \App\Support\Admin\SystemWords::number($call->milliseconds) }} ms</td>
                                <td class="mh-devbar__timeline"><span class="mh-devbar__track" title="{{ $row['title'] }}" data-testid="devBarCallBar">@foreach ($row['segments'] as $segment)<i class="mh-devbar__seg mh-devbar__seg--{{ $segment['phase'] }}" data-mh-start="{{ $segment['start'] }}" data-mh-width="{{ $segment['width'] }}"></i>@endforeach</span></td>
                                <td class="mh-devbar__id mh-devbar__wide">@if ($call->requestId !== null && $call->keptId !== null)<a class="mh-devbar__open" href="{{ route('devBar.call', ['callId' => $call->keptId]) }}" data-mh-modal data-mh-page data-testid="devBarCallOpenId"><code>{{ $call->requestId }}</code></a>@elseif ($call->requestId !== null)<code>{{ $call->requestId }}</code>@endif</td>
                            </tr>
                        @endforeach
                    @endforeach
                    <tr class="mh-devbar__total" data-testid="devBarPage">
                        <td class="mh-devbar__number"></td>
                        <td>Page</td>
                        <td class="mh-devbar__wide"></td>
                        <td></td>
                        <td class="mh-devbar__time">{{ \App\Support\Admin\SystemWords::number($timeline->pageMilliseconds) }} ms</td>
                        <td class="mh-devbar__timeline"><span class="mh-devbar__track" title="{{ $timeline->pageTitle() }}">@foreach ($timeline->pageSegments as $segment)<i class="mh-devbar__seg mh-devbar__seg--{{ $segment['phase'] }}" data-mh-start="{{ $segment['start'] }}" data-mh-width="{{ $segment['width'] }}"></i>@endforeach</span></td>
                        <td class="mh-devbar__wide"></td>
                    </tr>
                </tbody>
            </table>
            <p class="mh-devbar__account" data-testid="devBarPageAccount">{{ $timeline->pageSummary }}</p>
            <p class="mh-devbar__legend" data-testid="devBarLegend">
                @foreach (['boot' => 'Server boot', 'work' => 'Server work', 'database' => 'Database', 'wire' => 'Wire', 'frontend' => 'Frontend', 'failed' => 'Refused or failed'] as $phase => $name)
                    <span class="mh-devbar__key"><i class="mh-devbar__swatch mh-devbar__seg--{{ $phase }}"></i>{{ $name }}</span>
                @endforeach
            </p>
        @endif
    </div>
</section>
