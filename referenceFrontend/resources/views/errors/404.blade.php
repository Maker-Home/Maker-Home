{{-- A page that does not exist. The exception's own text is never shown. --}}
<x-layouts.public title="Page not found">
    <div class="page-header d-print-none">
        <h1 class="page-title">Page not found</h1>
    </div>
    <div class="card" data-testid="errorPage">
        <div class="card-body">
            <p class="mb-0">There is no page at this address.</p>
        </div>
    </div>
</x-layouts.public>
