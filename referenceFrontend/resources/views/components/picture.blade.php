{{--
    The one way a page draws a picture the API gives (docs/design.md EVT-1, SVC-1, SEC-62): an event's, a
    course's or an item's `picture`, `{id, url, width, height}`, or a listing's. It draws an `img` from the
    address App\Support\Kit\PictureAddress gives for the picture's URL: the pictures' one address, read by the
    signed-in person's own credentials, or, where `public` is set, for a visitor's page, the public address that
    reads it as nobody. The `img` carries the picture's width and height, so the page keeps its shape while the
    bytes load, an empty `alt` where the words beside it say what it is, or the `alt` given where they do not, and
    `loading="lazy"` where `lazy` is set.
    The classes and other attributes given go on the `img`. Where the picture is null, or its URL is no picture
    read, it draws the kit's plain tile with `icon` where an icon is given (`tileClass` its class, `tileTestid` its
    test id), and nothing otherwise. `src` stands in for the address on the kit's component page, whose
    samples have no picture at the API, and on the page a class review's link opens, whose reader holds no
    person's credentials, so its thumbnails are read with the link's token. `opens` draws the picture as a link to itself whole, opened in a new tab,
    framed as a picture to press, and `size` draws it small: `thumb`, a square that crops it, or `small`, a narrow
    column that keeps it whole, as a receipt is shown (INS-12).
--}}
@use('App\Support\Kit\PictureAddress')
@props(['picture' => null, 'public' => false, 'lazy' => false, 'alt' => '', 'icon' => null, 'tileClass' => null, 'testid' => null, 'tileTestid' => null, 'src' => null, 'opens' => false, 'size' => null])
@php($address = $picture === null ? null : ($src ?? PictureAddress::of($picture->url, $public)))
@php($attributes = $size === null ? $attributes : $attributes->class(['mh-picture--'.$size]))
@if ($address !== null && $opens)
    <a href="{{ $address }}" target="_blank" rel="noopener" class="mh-picture-link"@if ($testid !== null) data-testid="{{ $testid }}"@endif><img{{ $attributes->isNotEmpty() ? ' ' : '' }}{{ $attributes }} src="{{ $address }}" width="{{ $picture->width }}" height="{{ $picture->height }}" alt="{{ $alt }}"@if ($lazy) loading="lazy"@endif></a>
@elseif ($address !== null)
    <img{{ $attributes->isNotEmpty() ? ' ' : '' }}{{ $attributes }} src="{{ $address }}" width="{{ $picture->width }}" height="{{ $picture->height }}" alt="{{ $alt }}"@if ($lazy) loading="lazy"@endif @if ($testid !== null)data-testid="{{ $testid }}"@endif>
@elseif ($icon !== null)
    <span @class([$tileClass])@if ($tileTestid !== null) data-testid="{{ $tileTestid }}"@endif><x-icon :name="$icon" /></span>
@endif
