{{-- A form whose forgery secret was missing or out of date (docs/design.md SEC-18). The exception's own text is never shown. --}}
<x-layouts.public title="Page expired">
    <x-page-header title="Page expired" />
    <div class="card" data-testid="errorPage">
        <div class="card-body">
            <p class="mb-0">This page was open too long, or was opened elsewhere. Go back, reload it and try again.</p>
        </div>
    </div>
</x-layouts.public>
