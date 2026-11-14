{{--
    A failure after a form was sent (any request that is not a GET), that is not the person's doing: the
    action may have been done before the failure, so the page never says to try again, and the form drawn
    next would carry a new idempotency key (docs/design.md API-4, R128). The request's id finds it in the
    log. The exception's own text is never shown.
--}}
<x-layouts.public title="Something went wrong">
    <div class="page-header d-print-none">
        <h1 class="page-title">Something went wrong</h1>
    </div>
    <div class="card" data-testid="errorPage">
        <div class="card-body">
            <p class="mb-0">What you sent may have gone through. Look at what the system shows now before you send it again.</p>
        </div>
    </div>
</x-layouts.public>
