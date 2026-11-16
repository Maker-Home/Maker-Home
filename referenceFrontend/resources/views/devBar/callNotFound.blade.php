{{--
    A call the development bar cannot open (App\Http\Controllers\DevBar\ShowApiCall): this browser's
    session keeps no call of that id, or its time has run out. It says so in a plain sentence.
--}}
<x-layouts.public title="Call not found" width="reading">
    <div class="page-header d-print-none">
        <h1 class="page-title">Call not found</h1>
    </div>
    <div class="card" data-testid="devCallNotFound">
        <div class="card-body">
            <p class="mb-0">This call is no longer kept. A call is kept for a short time, and only for the browser that made it.</p>
        </div>
    </div>
</x-layouts.public>
