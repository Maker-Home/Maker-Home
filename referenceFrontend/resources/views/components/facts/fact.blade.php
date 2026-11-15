{{--
    One fact of <x-facts>: its label, small and upper case, and its value under it. `value` is the words,
    or a list of lines drawn one under the other ("Sat 21 November", "10:00 am to 1:00 pm"); every word is
    what an operation answers. `attention` draws the value amber, as a few seats left are.
--}}
@props(['label', 'value', 'attention' => false])
@php($lines = is_array($value) ? array_values($value) : [$value])
<div {{ $attributes->class(['mh-fact']) }}>
    <dt class="mh-fact__label">{{ $label }}</dt>
    <dd @class(['mh-fact__value', 'mh-fact__value--attention' => $attention])>
        @foreach ($lines as $line)
            <span class="mh-fact__line">{{ $line }}</span>
        @endforeach
    </dd>
</div>
