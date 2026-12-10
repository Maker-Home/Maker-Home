{{--
    One part of the kit on its group's page (App\Enums\KitGroup), in the same order on every one: its
    name as the heading, the guide of three cells (<x-kit.guide>), the samples in each state (the slot),
    and the line that says where the part stands in the app (<x-kit.where>). `part` is the id of its
    heading, by which the group names it and the overview links to it; the name and "use it when" are the
    group's. `not` and `how` are the guide's "Not for" and "How it works". `pages`, `tag` and `more` are
    the where-line's. `testid` names the part for the tests.

        <x-kit.part part="tableTitle" testid="table" tag="x-table" :pages="['People', 'Payments']" more>
            <x-slot:not>…</x-slot:not>
            <x-slot:how>…</x-slot:how>
            …the samples…
        </x-kit.part>
--}}
@props(['part', 'testid', 'not', 'how', 'tag', 'pages' => [], 'more' => false])
<section class="mh-kit-part" aria-labelledby="{{ $part }}" data-testid="{{ $testid }}">
    <h2 class="mh-kit-part__title" id="{{ $part }}">{{ \App\Enums\KitGroup::part($part)['name'] }}</h2>
    <x-kit.guide :part="$part">
        <x-slot:not>{{ $not }}</x-slot:not>
        <x-slot:how>{{ $how }}</x-slot:how>
    </x-kit.guide>
    {{ $slot }}
    <x-kit.where :tag="$tag" :pages="$pages" :more="$more" />
</section>
