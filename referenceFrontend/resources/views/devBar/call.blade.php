{{--
    One call the development bar lists, opened (docs/design.md D275, R665; App\Http\Controllers\DevBar\ShowApiCall).
    With script off a line of the bar opens it as this page; with script public/assets/modal.js shows the
    element marked data-mh-modal-body in the modal, over the page it was opened from. It has two parts,
    Request and Response: first the line a developer expects (the method and the address with its query;
    the status and the time taken), then the headers as a list, then the body, a JSON body indented. The
    headers that carry a credential, and the values of the fields that hold one, were masked before the
    call was kept. Every value is written with {{ }}, so a body that holds markup or a script is shown as
    text. Each body has a Copy button, drawn hidden, which public/assets/devBar.js shows and works: with
    script off there is none to press. It passes the system's own name to the layout, so opening a call
    makes no call of its own that would be kept beside it and push an older one out.
--}}
@php
    $statusText = \Symfony\Component\HttpFoundation\Response::$statusTexts[$call->status] ?? '';
@endphp
<x-layouts.public title="A call to the member system" :site-name="\App\Services\Admin\OrganizationTime::NO_NAME">
    <section class="mh-modal-page mh-devcall" data-mh-modal-body data-mh-modal-title-id="devCallTitle" aria-labelledby="devCallTitle" data-testid="devCall">
        <header class="mh-modal__header">
            <h1 class="mh-modal__title" id="devCallTitle">{{ $call->operation === '' ? 'Operation not known' : $call->operation }}</h1>
        </header>
        <div class="mh-modal__answer">
            <section class="mh-devcall__part" aria-labelledby="devCallRequest" data-testid="devCallRequest">
                <h2 class="mh-devcall__heading" id="devCallRequest">Request</h2>
                <p class="mh-devcall__line"><code>{{ $call->method }} {{ $call->address }}</code></p>
                @include('devBar.callPart', ['part' => 'devCallRequest', 'headers' => $call->requestHeaders, 'body' => $call->requestBody])
            </section>
            <section @class(['mh-devcall__part', 'mh-devcall__part--failed' => $call->failed()]) aria-labelledby="devCallResponse" data-testid="devCallResponse">
                <h2 class="mh-devcall__heading" id="devCallResponse">Response</h2>
                <p class="mh-devcall__line"><code>{{ $call->status }}@if ($statusText !== '') {{ $statusText }}@endif</code>, {{ $call->milliseconds }} ms</p>
                @include('devBar.callPart', ['part' => 'devCallResponse', 'headers' => $call->responseHeaders, 'body' => $call->responseBody])
            </section>
        </div>
        <footer class="mh-modal__actions">
            <x-button variant="primary" :href="url()->previous(route('public.home'))" data-mh-modal-close>Close</x-button>
        </footer>
    </section>
</x-layouts.public>
