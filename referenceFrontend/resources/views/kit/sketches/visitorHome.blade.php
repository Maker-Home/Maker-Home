{{--
    The visitor's home as the approved sketch shows it (kit/sketch.blade.php): under the headline block,
    "Coming up" with List, Month and Week, the chips, the coming days with one card of each kind, and
    beside them the month and two plain cards. Each card leads to the panel's page. The cards' buttons
    lead back here and the field sends nothing.
--}}
<x-calendar :events="$events" :today="$today" id="sketchCalendar" testid="sketchCalendar" views>
    <x-card plain title="Members pay less" id="sketchMembersCard" level="3" testid="sketchMembersCard">
        <p>Members take classes at the member price.</p>
        <x-slot:actions>
            <a class="btn btn-sm mh-btn--soft" href="{{ $here }}">See membership</a>
            <a class="btn btn-sm" href="{{ route('signIn.start') }}">Sign in</a>
        </x-slot:actions>
    </x-card>
    <x-card plain title="Hear about new classes" id="sketchToldCard" level="3" testid="sketchToldCard">
        <p>One email when classes are posted.</p>
        <div class="mt-3">
            <label class="form-label" for="sketchToldAddress">Email address</label>
            <input type="email" class="form-control" id="sketchToldAddress" name="address" autocomplete="email">
        </div>
        <x-slot:actions>
            <button type="button" class="btn btn-sm w-100">Tell me</button>
        </x-slot:actions>
    </x-card>
</x-calendar>
