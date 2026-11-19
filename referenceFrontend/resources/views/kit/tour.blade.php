{{--
    The guided tour's parts (App\Http\Controllers\Kit\ShowTourParts), in the member's layout: the tour's
    "?" button in the page's head, and the kit's sample form, whose name, choice and Save each say they are a
    target of the sample tour. The tour's step for notes names a target this page does not draw, and its
    step for Reset a control drawn hidden, so both are left out. $tour is the sample tour, $action where the form sends (the kit's sample form, which keeps
    nothing), and $components the component page in the member's layout. The form is sent as a page of
    its own (data-mh-page): what it shows is the tour, not its answer.
--}}
<x-layouts.portal title="Tour parts" width="reading">
    <x-page-header title="Tour parts" :back="$components" back-label="Components">
        <x-slot:actions><x-tour.start /></x-slot:actions>
        A guided tour of a sample form.
    </x-page-header>

    <section class="mh-kit-part" aria-labelledby="tourPartsTitle" data-testid="tourParts">
        <h2 class="mh-kit-part__title" id="tourPartsTitle">The sample form</h2>
        <form method="post" action="{{ $action }}" data-mh-page>
            @csrf
            <div class="mb-3" data-mh-tour-target="sampleName">
                <label class="form-label" for="tourSample-name">Name</label>
                <input type="text" class="form-control" id="tourSample-name" name="name" autocomplete="off">
            </div>
            <div data-mh-tour-target="sampleKept">
                <x-choices name="kept" id="tourSample-kept" label="How long it is kept" class="mb-3"
                           :choices="['week' => 'A week', 'month' => 'A month', 'year' => 'A year']" value="month" />
            </div>
            <button type="submit" class="btn btn-primary" data-mh-tour-target="sampleSave">Save</button>
            <button type="reset" class="btn" data-mh-tour-target="sampleReset" hidden>Reset</button>
        </form>
    </section>

    <x-tour :tour="$tour" auto />
</x-layouts.portal>
