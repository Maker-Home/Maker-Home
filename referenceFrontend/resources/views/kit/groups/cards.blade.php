{{--
    The kit's group Cards and tiles (App\Enums\KitGroup::Cards), in the layout of the face $face names
    (App\Support\Admin\Face): cards in columns, figure tiles, item tiles ($items, two sample items of the
    Store, and $itemPicture, the picture drawn for the first, App\Support\Kit\ComponentSamples), facts and a
    gallery of pictures. Each part is an <x-kit.part>: its guide, its samples and where it stands.
--}}
@php
    $here = request()->url();
@endphp
<x-layouts.face :face="$face" :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.part part="gridTitle" testid="grid" :tag="['x-grid', 'x-card']" :pages="['People', 'Join', 'Classes', 'Billing', 'Membership']" more>
        <x-slot:not>A list of alike records: <x-kit.link part="tableTitle">a table</x-kit.link>.</x-slot:not>
        <x-slot:how>One column on a phone, and as many as fit beside each other at the narrowest a card may get; two halves from the medium breakpoint where the grid is drawn two up. Each card is labelled by its title and may link to more in its head.</x-slot:how>
        <p class="mh-kit-part__line">One column on a phone, two at 1024 pixels, three at 1440, four at 1920 in the admin area.</p>
        <x-grid>
            <x-card title="Waiting for you" id="sampleCardTaskLists" :href="$here" more="All lists" level="3">
                <x-tiles label="Sample lists">
                    <x-tile :href="$here" label="System faults" figure="18" attention />
                    <x-tile :href="$here" label="Security events" figure="3" attention />
                    <x-tile :href="$here" label="Gone quiet" figure="0" />
                </x-tiles>
            </x-card>
            <x-card title="Failed jobs" id="sampleCardJobs" :href="$here" level="3">
                <x-empty>No job has failed.</x-empty>
            </x-card>
            <x-card title="Find a person" id="sampleCardFind" level="3">
                <form method="get" action="{{ $here }}" aria-label="Sample search">
                    <x-field field="search" id="sampleSearch" label="Name or email address" type="search" width="long" placeholder="Name or email address" hide-label>
                        <x-slot:suffix><x-button variant="primary">Find</x-button></x-slot:suffix>
                    </x-field>
                </form>
            </x-card>
            <x-card title="The last import" id="sampleCardImport" :href="$here" more="See the run" level="3">
                <p class="mb-0">Finished. Two records could not be placed.</p>
            </x-card>
        </x-grid>
    </x-kit.part>

    <x-kit.part part="tilesTitle" testid="tiles" tag="x-tiles" :pages="['Home', 'Store']">
        <x-slot:not>A figure worked out by paging a list: a tile's figure is one an operation answers. Nor many numbers to compare: <x-kit.link part="tableTitle">a table</x-kit.link>.</x-slot:not>
        <x-slot:how>Each tile names what it counts before its figure, as one link to it. A figure a person should act on is marked for attention, in amber; a tile with nowhere to lead is no link.</x-slot:how>
        <x-tiles label="Sample figures">
            <x-tile :href="$here" label="Pending" figure="4" testid="sampleTile" />
            <x-tile :href="$here" label="In grace" figure="2" attention />
            <x-tile :href="$here" label="Lapsed" figure="11" />
            <x-tile :href="$here" label="Current" figure="128" />
        </x-tiles>
    </x-kit.part>

    <x-kit.part part="itemTilesTitle" testid="itemTiles" tag="x-item-tile" :pages="['Store']">
        <x-slot:not>Records an admin manages: <x-kit.link part="tableTitle">a table</x-kit.link>.</x-slot:not>
        <x-slot:how>The first picture at four to three, or a placeholder where there is none; the name; one line of price; and how many are free, or Sold out. The whole tile is one link to the item.</x-slot:how>
        <p class="mh-kit-part__line">The Store's items as a shop shows them: with a picture, and without one.</p>
        <x-grid class="mh-shop__grid">
            @foreach ($items as $item)
                <x-item-tile :item="$item" :href="$here" :picture-address="$itemPicture" :testid="'sampleItemTile'.$loop->iteration" />
            @endforeach
        </x-grid>
    </x-kit.part>

    <x-kit.part part="factsTitle" testid="facts" tag="x-facts" :pages="['Events', 'Family account', 'No-shows', 'Courses', 'Classes']" more>
        <x-slot:not>A record's status and summaries beside its sections: its aside (<x-kit.link part="recordLinkTitle">a record's page</x-kit.link>). Nor the fields of a form.</x-slot:not>
        <x-slot:how>Each fact is a label and its value, read as names and values: four in a row, two by two on a phone. A value a person should notice, as few seats left, is marked in amber.</x-slot:how>
        <x-facts testid="sampleFacts">
            <x-facts.fact label="When" :value="['A sample day', '10:00 am to 1:00 pm']" />
            <x-facts.fact label="Location" value="Room one" />
            <x-facts.fact label="Seats" value="3 of 8 left" attention />
            <x-facts.fact label="You leave with" value="A sample certification" />
        </x-facts>
    </x-kit.part>

    <x-kit.part part="galleryTitle" testid="gallery" tag="x-gallery" :pages="['Classes', 'Class reviews']">
        <x-slot:not>A record's one picture: that is a field of the record (<x-kit.link part="pictureTitle">the picture field</x-kit.link>).</x-slot:not>
        <x-slot:how>Pictures stand at one height in a row that wraps, each loaded as it nears the screen, and each opens large in the modal, or as a page of its own with script off.</x-slot:how>
        <p class="mh-kit-part__line">Pictures at one height in a row that wraps, each opening large in the modal, and as a page of its own with script off; or a picture alone with what stands under it.</p>
        <x-gallery label="Sample pictures" testid="sampleGallery">
            @foreach ([1, 2, 3, 4] as $place)
                <x-gallery.picture :picture="$items[0]->pictures[0]" :href="route('kit.modal')" :alt="'Sample picture '.$place" :src="$itemPicture" />
            @endforeach
            <x-gallery.picture :picture="$items[0]->pictures[0]" alt="Sample picture 5" :src="$itemPicture"><span class="small text-secondary">With what stands under it, and no link</span></x-gallery.picture>
        </x-gallery>
    </x-kit.part>
</x-layouts.face>
