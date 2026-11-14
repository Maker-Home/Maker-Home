{{--
    A list's filters, as one row over the list on a wide screen. On a phone they fold under one link,
    "Filters", which names how many are on; the link points at the filters' own id, and the stylesheet
    shows the filters that are the address's target, so they open with script off. While a filter is on
    they are drawn open.

    The slot holds the fields, each with its label, as plain choices (<x-choices>) where a question has
    a few answers. The form is a GET to `action`, the list's own page, and "Clear" leads back to it with
    no filter.
--}}
@props(['action', 'id' => 'filters', 'active' => 0, 'label' => 'Filter the list'])
<div {{ $attributes->class(['mh-filters', 'mh-filters--open' => $active > 0]) }} id="{{ $id }}">
    <a class="mh-filters__open btn btn-outline-secondary" href="#{{ $id }}">
        <x-icon name="filter" />
        Filters
        @if ($active > 0)
            <span class="badge bg-primary text-primary-fg ms-1">{{ $active }} on</span>
        @endif
    </a>
    <form method="get" action="{{ $action }}" class="mh-filters__form" aria-label="{{ $label }}">
        {{ $slot }}
        <div class="mh-filters__actions">
            <button type="submit" class="btn btn-primary">Show</button>
            @if ($active > 0)
                <a class="btn btn-link" href="{{ $action }}">Clear</a>
            @endif
        </div>
    </form>
</div>
