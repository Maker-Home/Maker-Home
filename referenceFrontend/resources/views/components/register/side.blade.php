{{--
    One side of the registration panel (<x-register>): its title and, under it, one line where the title
    alone does not say enough ("No account is made."); on the right the price, large, with a few words
    under it where they help ("for members"); then what the side holds (the slot). `id` names the title,
    which labels the side; `level` is the title's heading level, one under the heading the panel stands
    under. Every word is what the page passes: the price is what an operation answers, never worked out
    here.
--}}
@props(['id', 'title', 'line' => null, 'price' => null, 'priceNote' => null, 'level' => 3])
@php($heading = 'h'.max(2, min(6, (int) $level)))
<section {{ $attributes->class(['mh-register__part']) }} aria-labelledby="{{ $id }}">
    <div class="d-flex align-items-start justify-content-between gap-3 mb-3">
        <div>
            <{{ $heading }} class="h3 mb-1" id="{{ $id }}">{{ $title }}</{{ $heading }}>
            @if ($line !== null && $line !== '')
                <p class="text-secondary mb-0">{{ $line }}</p>
            @endif
        </div>
        @if ($price !== null && $price !== '')
            <p class="mh-register__price text-end text-nowrap mb-0" data-testid="price">
                <span class="d-block fs-1 fw-bold lh-1">{{ $price }}</span>
                @if ($priceNote !== null && $priceNote !== '')
                    <small class="text-secondary">{{ $priceNote }}</small>
                @endif
            </p>
        @endif
    </div>
    {{ $slot }}
</section>
