{{--
    A control that acts, for a person who may lack the permission for it (docs/codingStandards.md, Pages).
    `operation` names the call of the API the control makes, by its id: the control works where the person
    may make that call, as the generated client states its permission, and nowhere else, so no page keys a
    control by hand; several, as `mergePeople|mergePeopleWithSignIn`, where the control makes whichever of
    them the person may. `also` names the calls the control needs besides, separated by commas, every one of
    which the person must be allowed: the search of the roll a control opens before its act (`also="listPeople"`).
    `relationships` names what the person is to the record the control acts on, as the page read it
    (`[Relationship::Own]` on their own record, `Relationship::Instructor` on their class), so an operation
    built in for one of them is allowed as the server would answer it.
    `when` is a further condition of the page's own, true where it gives none. Where both
    hold it draws its slot, the working control, and nothing else. Where not it draws a
    button in its place that cannot be pressed, takes no focus and says what it is (`label`) and, as its
    title and as words a screen reader reads after its label, the kit's one sentence, or `words` where a
    page names the permission it lacks. `testid` names the
    control in both states, so a test finds it either way; `small` draws the button of a row, and a class
    given is added to the button's own. `icon` names the icon of a tile (.mh-icon-tile): the button is then
    drawn as that tile, its icon above its label and the words shown under it. `item` draws it as a line
    of the kit's dropdown button (<x-dropdown.item>): muted, and the words shown as a second, small line
    under its label, since the kit's stylesheet takes the pointer off a disabled line and a title alone
    would never show. `shownWhen` and `current` draw the disabled button hidden where the choice they name
    does not fit, as <x-fits> does, and the working control in the slot is given them itself.

        <x-permitted-action operation="closeRecoveryCase" label="Close" testid="close"><button ...>Close</button></x-permitted-action>
--}}
@props(['operation' => null, 'also' => null, 'relationships' => [], 'when' => true, 'label', 'testid', 'small' => false, 'icon' => null, 'item' => false, 'words' => \App\Support\Kit\NoPermission::WORDS, 'shownWhen' => null, 'current' => null])
@php($fitMarks = \App\Support\Kit\Fits::shownMarks($shownWhen, $current))
@php($mayCall = static fn (string $one): bool => app(\App\Services\Admin\CurrentPerson::class)->mayCallAs($one, $relationships))
@php($callable = ($operation === null || array_any(explode('|', $operation), $mayCall)) && ($also === null || array_all(explode(',', $also), $mayCall)))
@if ($when && $callable)
    {{ $slot }}
@elseif ($item)
    <button type="button" {{ $attributes->class(['dropdown-item', 'mh-dropdown__off']) }} disabled title="{{ $words }}" data-testid="{{ $testid }}"{!! $fitMarks !!}>{{ $label }}<span class="visually-hidden">,</span> <span class="mh-dropdown__words">{{ $words }}</span></button>
@elseif ($icon !== null)
    <button type="button" {{ $attributes->class(['mh-icon-tile']) }} disabled title="{{ $words }}" data-testid="{{ $testid }}"{!! $fitMarks !!}><x-icon :name="$icon" /><span>{{ $label }}<span class="visually-hidden">,</span></span><span class="mh-icon-tile__words">{{ $words }}</span></button>
@else
    <button type="button" {{ $attributes->class(['btn', 'btn-outline-secondary', 'btn-sm' => $small]) }} disabled title="{{ $words }}" data-testid="{{ $testid }}"{!! $fitMarks !!}>{{ $label }}<span class="visually-hidden">, {{ $words }}</span></button>
@endif
