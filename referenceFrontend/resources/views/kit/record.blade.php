{{--
    A sample record's page that stands in sections and is no form, a record with no field of its own
    (App\Http\Controllers\Kit\ShowRecordParts), in the admin's layout: <x-record-head> with Back to the
    component page ($steps), the title, its status in the success tone, under it in small type the facts
    needed on every view (`facts`), what is owed and when it is due, the tabs of the two sections with
    "Overdue" beside Payments, Summary open, the page's one main act in Save's place, Record a payment, which opens the
    kit's sample form in the modal ($act), and More holding Duplicate and Merge, drawn disabled with the
    kit's sentence; under it the sections Summary, two cards side by side, and Payments, one card of its own
    name; and a link to the sample of a page saved in
    several ways ($saves). Its script is public/assets/recordHead.js, which shows one section at a time,
    the open tab's. $components is the overview of Frontend components.
--}}
@use('App\Enums\Tone')
<x-layouts.admin title="Record parts">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head title="Sample invoice" :steps="$steps" :sections="['sampleRecordSummary' => 'Summary', 'sampleRecordPayments' => 'Payments']"
                   :flags="['sampleRecordPayments' => 'Overdue']" :tone="Tone::Success" part="sampleRecordHead">
        <x-slot:line>
            <x-status tone="success" data-testid="sampleRecordStatus">Open</x-status>
        </x-slot:line>
        <x-slot:facts>
            <span>$80.00 owed</span>
            <span>Due at the end of the month</span>
        </x-slot:facts>
        <x-slot:actions>
            <x-dropdown.item :href="$components" testid="sampleRecordDuplicate">Duplicate</x-dropdown.item>
            <x-dropdown.item :when="false" testid="sampleRecordMerge">Merge</x-dropdown.item>
        </x-slot:actions>
        <x-slot:act>
            <x-button small variant="primary" :href="$act" modal data-mh-page testid="sampleRecordAct">Record a payment</x-button>
        </x-slot:act>
    </x-record-head>
    <div class="mh-record">
        <x-record-section id="sampleRecordSummary" title="Summary" testid="sampleRecordSummary">
            <x-card title="Details" id="sampleRecordDetailsTitle" :level="3">
                <dl class="mb-0">
                    <dt>Number</dt>
                    <dd>1042</dd>
                    <dt>Total</dt>
                    <dd>$120.00</dd>
                    <dt>Due</dt>
                    <dd class="mb-0">At the end of the month</dd>
                </dl>
            </x-card>
            <x-slot:side>
                <x-card title="Who pays it" id="sampleRecordWhoTitle" :level="3" subtitle="Members and nonmembers">
                    <p class="mb-0">The person it was made for.</p>
                </x-card>
            </x-slot:side>
        </x-record-section>
        <x-record-section id="sampleRecordPayments" title="Payments" card testid="sampleRecordPayments">
            <p class="mb-0">One payment of $40.00 stands, and $80.00 is still owed.</p>
        </x-record-section>
        <p class="text-secondary" data-testid="sampleRecordSavesLink">A record's page that is its form and is saved in several ways: <a href="{{ $saves }}">several Saves</a>.</p>
    </div>
</x-layouts.admin>
