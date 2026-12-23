{{--
    One call the development bar lists ($call), opened as a page or in the modal, for a developer (API-9):
    its request and its response, each with its line, its headers and its body, as they were kept, masked.
    Every value is drawn as text, so a body that holds markup or a script is shown as text. It passes the
    system's own name to the layout, so opening a call makes no call of its own, and what the shell calls
    is not kept beside it to push an older one out.
--}}
@php
    $statusText = \Symfony\Component\HttpFoundation\Response::$statusTexts[$call->status] ?? '';
@endphp
<x-layouts.public title="A call to the member system" :site-name="\App\Services\Admin\OrganizationTime::NO_NAME">
    <x-modal-page read-only class="mh-devcall" :title="$call->operation === '' ? 'Operation not known' : $call->operation" id="devCall" testid="devCall"
                  :back="url()->previous(route('public.home'))">
        <section class="mh-devcall__part" aria-labelledby="devCallRequest" data-testid="devCallRequest">
            <h2 class="mh-devcall__heading" id="devCallRequest">Request</h2>
            <p class="mh-devcall__line"><code>{{ $call->method }} {{ $call->url }}</code></p>
            @include('devBar.callPart', ['part' => 'devCallRequest', 'headers' => $call->requestHeaders, 'body' => $call->requestBody])
        </section>
        <section @class(['mh-devcall__part', 'mh-devcall__part--failed' => $call->failed()]) aria-labelledby="devCallResponse" data-testid="devCallResponse">
            <h2 class="mh-devcall__heading" id="devCallResponse">Response</h2>
            <p class="mh-devcall__line"><code>{{ $call->status }}@if ($statusText !== '') {{ $statusText }}@endif</code>, {{ $call->milliseconds }} ms</p>
            @include('devBar.callPart', ['part' => 'devCallResponse', 'headers' => $call->responseHeaders, 'body' => $call->responseBody])
        </section>
    </x-modal-page>
</x-layouts.public>
