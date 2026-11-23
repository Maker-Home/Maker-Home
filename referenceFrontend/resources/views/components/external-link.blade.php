{{--
    A link to another site (App\Support\Kit\ExternalLink, CNT-7), the one way every page draws a document
    that is a link, and a class's own links: `title`, the link itself, opening in a new tab with
    `target="_blank"` and `rel="noopener noreferrer"`, then the host of `address` and the words "opens in a
    new tab". It takes a title and an address and nothing of a document. Where `address` is null, as for a
    document that is not a link or one the caller may not read, it draws its slot, the title as the page
    draws it today, or the title as text where the slot is empty. An address that is not an http or https
    address with a host and no user name or password is never drawn as a link: the title is drawn as text.
    `testid` names the link for the tests.

        <x-external-link :title="$document->title" :address="$document->linkAddress" testid="classDocumentsLink"><a href="...">{{ $document->title }}</a></x-external-link>
--}}
@props(['title', 'address' => null, 'testid' => null])
@php
    $link = \App\Support\Kit\ExternalLink::of($address);
@endphp
@if ($link !== null)
<a href="{{ $link->address }}" target="_blank" rel="noopener noreferrer"@if ($testid !== null) data-testid="{{ $testid }}"@endif>{{ $title }}</a> <span class="text-secondary small" data-testid="externalLinkHost">{{ $link->host }}, opens in a new tab</span>@elseif ($address === null && ! $slot->isEmpty()){{ $slot }}@else{{ $title }}@endif