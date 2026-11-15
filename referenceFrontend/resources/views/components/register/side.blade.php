{{--
    One side of the registration panel (<x-register>): its title and, under it, one line where the title
    alone does not say enough ("No account is made."); on the right the price, large, with a few words
    under it where they help ("for members"); then what the side holds (the slot). `id` names the title,
    which labels the side; `level` is the title's heading level, one under the heading the panel stands
    under. `good` draws the price green, as the member's free price is. Every word is what the page
    passes: the price is what an operation answers, never worked out here.

    Classes: .mh-register__part, .mh-register__head, .mh-register__title, .mh-register__line,
    .mh-register__price, .mh-register__price--good.
--}}
@props(['id', 'title', 'line' => null, 'price' => null, 'priceNote' => null, 'level' => 3, 'good' => false])
@php($heading = 'h'.max(2, min(6, (int) $level)))
<section {{ $attributes->class(['mh-register__part']) }} aria-labelledby="{{ $id }}">
    <div class="mh-register__head">
        <div>
            <{{ $heading }} class="mh-register__title" id="{{ $id }}">{{ $title }}</{{ $heading }}>
            @if ($line !== null && $line !== '')
                <p class="mh-register__line">{{ $line }}</p>
            @endif
        </div>
        @if ($price !== null && $price !== '')
            <p @class(['mh-register__price', 'mh-register__price--good' => $good]) data-testid="price">
                {{ $price }}
                @if ($priceNote !== null && $priceNote !== '')
                    <small>{{ $priceNote }}</small>
                @endif
            </p>
        @endif
    </div>
    {{ $slot }}
</section>
