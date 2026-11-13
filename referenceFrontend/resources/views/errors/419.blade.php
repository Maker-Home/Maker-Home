{{-- A form whose forgery secret was missing or out of date (docs/design.md SEC-18). The exception's own text is never shown. --}}
<x-layouts.public title="Page expired">
    <div class="page-header d-print-none">
        <h1 class="page-title">Page expired</h1>
    </div>
    <div class="card" data-testid="errorPage">
        <div class="card-body">
            <p class="mb-0">This page was open too long, or was opened elsewhere. Go back, reload it and try again.</p>
        </div>
    </div>
</x-layouts.public>
