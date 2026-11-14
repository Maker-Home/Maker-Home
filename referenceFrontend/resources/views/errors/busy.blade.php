{{--
    A request that waited too long for another request of the same browser to finish (config/session.php):
    nothing was done, and the person tries again. It is not an error page: nothing failed.
--}}
<x-layouts.public title="Try again">
    <div class="page-header d-print-none">
        <h1 class="page-title">Try again</h1>
    </div>
    <div class="card" data-testid="busy">
        <div class="card-body">
            <p class="mb-0">Another page you opened in this browser was still being answered, so nothing was done here. Wait a moment and try again.</p>
        </div>
    </div>
</x-layouts.public>
