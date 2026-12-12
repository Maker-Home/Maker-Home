{{--
    A sample record's page that is its form and is saved in several ways (App\Http\Controllers\Kit\ShowRecordSavesParts),
    in the admin's layout: <x-record-head> with Back to the record parts ($steps), the head's own Save shown
    while This class is chosen, and in `saves` one Save for each other choice, "Save 3 classes" and "Save 8 classes",
    each shown while its choice is chosen and sending it as its pair; then one section, the form, which asks
    which classes take the change and a note. The form is sent to the page itself ($page), which says which
    choice the last press sent ($sent, or null). Its scripts are public/assets/recordHead.js, which holds
    every Save back until a field changes, and public/assets/formFits.js, which keeps each Save, drawn for
    This class as the choice stands (`saveCurrent`), in step with the form its form attribute names.
--}}
@use('App\Http\Controllers\Kit\ShowRecordSavesParts')
<x-layouts.admin title="Record parts: several Saves">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head title="Sample class" :steps="$steps" form="sampleSeriesForm" :discard="$page" part="sampleSeriesHead"
                   :saveShownWhen="ShowRecordSavesParts::RANGE.':thisOne'" saveCurrent="thisOne"
                   :saves="[
                       ['name' => ShowRecordSavesParts::RANGE, 'value' => 'following', 'words' => 'Save 3 classes', 'shownWhen' => ShowRecordSavesParts::RANGE.':following', 'testid' => 'sampleSaveFollowing'],
                       ['name' => ShowRecordSavesParts::RANGE, 'value' => 'all', 'words' => 'Save 8 classes', 'shownWhen' => ShowRecordSavesParts::RANGE.':all', 'testid' => 'sampleSaveAll'],
                   ]">
        <x-slot:line>One of a series of 8</x-slot:line>
    </x-record-head>
    <form id="sampleSeriesForm" class="mh-record__form" method="get" action="{{ $page }}" data-testid="sampleSeriesForm">
        <x-record-section id="sampleSeriesDetails" title="Details" card testid="sampleSeriesDetails">
            @if ($sent !== null)
                <x-alert tone="info" data-testid="sampleSeriesSent">The last Save sent: {{ $sent }}.</x-alert>
            @endif
            <x-choices :name="ShowRecordSavesParts::RANGE" id="sampleSeries-range" label="Which classes" class="mb-3" stacked :hide-label="false" value="thisOne" :choices="ShowRecordSavesParts::RANGES" />
            <x-field field="note" label="A note" value="" hint="Type here, then choose which classes: one Save shows for each choice." />
        </x-record-section>
    </form>
</x-layouts.admin>
