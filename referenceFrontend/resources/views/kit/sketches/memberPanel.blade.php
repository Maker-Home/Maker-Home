{{--
    The event's panel as a signed-in member sees it, opened by its own address (kit/sketch.blade.php):
    the top with two facts, then the member's side alone in a panel of one side, its saved card and
    another as rows, the tick and one button whose words carry the amount. The button sends nothing.
--}}
@php
    $day = app(\App\Support\Kit\ComponentSamples::class)->dayAfter(4);
@endphp
<x-feature::events.event-panel id="sketchMemberPanel" testid="sketchMemberPanel" title="Another sample class" :back="$home" mark="Class · 4 Wednesdays">
    <p>Four evenings at the bench, and a small sample project to take home.</p>
    <x-slot:facts>
        <x-facts>
            <x-facts.fact label="When" :value="['From '.$day, '6:30 pm to 9:00 pm']" />
            <x-facts.fact label="Location" value="Room two" />
        </x-facts>
    </x-slot:facts>
    <x-slot:sides>
        <x-feature::events.register id="sketchMemberRegister" label="Register for another sample class" testid="sketchMemberRegister" :signed-in="true">
            <x-slot:member>
                @include('kit.registerMember', ['panel' => 'sketchMemberSide', 'level' => 2])
            </x-slot:member>
        </x-feature::events.register>
    </x-slot:sides>
</x-feature::events.event-panel>
