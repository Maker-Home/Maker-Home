{{--
    A search over what one page already shows, which keeps only the items whose words hold every word
    typed, as a person types (App\Support\Kit\FilterBox): the settings by name and key. `for` is the id of
    the element that holds the items. Each item in it is marked data-mh-filter-item, with its words in
    data-mh-filter-text; a group of items, a card, is marked data-mh-filter-group and is hidden while none of
    its items is shown. `label` names the field for a screen reader, `placeholder` says what it searches,
    `value` is the search the page was sent, and `empty` is the line shown while nothing is kept, which
    `none` says the page drew shown. It is a GET form to `action`, the page itself, with one field,
    App\Support\Kit\FilterBox::FIELD, and Search. With script, public/assets/filterBox.js, which every page
    loads, hides and shows the items as the field changes and keeps the address as it is; with script off
    Search sends the form and the page draws hidden every item the search drops, by the same rule.
--}}
@use('App\Support\Kit\FilterBox')
@props(['for', 'action', 'label', 'placeholder' => null, 'value' => '', 'empty', 'none' => false, 'testid' => null])
<form method="get" action="{{ $action }}" role="search" class="mh-filter-box" data-mh-filter-box="{{ $for }}" @if ($testid !== null) data-testid="{{ $testid }}" @endif>
    <label class="visually-hidden" for="{{ $for }}-filter">{{ $label }}</label>
    <div class="input-group">
        <input type="search" class="form-control" id="{{ $for }}-filter" name="{{ FilterBox::FIELD }}" value="{{ $value }}" @if ($placeholder !== null) placeholder="{{ $placeholder }}" @endif
               autocomplete="off" spellcheck="false" aria-controls="{{ $for }}" data-mh-filter-field>
        <x-button>Search</x-button>
    </div>
    <p class="mh-filter-box__empty text-secondary" role="status" data-mh-filter-empty @if (! $none) hidden @endif>{{ $empty }}</p>
</form>
