{{--
    The visitor's home as the approved sketch shows it (kit/sketch.blade.php): under the headline block,
    "Coming up" with List, Month and Week, the chips, the coming days with one card of each type, and
    beside them the month and two plain cards. Each card leads to the panel's page. The cards' buttons
    lead back here and the field sends nothing.
--}}
<x-calendar :sessions="$sessions" :today="$today" id="sketchCalendar" testid="sketchCalendar" views>
    <x-card plain title="Members pay less" id="sketchMembersCard" level="3" testid="sketchMembersCard">
        <p>Members take classes at the member price.</p>
        <x-slot:actions>
            <x-button variant="soft" small :href="$here">See membership</x-button>
            <x-button small :href="route('signIn.start')">Sign in</x-button>
        </x-slot:actions>
    </x-card>
    <x-card plain title="Hear about new classes" id="sketchToldCard" level="3" testid="sketchToldCard">
        <p>One email when classes are posted.</p>
        <div class="mt-3">
            <x-field field="address" id="sketchToldAddress" label="Email address" type="email" width="long" autocomplete="email" />
        </div>
        <x-slot:actions>
            <x-button small type="button" class="w-100">Tell me</x-button>
        </x-slot:actions>
    </x-card>
</x-calendar>
