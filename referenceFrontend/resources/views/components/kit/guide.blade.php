{{--
    A part's guide on the kit's pages, three cells side by side and stacked on a phone: "Use it when",
    the group's words for the part (`part`, the id of its heading, App\Enums\KitGroup::part()); "Not for",
    what the part is not for and what to use instead (`not`, each named part a link, <x-kit.link>); and
    "How it works", the rules a page keeps when it draws the part (`how`).
    Classes: .mh-kit-guide, .mh-kit-guide__cell, .mh-kit-guide__title.
--}}
@props(['part', 'not', 'how'])
<div class="mh-kit-guide" data-testid="kitGuide">
    <div class="mh-kit-guide__cell">
        <h3 class="mh-kit-guide__title">Use it when</h3>
        <p class="mb-0">{{ \App\Enums\KitGroup::part($part)['use'] }}</p>
    </div>
    <div class="mh-kit-guide__cell">
        <h3 class="mh-kit-guide__title">Not for</h3>
        <p class="mb-0">{{ $not }}</p>
    </div>
    <div class="mh-kit-guide__cell">
        <h3 class="mh-kit-guide__title">How it works</h3>
        <p class="mb-0">{{ $how }}</p>
    </div>
</div>
