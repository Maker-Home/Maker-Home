{{--
    One picture of the kit's gallery (<x-gallery>): the picture object the API gives (`{id, url, width, height}`)
    as a thumbnail, loaded lazily, with `alt` what a screen reader is told of it. With `href`, the address of the
    picture's own page, the thumbnail is a link that opens that page, a record to read, in the kit's modal
    (data-mh-modal data-mh-page, public/assets/modal.js), and with script off as a page; without, it is the picture
    alone. The slot is what stands under it: a mark, or the presses that act on it. `public` draws it at the public
    address, for a visitor's page (<x-picture public>), and `src` stands in for the address as <x-picture> allows.
    `testid` names the item for the tests; a link is galleryPicture.
--}}
@props(['picture', 'alt', 'href' => null, 'public' => false, 'src' => null, 'testid' => null])
<li class="mh-gallery__item"@if ($testid !== null) data-testid="{{ $testid }}"@endif>
    @if ($href !== null)
        <a class="mh-gallery__link" href="{{ $href }}" data-mh-modal data-mh-page data-testid="galleryPicture">
            <x-picture class="mh-gallery__picture" :picture="$picture" :public="$public" lazy :alt="$alt" :src="$src" />
        </a>
    @else
        <x-picture class="mh-gallery__picture" :picture="$picture" :public="$public" lazy :alt="$alt" :src="$src" />
    @endif
    {{ $slot }}
</li>
