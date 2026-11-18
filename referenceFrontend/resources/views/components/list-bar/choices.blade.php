{{--
    The fields of one filter of the list's bar (<x-list-bar>, docs/design.md ADM-1), which belong to the
    bar's one form and are sent by its Apply: for a choice, yes or no, a record, or the order, a radio for
    each choice, "Any" first, the one the address holds checked; for a range of days or text, its fields.
--}}
@props(['pill'])
@if ($pill->fields === [])
    <div class="mh-bar__radios" role="radiogroup" aria-label="{{ $pill->label }}">
        @foreach ($pill->choices as $choice)
            <label class="mh-bar__choice mh-bar__radio">
                <input type="radio" class="form-check-input" name="{{ $pill->field }}" value="{{ $choice->value }}" @checked($choice->checked)>
                <span>{{ $choice->label }}</span>
            </label>
        @endforeach
    </div>
@else
    <div class="mh-bar__fieldset">
        @foreach ($pill->fields as $field)
            <label class="form-label" for="bar-{{ $field->name }}">{{ $field->label }}</label>
            <input type="{{ $field->type }}" class="form-control" id="bar-{{ $field->name }}" name="{{ $field->name }}" value="{{ $field->value }}">
        @endforeach
    </div>
@endif
