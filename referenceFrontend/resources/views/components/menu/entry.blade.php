{{--
    One entry of a menu: a link whose words are in a `nav-link-title` span, with aria-current="page" on
    the one for the page shown, which the stylesheet fills down the side and underlines along the top.
    `disabled` draws it greyed with no link, as the offline page shows an entry that needs the network.
    `noPermission` draws it the same for a person who lacks the permission for its page, and says so in
    the kit's one sentence, as its title and as words a screen reader reads after its label
    (docs/codingStandards.md, Pages).
--}}
@props(['href' => null, 'label', 'current' => false, 'disabled' => false, 'noPermission' => false])
@if ($noPermission)
    <span {{ $attributes->class(['nav-link', 'disabled']) }} aria-disabled="true" title="{{ \App\Support\Kit\NoPermission::WORDS }}"><span class="nav-link-title">{{ $label }}</span><span class="visually-hidden">, {{ \App\Support\Kit\NoPermission::WORDS }}</span></span>
@elseif ($disabled || $href === null)
    <span {{ $attributes->class(['nav-link', 'disabled']) }} aria-disabled="true"><span class="nav-link-title">{{ $label }}</span></span>
@else
    <a {{ $attributes->class(['nav-link']) }} href="{{ $href }}" @if ($current) aria-current="page" @endif><span class="nav-link-title">{{ $label }}</span></a>
@endif
