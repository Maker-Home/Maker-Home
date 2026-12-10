{{--
    The kit's group Cards and tiles (App\Enums\KitGroup::Cards), in the layout of the face $face names
    (App\Support\Admin\Face): cards in a grid, a plain card, figure tiles as the admin's home draws them,
    item tiles ($items, two sample items of the Store, and $itemPicture, the picture drawn for the first), a
    course's tile ($course), facts, a gallery and a picture, all from App\Support\Kit\ComponentSamples.
    Each component is an <x-kit.part>.
--}}
@php
    $here = request()->url();
@endphp
<x-layouts.face :face="$face" :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.part tag="card" :usage="['title' => 'its heading', 'id' => 'the title\'s id', 'slot' => 'what one operation answers', 'href, more' => 'the link to more and its words', 'actions' => 'Add in its head', 'subtitle' => 'a line under the title', 'level' => 'the heading level', 'flush' => 'no padding', 'plain' => 'the public and member look', 'part' => 'redrawn in place']" :pages="['Money', 'Registrations', 'People', 'Roles', 'Store']" more>
        <x-grid>
            <x-card title="Failed jobs" id="sampleCardJobs" :href="$here" level="3">
                <x-empty>No job has failed.</x-empty>
            </x-card>
            <x-card title="The last import" id="sampleCardImport" :href="$here" more="See the run" subtitle="Two records" level="3">
                <p class="mb-0">Finished. Two records could not be placed.</p>
            </x-card>
            <x-card plain title="Members pay less" id="sampleCardPlain" level="3">
                <p>Members take classes at the member price.</p>
                <x-slot:actions>
                    <x-button variant="soft" small :href="$here">Join</x-button>
                </x-slot:actions>
            </x-card>
        </x-grid>
    </x-kit.part>

    <x-kit.part tag="grid" testid="grid" :usage="['slot' => 'cards', 'two' => 'two halves from the medium breakpoint']" :pages="['Join', 'Classes', 'Violations', 'Memberships', 'Store']" more>
        <p class="mh-kit-part__line mb-0">One column on a phone, two at 1024 pixels, three at 1440, four at 1920 in the admin area: the cards above stand in one.</p>
    </x-kit.part>

    <x-kit.part tag="tiles" testid="tiles" :usage="['label' => 'what the tiles are', 'compact' => 'many small tiles to a row']" :pages="['Home', 'Store']">
        <x-tiles label="Sample figures">
            <x-tile :href="$here" label="Pending" figure="4" testid="sampleTile" />
            <x-tile :href="$here" label="In grace" figure="2" attention />
            <x-tile :href="$here" label="Lapsed" figure="11" />
            <x-tile :href="$here" label="Current" figure="128" />
        </x-tiles>
    </x-kit.part>

    <x-kit.part tag="tile" testid="homeBands" :usage="['label' => 'what it counts', 'figure' => 'the figure', 'href' => 'what it counts\' list', 'note' => 'a second line', 'attention' => 'amber', 'tone' => 'the figure\'s colour', 'progress' => 'a part and its whole', 'muted' => 'faded']" :pages="['Home', 'Store']">
        <x-tiles label="Sample things that need attention" class="mb-3">
            <x-tile :href="$here" label="Payments failed" figure="3" note="The oldest is from 6 days ago" attention testid="sampleNeed" />
            <x-tile label="A list this frontend cannot open" figure="1" note="From 2 hours ago" attention />
        </x-tiles>
        <x-tiles label="Sample numbers to watch">
            <x-tile :href="$here" label="Members in good standing" figure="412" note="6 more are in their grace period" testid="sampleNumber" />
            <x-tile :href="$here" label="Seats filled" figure="82%" note="41 of 50 seats this week" :progress="[41, 50]" testid="sampleProgress" />
        </x-tiles>
    </x-kit.part>

    <x-kit.part tag="item-tile" testid="itemTiles" :usage="['item' => 'the item as read', 'href' => 'its page', 'lazy' => 'beyond the first row', 'pictureAddress' => 'the sample\'s picture']" :pages="['Store']">
        <x-grid class="mh-shop__grid">
            @foreach ($items as $item)
                <x-item-tile :item="$item" :href="$here" :picture-address="$itemPicture" :testid="'sampleItemTile'.$loop->iteration" />
            @endforeach
        </x-grid>
    </x-kit.part>

    <x-kit.part tag="course-tile" :usage="['card' => 'the course\'s card', 'lazy' => 'beyond the first row']" :pages="['Classes']">
        <x-grid><x-course-tile :card="$course" testid="sampleCourseTile" /></x-grid>
    </x-kit.part>

    <x-kit.part tag="facts" :usage="['testid' => 'its test id', 'x-facts.fact' => 'label, value (one line or several), attention']" :pages="['Events', 'Classes', 'No shows', 'Household', 'Courses']" more>
        <x-facts testid="sampleFacts">
            <x-facts.fact label="When" :value="['A sample day', '10:00 am to 1:00 pm']" />
            <x-facts.fact label="Location" value="Room one" />
            <x-facts.fact label="Seats" value="3 of 8 left" attention />
            <x-facts.fact label="You leave with" value="A sample certification" />
        </x-facts>
    </x-kit.part>

    <x-kit.part tag="gallery" :usage="['label' => 'its name for a screen reader', 'x-gallery.picture' => 'picture, alt, href (opens in the modal), public, src']" :pages="['Classes', 'Class reviews']">
        <x-gallery label="Sample pictures" testid="sampleGallery">
            @foreach ([1, 2, 3, 4] as $place)
                <x-gallery.picture :picture="$items[0]->pictures[0]" :href="route('kit.modal')" :alt="'Sample picture '.$place" :src="$itemPicture" />
            @endforeach
            <x-gallery.picture :picture="$items[0]->pictures[0]" alt="Sample picture 5" :src="$itemPicture"><span class="small text-secondary">With what stands under it, and no link</span></x-gallery.picture>
        </x-gallery>
    </x-kit.part>

    <x-kit.part tag="picture" :usage="['picture' => 'the picture as read', 'alt' => 'its words, empty beside a name', 'public' => 'the public address', 'lazy' => 'loaded as it nears', 'icon, tileClass' => 'the tile where there is none', 'size' => 'thumb or small', 'opens' => 'a link to itself whole', 'src' => 'the sample\'s address']" :pages="['Events', 'Classes', 'Store', 'Reimbursements', 'Donate']" more>
        <p class="d-flex flex-wrap gap-3 mb-0">
            <x-picture :picture="$items[0]->pictures[0]" :src="$itemPicture" alt="A sample picture" size="thumb" />
            <x-picture icon="inbox" tile-class="mh-item-tile__placeholder" />
        </p>
    </x-kit.part>
</x-layouts.face>
