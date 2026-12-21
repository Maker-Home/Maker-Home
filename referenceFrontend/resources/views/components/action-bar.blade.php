{{--
    The bar of a page's quick acts (docs/design.md POR-12): up to three acts in one row, the slot, the middle
    one the page's primary, as the page draws them with <x-button> or a form of its own. On a narrow screen,
    below 62rem, it is fixed to the foot of the window, above the page, so the acts are under the thumb at
    every scroll position, and the page's body gets room at its foot so its last row is never under the
    bar; from 62rem it is an ordinary row where the page draws it. An act that a press only shows or hides
    something with is the page's own button; the bar holds no script.

    `label` names the bar to a screen reader. `part`, where given, makes the bar a part of the page that a
    press redraws (data-mh-part, public/assets/parts.js), by that id. `testid` names it for the tests. A bar
    with nothing in it draws nothing, so the page's foot keeps no room for it.

        <x-action-bar label="Class acts" part="cardBar">
            <x-button testid="scan">Scan</x-button>
            <x-button variant="primary">Start class</x-button>
            <x-button>Walk-in</x-button>
        </x-action-bar>

    Classes: .mh-action-bar.
--}}
@props(['label', 'part' => null, 'testid' => 'actionBar'])
@if (is_string($part) && $part !== '')
    <div id="{{ $part }}" data-mh-part class="mh-action-bar__part">
        @if (trim((string) $slot) !== '')
            <div {{ $attributes->class(['mh-action-bar']) }} role="group" aria-label="{{ $label }}" data-testid="{{ $testid }}">{{ $slot }}</div>
        @endif
    </div>
@elseif (trim((string) $slot) !== '')
    <div {{ $attributes->class(['mh-action-bar']) }} role="group" aria-label="{{ $label }}" data-testid="{{ $testid }}">{{ $slot }}</div>
@endif
