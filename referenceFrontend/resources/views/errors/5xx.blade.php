{{-- A failure that is not the person's doing; the request's id finds it in the log. The exception's own text is never shown. --}}
<x-layouts.public title="Something went wrong">
    <x-page-header title="Something went wrong" />
    <div class="card" data-testid="errorPage">
        <div class="card-body">
            <p class="mb-0">The page could not be loaded just now. Try again in a minute.</p>
        </div>
    </div>
</x-layouts.public>
