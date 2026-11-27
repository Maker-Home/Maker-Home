{{--
    A sample record's page that stands in sections and is no form (App\Http\Controllers\Kit\ShowRecordParts),
    in the admin's layout: <x-record-head> with Back to the component page ($steps), the title, its status
    in the success tone, the links to the two sections with "Overdue" beside Claims, Edit in Save's place,
    which opens the kit's sample form in the modal ($edit), and More holding Duplicate and Merge, drawn
    disabled with the kit's sentence; under it the sections Summary, two cards side by side, and Claims, one
    one card of its own name. Its script is public/assets/recordHead.js, which marks the link of the section
    in view. $components is the component page in the admin's layout.
--}}
@use('App\Enums\Tone')
<x-layouts.admin title="Record parts">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head title="Sample discount code" :steps="$steps" :sections="['sampleRecordSummary' => 'Summary', 'sampleRecordClaims' => 'Claims']"
                   :flags="['sampleRecordClaims' => 'Overdue']" :tone="Tone::Success" part="sampleRecordHead">
        <x-slot:line>
            <x-status tone="success" data-testid="sampleRecordStatus">Active</x-status>
        </x-slot:line>
        <x-slot:actions>
            <x-dropdown.item :href="$components" testid="sampleRecordDuplicate">Duplicate</x-dropdown.item>
            <x-dropdown.item :when="false" testid="sampleRecordMerge">Merge</x-dropdown.item>
        </x-slot:actions>
        <x-slot:act>
            <x-button small variant="primary" :href="$edit" modal data-mh-page testid="sampleRecordEdit">Edit</x-button>
        </x-slot:act>
    </x-record-head>
    <div class="mh-record">
        <x-record-section id="sampleRecordSummary" title="Summary" testid="sampleRecordSummary">
            <x-card title="Details" id="sampleRecordDetailsTitle" :level="3">
                <dl class="mb-0">
                    <dt>Code</dt>
                    <dd>SPRING</dd>
                    <dt>Takes off</dt>
                    <dd>10% of a class's price</dd>
                    <dt>Ends</dt>
                    <dd class="mb-0">At the end of the month</dd>
                </dl>
            </x-card>
            <x-slot:side>
                <x-card title="Who can claim it" id="sampleRecordWhoTitle" :level="3" subtitle="Members and nonmembers">
                    <p class="mb-0">Each person may claim it once.</p>
                </x-card>
            </x-slot:side>
        </x-record-section>
        <x-record-section id="sampleRecordClaims" title="Claims" card testid="sampleRecordClaims">
            <p class="mb-0">Three claims stand, the oldest unpaid.</p>
        </x-record-section>
    </div>
</x-layouts.admin>
