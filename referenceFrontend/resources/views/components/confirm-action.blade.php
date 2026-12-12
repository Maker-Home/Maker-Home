{{--
    An "are you sure" box: a <details> element whose heading is the button (`label`), and whose body holds
    the question (`title`), what will happen (the slot), the real button (`confirm`) in its form, and Keep
    it. With script off it opens in place, under its button, and every part works. With script,
    public/assets/modal.js shows the same body as a modal (the kit's `.mh-modal`), and gives it back when it
    closes. Where the box names the parts of the page its answer redraws (`target`, ids of parts written on
    its form as data-mh-target), Confirm acts in place: public/assets/parts.js sends the form, closes the
    dialog and redraws those parts, with the sentence as a notice. Without one, or marked as a page of its
    own (`page`, written as data-mh-page), the form is sent as an ordinary form, so the page the server
    answers is drawn whole. Either way the dialog that confirms it is you is drawn whole over its page, so
    there are never two dialogs at once.

    `action` and `method` are the form's address and method (POST by default; any other is sent as
    Laravel's `_method`); `fields` is a slot for the form's hidden fields. `tone` is the kit's colour of
    the two buttons, `danger` by default; `small` draws the opening button small, for a row of a table.
    `keep` is where Keep it leads with script off: the page's own path by default, never its query, so the
    box closes as the page is drawn again. `id` is the box's id, unique on its page; `testid` names it for
    the tests; `level` is the question's heading level, 2 by default; `open` draws the box open, as the
    component page shows it. `keepLabel` is what Keep it says where "it" points at nothing, as "Stay
    signed in". `opens` draws the box open and marks it for public/assets/modal.js to show as a modal as
    the page is drawn, for a box the server's answer asks of the person. `signOut` marks the form as one that signs this browser out (data-mh-sign-out), so
    public/assets/signOut.js forgets what the browser kept as it is sent; such a form is always a page of its
    own and carries no target. `shownOnce`, beside `page`, marks the form as one whose answer shows a
    secret once (data-mh-shown-once): the browser sends it itself, never a script, and the page it answers
    is drawn whole; it carries no target. `etag` is the version of the record the box's form changes, as
    App\Support\Admin\RecordTags::forForm() gave it, drawn beside the forgery token (<x-record-tag>);
    null for a box that changes no record of its own. `confirmShownWhen` stands the real button only
    while a choice of the form fits it, and `confirmCurrent` is that choice's value as the box is drawn,
    as <x-fits> takes them, where a further button in `actions`, a slot drawn before it, stands for each
    other choice, as a form's own page draws them (<x-modal-page>'s `saveShownWhen`).

    `item` draws the opening button as a line of the kit's dropdown button (<x-dropdown>), in the danger
    colour where `tone` is danger; with script off the box opens in place under its line, and with script
    it is shown in the modal, the focus going back to the dropdown's button when it closes without acting.
    `form` is the id of a form elsewhere on the page that Confirm sends (its form attribute), for a box
    whose button sends the fields typed into the form around it: the box then writes no form of its own,
    so `action`, `method`, `fields`, `target`, `page`, `signOut` and `etag` are those of that form, and
    `name` and `value` are the pair Confirm sends with it.
--}}
@props(['id', 'label', 'title', 'action' => null, 'confirm', 'method' => 'post', 'tone' => 'danger', 'small' => false, 'keep' => null, 'testid' => null, 'fields' => null, 'level' => 2, 'open' => false, 'keepLabel' => 'Cancel', 'signOut' => false, 'opens' => false, 'target' => null, 'page' => false, 'etag' => null, 'confirmShownWhen' => null, 'confirmCurrent' => null, 'actions' => null, 'item' => false, 'form' => null, 'name' => null, 'value' => null, 'shownOnce' => false])
@php
    $verb = strtoupper($method);
    $keepHref = $keep ?? request()->getPathInfo();
@endphp
<details class="mh-confirm-action" id="{{ $id }}" data-mh-confirm-action @if ($testid !== null) data-testid="{{ $testid }}" @endif @if ($open || $opens) open @endif @if ($opens) data-mh-confirm-action-opens @endif>
    <summary @class(['btn' => ! $item, 'btn-outline-'.$tone => ! $item, 'btn-sm' => $small && ! $item, 'dropdown-item' => $item, 'text-danger' => $item && $tone === 'danger'])>{{ $label }}</summary>
    <div class="mh-confirm-action__body" data-mh-confirm-action-body data-mh-modal-title-id="{{ $id }}Title">
        <x-modal-header :title="$title" :id="$id.'Title'" :level="$level" />
        @if ($form !== null)
            <div class="mh-modal__fields">
                {{ $slot }}
            </div>
            <footer class="mh-modal__actions">
                <x-button variant="link" :href="$keepHref" data-mh-modal-close>{{ $keepLabel }}</x-button>
                @if ($actions !== null && trim((string) $actions) !== '')
                    {{ $actions }}
                @endif
                <x-button :variant="$tone" :form="$form" :name="$name" :value="$value" :shown-when="$confirmShownWhen" :current="$confirmCurrent">{{ $confirm }}</x-button>
            </footer>
        @else
            <form class="mh-modal__form" method="post" action="{{ $action }}"@if ($signOut) data-mh-sign-out @elseif ($shownOnce) data-mh-page data-mh-shown-once @elseif ($target !== null) data-mh-target="{{ $target }}" @elseif ($page) data-mh-page @endif>
                @csrf
                @if ($etag !== null)
                    <x-record-tag :etag="$etag" />
                @endif
                @if ($verb !== 'POST')
                    @method($verb)
                @endif
                {{ $fields }}
                <div class="mh-modal__fields">
                    {{ $slot }}
                </div>
                <footer class="mh-modal__actions">
                    <x-button variant="link" :href="$keepHref" data-mh-modal-close>{{ $keepLabel }}</x-button>
                    @if ($actions !== null && trim((string) $actions) !== '')
                        {{ $actions }}
                    @endif
                    <x-button :variant="$tone" :shown-when="$confirmShownWhen" :current="$confirmCurrent">{{ $confirm }}</x-button>
                </footer>
            </form>
        @endif
    </div>
</details>
