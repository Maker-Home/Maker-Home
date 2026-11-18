{{--
    What one filter of the list's bar opens (<x-list-bar>, docs/design.md ADM-1): for a choice, yes or no,
    or a record, its choices as links, "Any" first, which clears it, the one the address holds marked
    aria-current="true"; for a range of days or text, a small form with Apply, sent to the list's address
    (`action`) with the rest of its query, and "Any" while it is set. `withoutAny` leaves out Any, for a
    filter under Add filter, which is not set.
--}}
@props(['pill', 'action', 'withoutAny' => false])
@if ($pill->fields === [])
    @foreach ($pill->choices as $index => $choice)
        @if (! ($withoutAny && $index === 0))
            <a class="mh-bar__choice" href="{{ $choice->href }}" @if ($choice->current) aria-current="true" @endif>{{ $choice->label }}</a>
        @endif
    @endforeach
@else
    <form method="get" action="{{ $action }}" class="mh-bar__form" data-testid="form-{{ $pill->field }}">
        @foreach ($pill->fields as $field)
            <label class="form-label" for="bar-{{ $field->name }}">{{ $field->label }}</label>
            <input type="{{ $field->type }}" class="form-control" id="bar-{{ $field->name }}" name="{{ $field->name }}" value="{{ $field->value }}">
        @endforeach
        @foreach ($pill->kept as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <div class="mh-bar__actions">
            <button type="submit" class="btn btn-primary btn-sm">Apply</button>
            @if ($pill->clear !== null)
                <a class="btn btn-link btn-sm" href="{{ $pill->clear }}">Any</a>
            @endif
        </div>
    </form>
@endif
