{{--
    A page's guided tour (docs/design.md POR-21), from its declaration (`tour`, App\Support\Tours\Tour):
    its steps as a hidden list, then the library's stylesheet and script and the frontend's own
    public/assets/tour.js, each from the frontend's own origin. The list carries the tour's name and
    version; each item carries its step's target, where it has one, and its title and text as plain
    text. The script lights each target by its `data-mh-tour-target`, leaves out a step whose target is
    not on the page, and stands a step with no target in the middle of the page. With `auto`, the tour
    starts by itself the first time the person opens the page in that browser. With script off the
    list stays hidden and nothing is drawn. A page has one tour; <x-tour.start> starts it again.

    A page whose controls must first be set for the tour names the address that sets them (`prepare`, a
    link of the frontend's own): starting the tour, by itself or by Take the tour, then opens that address
    in its place, and the page it comes back to is drawn with `now`, which starts the tour at once.

        <x-tour :tour="$tour" auto />
        <x-tour :tour="$tour" auto :prepare="$setForTheTour" :now="$justSet" />
--}}
@props(['tour', 'auto' => false, 'prepare' => null, 'now' => false])
<ol class="mh-tour" hidden data-mh-tour="{{ $tour->name }}" data-mh-tour-version="{{ $tour->version }}"{{ $auto ? ' data-mh-tour-auto' : '' }}@if (is_string($prepare) && $prepare !== '') data-mh-tour-prepare="{{ $prepare }}"@endif{{ $now ? ' data-mh-tour-now' : '' }} data-testid="tour">
    @foreach ($tour->steps as $step)
        @if ($step->target !== null)<li data-mh-tour-step data-mh-tour-for="{{ $step->target }}">@else<li data-mh-tour-step>@endif<span data-mh-tour-title>{{ $step->title }}</span> <span data-mh-tour-text>{{ $step->text }}</span></li>
    @endforeach
</ol>
<link rel="stylesheet" href="/assets/vendor/driver.js/driver.css?v={{ (int) filemtime(public_path('assets/vendor/driver.js/driver.css')) }}">
<script src="/assets/vendor/driver.js/driver.js.iife.js?v={{ (int) filemtime(public_path('assets/vendor/driver.js/driver.js.iife.js')) }}" defer></script>
@once('tourScript')
    <script src="/assets/tour.js?v={{ (int) filemtime(public_path('assets/tour.js')) }}" defer></script>
@endonce
