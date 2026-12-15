{{--
    The kit's gallery (docs/design.md POR-8, EVT-47): a row of pictures at one height that wraps, each one
    <x-gallery.picture> in the slot. `label` names the list for a screen reader; `testid` names it for the tests.
    The stylesheet holds the measurements (.mh-gallery).

        <x-gallery label="Pictures from classes" testid="programGallery">
            @foreach ($items as $item)
                <x-gallery.picture :picture="$item['picture']" :href="$item['href']" :alt="$item['alt']" public />
            @endforeach
        </x-gallery>
--}}
@props(['label', 'testid' => null])
<ul {{ $attributes->class(['mh-gallery']) }} aria-label="{{ $label }}"@if ($testid !== null) data-testid="{{ $testid }}"@endif>
    {{ $slot }}
</ul>
