{{--
    What a form typed, carried whole as hidden fields by the next step of its save, a review (a
    certification's review and a role's carry their page's form): `values` is the form's input as the request gives it, each
    value written under its own name, a list or a group under its name with its keys in brackets, so the step's
    form sends back exactly what was typed. Never a secret: a step whose form holds one asks its own page.

        <x-kept-fields :values="$typed" />
--}}
@props(['values'])
@php
    $flat = [];
    $walk = static function (array $values, string $prefix) use (&$walk, &$flat): void {
        foreach ($values as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix.'['.$key.']';
            if (is_array($value)) {
                $walk($value, $name);
            } elseif (is_scalar($value)) {
                $flat[] = [$name, (string) $value];
            }
        }
    };
    $walk($values, '');
@endphp
@foreach ($flat as [$name, $value])
    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
@endforeach
