{{--
    The few words that say why a part of <x-fits> with `enabledWhen` is disabled, shown only while it is:
    drawn hidden where the part is enabled, and kept in step by public/assets/formFits.js. `as` is the
    element drawn, a div by default; any other attribute is written on it as given.
--}}
@aware(['enabledWhen' => null, 'current' => null, 'disabled' => false])
@props(['as' => 'div'])
@php
    $tag = in_array($as, ['div', 'span', 'p', 'small'], true) ? $as : throw new \InvalidArgumentException('<x-fits.words> draws no '.$as.'.');
    $enabled = ! $disabled && ($enabledWhen === null || \App\Support\Kit\Fits::choice($enabledWhen, $current));
@endphp
<{{ $tag }}{!! \App\Support\Kit\WrittenAttributes::of($attributes, []) !!} {{ \App\Support\Kit\Fits::DISABLED_WORDS }}{{ $enabled ? ' hidden' : '' }}>{{ $slot }}</{{ $tag }}>
