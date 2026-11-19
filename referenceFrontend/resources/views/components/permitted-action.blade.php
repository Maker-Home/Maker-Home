{{--
    A control that acts, for a person who may lack the permission for it (docs/codingStandards.md, Pages).
    Where `when` is true it draws its slot, the working control, and nothing else. Where false it draws a
    button in its place that cannot be pressed, takes no focus and says what it is (`label`) and, as its
    title and as words a screen reader reads after its label, the kit's one sentence. `testid` names the
    control in both states, so a test finds it either way; `small` draws the button of a row, and a class
    given is added to the button's own.

        <x-permitted-action :when="$mayClose" label="Close" testid="close"><button ...>Close</button></x-permitted-action>
--}}
@props(['when', 'label', 'testid', 'small' => false])
@if ($when)
    {{ $slot }}
@else
    <button type="button" {{ $attributes->class(['btn', 'btn-outline-secondary', 'btn-sm' => $small]) }} disabled title="{{ \App\Support\Kit\NoPermission::WORDS }}" data-testid="{{ $testid }}">{{ $label }}<span class="visually-hidden">, {{ \App\Support\Kit\NoPermission::WORDS }}</span></button>
@endif
