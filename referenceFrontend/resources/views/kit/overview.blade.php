{{--
    The overview of the kit's groups (App\Enums\KitGroup), in whichever layout or shell draws it
    (kit/components.blade.php, kit/shell.blade.php): the card that says how a part is chosen, with the
    groups as a row of links, then each group as a card in two columns, listing its parts, each its name
    as a link to the part on the group's page and the first sentence of its "use it when". $linkFace is the
    face the links lead to (`portal`, `admin`, or null for the public one).
--}}
<x-card title="How a part is chosen" id="howChosenTitle" testid="howChosen">
    <ol class="mh-kit-steps">
        <li>Start from the page's job: a list, a record, a form, a flow, or telling the person something. Each is a group below.</li>
        <li>Inside the group, read each part's "use it when". Where two parts could serve, the one that is already on a page like yours wins; a part that is new to the kit is a question for the project lead.</li>
        <li>Open the part. Its page shows it in each state, says when not to use it and what to use instead, and names the pages that already use it.</li>
    </ol>
    <x-kit.groups :face="$linkFace" />
</x-card>
<x-grid two>
    @foreach (\App\Enums\KitGroup::cases() as $group)
        @php($page = route($group->routeName(), $group->routeParameters($linkFace)))
        <x-card :title="$group->title()" :id="'kitGroup-'.$group->value.'-title'" :href="$page" more="Open" :testid="'kitGroup-'.$group->value">
            <ul class="mh-kit-index">
                @foreach ($group->parts() as $part => [$name, $use])
                    <li class="mh-kit-index__part"><a href="{{ $page }}#{{ $part }}">{{ $name }}</a> <span class="mh-kit-index__line">{{ \App\Enums\KitGroup::firstSentence($use) }}</span></li>
                @endforeach
            </ul>
        </x-card>
    @endforeach
</x-grid>
