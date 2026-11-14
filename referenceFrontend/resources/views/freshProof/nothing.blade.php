{{--
    A return from the proof page that nothing waits for: already finished, or from another browser. With
    nothing waiting there is no face to belong to, so it is drawn in the public layout.
--}}
<x-layouts.public title="Nothing to finish">
    <div class="page-header d-print-none">
        <h1 class="page-title">Nothing to finish</h1>
    </div>
    <div class="card" data-testid="nothingToFinish">
        <div class="card-body">
            <p class="mb-0">Nothing here waits for a proof. It may have been finished already. Start again from the page you were on.</p>
        </div>
    </div>
</x-layouts.public>
