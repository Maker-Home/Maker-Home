{{--
    One component's entry on its group's page (App\Enums\KitGroup), in the same order on every one: its
    tag and name as the heading, its one line, the components under it (App\Support\Kit\KitComponents), its
    usage, its sample (the slot), and where it stands (<x-kit.where>). `tag` is the component's tag without
    the `x-`, by which the group names it and the overview links to it. `usage` is each attribute or slot
    with a word or a phrase, a tag of a component under it among them (`x-facts.fact`). `own` marks a
    component only the kit or a layout uses, which has no sample. `pages` and `more` are the where-line's.
    `testid` names the entry for the tests, its heading's id where none is given.

        <x-kit.part tag="table" :usage="['headings' => 'the columns\' headings', 'label' => 'its name for a screen reader']" :pages="['People', 'Payments']" more>
            …the sample…
        </x-kit.part>
--}}
@props(['tag', 'usage' => [], 'pages' => [], 'more' => false, 'own' => false, 'testid' => null])
@php
    $entry = \App\Enums\KitGroup::entry($tag);
    $anchor = \App\Enums\KitGroup::anchor($tag);
    $children = \App\Support\Kit\KitComponents::children($tag);
@endphp
<section class="mh-kit-part" aria-labelledby="{{ $anchor }}" data-testid="{{ $testid ?? $anchor }}">
    <h2 class="mh-kit-part__title" id="{{ $anchor }}"><code>{{ '<x-'.$tag.'>' }}</code> {{ $entry['name'] }}</h2>
    <p class="mh-kit-part__line" data-testid="kitLine">{{ $entry['line'] }}@if ($own) The kit's own.@endif</p>
    @if ($children !== [])
        <p class="mh-kit-part__parts" data-testid="kitChildren">With @foreach ($children as $child)<code>{{ '<x-'.$child.'>' }}</code>{{ $loop->last ? '.' : ', ' }}@endforeach</p>
    @endif
    @if ($usage !== [])
        <dl class="mh-kit-usage" data-testid="kitUsage">
            @foreach ($usage as $name => $words)
                <div class="mh-kit-usage__line"><dt><code>{{ $name }}</code></dt><dd>{{ $words }}</dd></div>
            @endforeach
        </dl>
    @endif
    @if (! $own)
        {{ $slot }}
    @endif
    <x-kit.where :pages="$pages" :more="$more" />
</section>
