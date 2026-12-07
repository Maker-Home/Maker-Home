{{--
    A person as a page names them where they stand as the person in a row, a fact or a card head
    (docs/design.md MEM-13): their picture, then their name. The name leads to their page where the
    signed-in person may open it as far as is known with no read
    (App\Services\Admin\CurrentPerson::mayOpenPersonUnread()), and is plain text otherwise: a name is not a
    control, so it is never drawn disabled. Any other attribute (a data-testid, a class) goes on the link,
    or on a span around the text where there is none. A page that reads the signed-in person's own record
    for what they are to others asks mayOpenPerson() itself.

    `person` is the mention as the API gives it (a PersonReference: id, name, photoUrl), or `id`, `name` and
    `photoUrl` are given apart where the answer gives no mention. The picture is drawn where the API gives its
    address (`photoUrl`), from the frontend's address for pictures (App\Support\Kit\PictureAddress), in the kit's
    round avatar; where it gives none, or leaves it out, the person's initials stand in the circle
    (App\Support\Kit\AccountMark::initials()), and the kit's person icon where the name has no letter. The
    picture's text is empty and the initials are hidden from a screen reader, since the name stands beside
    them. `size` is `sm` (2rem), in a table cell, a fact's value or a line of text, or `md` (2.5rem), in a
    card head, a picker's result row or a list-group row. `plain` draws the name alone, as before. `href` is
    given by a page that decided where the name leads itself: an address, or false for none. `words` are
    the words typed in a search, marked in the name where they stand in it (App\Support\Kit\Combobox::marked()),
    as a row of the kit's combobox draws it (<x-combobox.row>).

        <x-person-link :person="$invoice->payer" data-testid="payer" />
        <x-person-link :id="$row->personId" :name="$row->name" :photo-url="$row->photoUrl" size="md" />
--}}@props(['person' => null, 'id' => null, 'name' => null, 'photoUrl' => null, 'size' => 'sm', 'plain' => false, 'href' => null, 'words' => null])@php
    $id = (string) ($person?->id ?? $id);
    $name = (string) ($person?->name ?? $name);
    $photo = \App\Support\Kit\PictureAddress::of($person !== null ? ($person->photoUrl ?? null) : $photoUrl);
    $avatar = 'avatar avatar-'.($size === 'md' ? 'md' : 'sm');
    $initials = \App\Support\Kit\AccountMark::initials($name);
    $href = $href ?? (app(\App\Services\Admin\CurrentPerson::class)->mayOpenPersonUnread($id) ? route('admin.people.show', ['personId' => $id]) : false);
    $label = $words !== null ? (string) \App\Support\Kit\Combobox::marked($name, $words) : e($name);
    $link = new \Illuminate\Support\HtmlString(match (true) {
        is_string($href) => '<a '.$attributes->merge(['href' => $href]).'>'.$label.'</a>',
        ! $attributes->isEmpty() => '<span '.$attributes.'>'.$label.'</span>',
        $plain => $label,
        default => '<span>'.$label.'</span>',
    });
@endphp@if ($plain){{ $link }}@else<span class="mh-person">@if ($photo !== null)<img class="{{ $avatar }}" src="{{ $photo }}" alt="" loading="lazy">@elseif ($initials !== '')<span class="{{ $avatar }}" aria-hidden="true">{{ $initials }}</span>@else<span class="{{ $avatar }}" aria-hidden="true"><x-icon name="user" /></span>@endif {{ $link }}</span>@endif
