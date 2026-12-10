{{--
    The theme's group Base (App\Enums\ThemeGroup::Base), in the layout of the face $face names
    (App\Support\Admin\Face): its colours as text, links and backgrounds, its type, and prose, each drawn
    with the theme's own markup (<x-kit.element>).
--}}
<x-layouts.face :face="$face" :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.element element="themeColors">
        <div class="d-flex flex-wrap gap-2">
            @foreach (['blue', 'azure', 'indigo', 'purple', 'pink', 'red', 'orange', 'yellow', 'lime', 'green', 'teal', 'cyan'] as $color)
                <span class="bg-{{ $color }} text-{{ $color }}-fg px-2 py-1 rounded">{{ $color }}</span>
            @endforeach
        </div>
        <div class="d-flex flex-wrap gap-2">
            @foreach (['blue', 'green', 'yellow', 'red', 'secondary'] as $color)
                <span class="bg-{{ $color }}-lt px-2 py-1 rounded">bg-{{ $color }}-lt</span>
            @endforeach
        </div>
        <div class="d-flex flex-wrap gap-3">
            <span class="text-green">text-green</span>
            <span class="text-red">text-red</span>
            <span class="text-secondary">text-secondary</span>
            <a href="#themeColors" class="link-azure">link-azure</a>
        </div>
    </x-kit.element>

    <x-kit.element element="themeTypography">
        <p class="h1">Heading one</p>
        <p class="h2">Heading two</p>
        <p class="h3">Heading three</p>
        <p class="h4">Heading four</p>
        <p class="lead">A lead paragraph stands out from the text under it.</p>
        <p>A paragraph with <strong>strong</strong>, <em>emphasized</em>, <mark>marked</mark>, <code>code</code>, <kbd>Ctrl</kbd> and <small>small</small> text.</p>
        <p class="text-truncate">A long line that is cut short with an ellipsis where it does not fit on one line at the width it is given.</p>
        <hr>
        <p class="text-secondary mb-0">Secondary text under a rule.</p>
    </x-kit.element>

    <x-kit.element element="themeProse">
        <div class="prose">
            <h3>A sample guide</h3>
            <p>Long text is styled as a whole: its headings, paragraphs, lists and quotes.</p>
            <ul>
                <li>The first point.</li>
                <li>The second point.</li>
            </ul>
            <blockquote><p>A sample quote.</p></blockquote>
        </div>
    </x-kit.element>
</x-layouts.face>
