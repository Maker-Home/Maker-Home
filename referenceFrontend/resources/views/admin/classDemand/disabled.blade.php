{{--
    A button of a row the person lacks the permission for: drawn, disabled, and saying so in a few words
    (docs/codingStandards.md, Pages). $label is what it says; $testid names it for the tests.
--}}
@use('App\Support\Kit\NoPermission')
<button type="button" class="btn btn-outline-secondary btn-sm" disabled title="{{ NoPermission::WORDS }}" data-testid="{{ $testid }}">{{ $label }}<span class="visually-hidden">, {{ NoPermission::WORDS }}</span></button>
