{{--
    A button of a row the person lacks the permission for: drawn, disabled, and saying so in a few words
    (docs/codingStandards.md, Pages). $label is what it says; $testid names it for the tests.
--}}
@use('App\Http\Controllers\Admin\ClassDemand\ClassDemandTabs')
<button type="button" class="btn btn-outline-secondary btn-sm" disabled title="{{ ClassDemandTabs::NO_PERMISSION }}" data-testid="{{ $testid }}">{{ $label }}<span class="visually-hidden">, {{ ClassDemandTabs::NO_PERMISSION }}</span></button>
