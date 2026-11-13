{{--
    One icon of the kit's icon set, drawn inline from resources/icons/<name>.svg, where each is copied
    when a page first uses it. An icon is decoration beside words, so it is hidden from screen readers.
    The name comes from a template, never from a person.
--}}
@props(['name'])
@php
    if (preg_match('/^[a-z0-9-]+$/', $name) !== 1 || ! is_file(resource_path('icons/'.$name.'.svg'))) {
        throw new InvalidArgumentException('There is no icon '.$name.' in resources/icons.');
    }
    $svg = (string) file_get_contents(resource_path('icons/'.$name.'.svg'));
@endphp
{!! preg_replace('/^<svg\b/', '<svg aria-hidden="true" focusable="false"', trim($svg)) !!}
