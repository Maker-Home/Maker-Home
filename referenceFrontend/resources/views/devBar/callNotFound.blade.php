{{--
    A call the development bar cannot open (App\Http\Controllers\DevBar\ShowApiCall): this browser's
    session keeps no call of that id, or its time has run out. It says so in a plain sentence. Like the
    page of a call, it passes the system's own name, so it makes no call that would be kept.
--}}
<x-layouts.public title="Call not found" width="reading" :site-name="\App\Services\Admin\OrganizationTime::NO_NAME">
    <div class="page-header d-print-none">
        <h1 class="page-title">Call not found</h1>
    </div>
    <div class="card" data-testid="devCallNotFound">
        <div class="card-body">
            <p class="mb-0">This call is no longer kept. A call is kept for a short time, and only for the browser that made it.</p>
        </div>
    </div>
</x-layouts.public>
