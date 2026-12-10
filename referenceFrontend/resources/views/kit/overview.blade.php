{{--
    The overview of the component pages, in whichever layout or shell draws it (kit/components.blade.php,
    kit/shell.blade.php): two indexes, each a card. Kit components lists the kit's groups (App\Enums\KitGroup),
    each its title as a link to its page and its entries, each its tag as a link to the entry and its one
    line. Theme elements lists the theme's groups (App\Enums\ThemeGroup), each its title as a link to its
    page and its elements by name, each a link to the element. $linkFace is the face the links lead to
    (`portal`, `admin`, or null for the public one).

    The theme is Tabler 1.7.5 (public/assets/vendor/tabler/README.md); its elements and their markup are
    those of its documentation, https://docs.tabler.io/ui, each checked against the committed stylesheet.
--}}
<x-grid two>
    <x-card title="Kit components" id="kitIndexTitle" testid="kitIndex">
        @foreach (\App\Enums\KitGroup::cases() as $group)
            @php($page = route($group->routeName(), $group->routeParameters($linkFace)))
            <section aria-labelledby="kitGroup-{{ $group->value }}-title" data-testid="kitGroup-{{ $group->value }}">
                <h3 class="h4 mt-3" id="kitGroup-{{ $group->value }}-title"><a href="{{ $page }}">{{ $group->title() }}</a></h3>
                <ul class="mh-kit-index">
                    @foreach ($group->entries() as $tag => [$name, $line])
                        <li class="mh-kit-index__part"><a href="{{ $page }}#{{ \App\Enums\KitGroup::anchor($tag) }}"><code>{{ '<x-'.$tag.'>' }}</code></a> <span class="mh-kit-index__line">{{ $line }}</span></li>
                    @endforeach
                </ul>
            </section>
        @endforeach
    </x-card>
    <x-card title="Theme elements" id="themeIndexTitle" testid="themeIndex">
        @foreach (\App\Enums\ThemeGroup::cases() as $group)
            @php($page = route($group->routeName(), $group->routeParameters($linkFace)))
            <section aria-labelledby="themeGroup-{{ $group->value }}-title" data-testid="themeGroup-{{ $group->value }}">
                <h3 class="h4 mt-3" id="themeGroup-{{ $group->value }}-title"><a href="{{ $page }}">{{ $group->title() }}</a></h3>
                <ul class="mh-kit-index mh-kit-index--inline">
                    @foreach ($group->elements() as $element => $shown)
                        <li class="mh-kit-index__part"><a href="{{ $page }}#{{ $element }}">{{ $shown['name'] }}</a></li>
                    @endforeach
                </ul>
            </section>
        @endforeach
    </x-card>
</x-grid>
