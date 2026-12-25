{{--
    The kit's dropdown button (`docs/reference/frontend.md`, The kit's components): a button that opens a list under it. Every
    menu of the site that drops down from a button is drawn by it: the More of a record's head, the menus
    of a list's bar, the account menu, the theme menu and the "…" of an onboarding step. It is a <details>
    element of the class `dropdown mh-dropdown`, so it opens and closes with script off: a press, Enter or
    Space on its button opens it, and each line is a link or a form. With script, public/assets/menu.js
    closes it on Escape, which gives the focus back to its button, on a press outside it, and when another
    opens. It is a list that is shown and hidden, not an ARIA menu: Tab moves through what it holds. Below
    the kit's small breakpoint the same list is a sheet from the foot of the screen over a backdrop, titled
    with the button's words (`data-mh-sheet-title`), and menu.js adds Cancel at its foot.

    Its <summary> is drawn as the kit's button: `variant`, a case of App\Enums\ButtonVariant or its value,
    `small` and `icon` as <x-button> takes them, the words (`label`) and a chevron after them. `hideLabel`
    keeps the words for a screen reader alone. The slot `toggle` stands in the button in place of the
    words, as the account's round mark, and the words are then for a screen reader alone. A class given is
    added to the button's own; every other attribute is written on the <details> element. `current` marks
    the button aria-current, as a pill of a list's bar that is set. `align` is the edge of the button the
    list lines up with: `start`, or `end` for a button at the right of its row, as More. `id` and `testid`
    name the element, and `open` draws it open. A dropdown that holds a box drawn open
    (<x-confirm-action>'s `open` or `opens`), as a refusal comes back with it, is drawn open too, so the
    box is seen with script off.

    The list is the kit's `dropdown-menu`. Its lines are <x-dropdown.item>, <x-dropdown.divider> between
    groups and <x-dropdown.header> over one; an act that asks first is <x-confirm-action item>. Anything
    else in the slot is drawn as given inside the list: a filter's fields, the theme's choice.

        <x-dropdown label="More" small align="end" testid="more"><x-dropdown.item :href="$duplicate" modal>Duplicate</x-dropdown.item></x-dropdown>
--}}
@props(['label', 'variant' => \App\Enums\ButtonVariant::Secondary, 'small' => false, 'icon' => null, 'hideLabel' => false, 'align' => 'start', 'current' => false, 'id' => null, 'testid' => null, 'open' => false, 'toggle' => null])
@php
    $look = $variant instanceof \App\Enums\ButtonVariant ? $variant : \App\Enums\ButtonVariant::from($variant);
    $classes = $attributes->class(['btn', $look->colour(), 'btn-sm' => $small])->get('class');
    $drawnOpen = $open || preg_match('/<details\b[^>]*\bdata-mh-confirm-action\b[^>]*\sopen(?=[\s>])/', (string) $slot) === 1;
    $toggled = $toggle !== null && trim((string) $toggle) !== '';
    $marks = ($drawnOpen ? ' open' : '').($id !== null ? ' id="'.e($id).'"' : '').($testid !== null ? ' data-testid="'.e($testid).'"' : '');
    $marks .= \App\Support\Kit\WrittenAttributes::of($attributes);
@endphp
<details @class(['dropdown', 'mh-dropdown', 'mh-dropdown--end' => $align === 'end']){!! $marks !!}>
    <summary class="{{ $classes }}"@if ($current) aria-current="true"@endif>@if ($toggled){{ $toggle }}<span class="visually-hidden">{{ $label }}</span>@elseif ($hideLabel)@if ($icon !== null)<x-icon :name="$icon" />@endif<span class="visually-hidden">{{ $label }}</span>@elseif ($icon !== null)<x-icon :name="$icon" />{{ $label }}<x-icon name="chevron-down" />@else{{ $label }}<x-icon name="chevron-down" />@endif</summary>
    <div class="dropdown-menu" data-mh-sheet-title="{{ $label }}">
        {{ $slot }}
    </div>
</details>
