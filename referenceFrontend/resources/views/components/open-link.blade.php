{{--
    The address of a document that is a link, on its own page (CNT-7): the whole of `address` as text, and
    Open link, which opens it in a new tab, `target="_blank"` and `rel="noopener noreferrer"`, with its host
    and the words "opens in a new tab" beside it, by the rule of <x-external-link>
    (App\Support\Kit\ExternalLink). An address that rule refuses is drawn as text alone, with no button.

        <x-open-link :address="$document->linkAddress" />
--}}
@props(['address'])
@php
    $link = \App\Support\Kit\ExternalLink::of($address);
@endphp
<p class="text-break font-monospace" data-testid="linkAddress">{{ $address }}</p>
@if ($link !== null)
    <x-button variant="primary" :href="$link->address" new-tab testid="openLink">Open link</x-button>
    <span class="text-secondary small ms-2" data-testid="externalLinkHost">{{ $link->host }}, opens in a new tab</span>
@endif
