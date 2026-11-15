{{--
    The headline block that leads a page: a small line (`eyebrow`, upper case), the headline (`title`),
    which is the page's one h1, and a line under it (the slot), drawn only where it holds something. It
    is given to the page shell's `lead` slot, which draws it flush under the header at the full width,
    with a rule under it; inside, it keeps the page's width. A page that draws it has no other h1.

    Every word is what the page passes: on the home pages the organization's own words, from its
    settings, and never words written here. `id` names the headline, which labels the block. `level` is
    the headline's heading level: 1, but where the component page shows the block under its own title.
    `testid` names it for the tests.

        <x-slot:lead>
            <x-hero eyebrow="Classes and events" :title="$headline">{{ $line }}</x-hero>
        </x-slot:lead>

    Classes: .mh-hero, .mh-hero__in, .mh-eyebrow, .mh-hero__title, .mh-hero__sub.
--}}
@props(['title', 'eyebrow' => null, 'id' => 'heroTitle', 'level' => 1, 'testid' => 'hero'])
@php($heading = 'h'.max(1, min(3, (int) $level)))
<section {{ $attributes->class(['mh-hero']) }} aria-labelledby="{{ $id }}" data-testid="{{ $testid }}">
    <div class="mh-hero__in">
        @if ($eyebrow !== null && $eyebrow !== '')
            <p class="mh-eyebrow">{{ $eyebrow }}</p>
        @endif
        <{{ $heading }} class="mh-hero__title" id="{{ $id }}">{{ $title }}</{{ $heading }}>
        @if (trim((string) $slot) !== '')
            <p class="mh-hero__sub">{{ $slot }}</p>
        @endif
    </div>
</section>
