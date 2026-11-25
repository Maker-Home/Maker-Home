{{--
    The code panel on the instructor's card, under the scan panel: the code a person scans with their own
    phone, and what is so with it, in one of four states (`state`, App\Enums\CodePanelState). Its words
    are the event walk-in's unless the page gives its own: `steps`, the lines of the open code, and
    `used` and `ended`, the line of each of those states; the code to sign gives all three.

    Open: a square place for the code, which is the slot (the page draws the code there), on a white
    ground with a quiet zone round it, so a phone reads it in a dark theme too; beside it, or under it in
    a narrow panel, the lines of what to do, as a list, the walk-in's four, the last saying whom one code is
    for and how long it lasts (`minutes`, 10 unless the page says otherwise); then "New code" and "Close".
    Paying: "A person is paying." and "Add another walk-in".
    Used: the walk-in's "{name} is on the roster. Check them in.", the name being `name`, unless the page
    gives `used`, as the card does for a person and the people they registered.
    Ended: the walk-in's "The code ran out. Nobody used it."

    The line that says what is so is a live region, there in every state, so a change is read out. Each
    state has its icon and its word read aloud first, so the colour is never the only sign; while the
    code is open the code and its list say what is so, and the line holds the word alone, for a screen
    reader only.

    Each button submits the page's own form, named by its id (`new-code-form`, `close-form`,
    `let-in-form`), so the page decides the address, the method and the key, and it works with script
    off. A button with no form named is a plain button for the page's script. `testid` names the panel,
    its line, its place, its list and its buttons for the tests.

    The panel holds no script and makes no code: the page that uses it brings what draws the code.

        <x-code-panel :state="\App\Enums\CodePanelState::Open" new-code-form="newCode" close-form="closeCode">
            The code's drawing
        </x-code-panel>
        <x-code-panel :state="$state" :steps="$lines" :used="$signed" :ended="$ranOut" testid="signingCodePanel" />

    Classes: .mh-code, .mh-code--open, .mh-code--paying, .mh-code--used, .mh-code--ended, .mh-code__status,
    .mh-code__word, .mh-code__body, .mh-code__place, .mh-code__steps, .mh-code__actions.
--}}
@props([
    'state' => \App\Enums\CodePanelState::Open,
    'minutes' => 10,
    'name' => '',
    'newCodeForm' => null,
    'closeForm' => null,
    'letInForm' => null,
    'testid' => 'codePanel',
    'steps' => null,
    'used' => null,
    'ended' => null,
])
@php
    $line = match ($state) {
        \App\Enums\CodePanelState::Open => null,
        \App\Enums\CodePanelState::Paying => 'A person is paying.',
        \App\Enums\CodePanelState::Used => $used ?? $name.' is on the roster. Check them in.',
        \App\Enums\CodePanelState::Ended => $ended ?? 'The code ran out. Nobody used it.',
    };
    $lines = is_array($steps) ? array_values(array_filter($steps, 'is_string')) : [
        'They scan this code with their phone.',
        'They register and pay there.',
        'Once paid, their name is on the roster. Check them in.',
        'One person, and the people they register with them. The code lasts '.(int) $minutes.' minutes.',
    ];
    $buttons = match ($state) {
        \App\Enums\CodePanelState::Open => [
            ['words' => 'New code', 'form' => $newCodeForm, 'classes' => 'btn btn-outline-primary', 'testid' => $testid.'NewCode'],
            ['words' => 'Close', 'form' => $closeForm, 'classes' => 'btn btn-outline-secondary', 'testid' => $testid.'Close'],
        ],
        \App\Enums\CodePanelState::Paying => [
            ['words' => 'Add another walk-in', 'form' => $letInForm, 'classes' => 'btn btn-outline-primary', 'testid' => $testid.'LetIn'],
        ],
        default => [],
    };
@endphp
<div {{ $attributes->class(['mh-code', 'mh-code--'.$state->value]) }} data-testid="{{ $testid }}">
    @if ($line === null)
        <p class="mh-code__status visually-hidden" role="status" data-testid="{{ $testid }}Status"><span class="mh-code__word">{{ $state->word() }}</span></p>
        <div class="mh-code__body">
            <div class="mh-code__place" data-testid="{{ $testid }}Place">{{ $slot }}</div>
            <ol class="mh-code__steps" data-testid="{{ $testid }}Steps">
                @foreach ($lines as $step)
                    <li>{{ $step }}</li>
                @endforeach
            </ol>
        </div>
    @else
        <p class="mh-code__status" role="status" data-testid="{{ $testid }}Status"><x-icon :name="(string) $state->icon()" /> <span class="mh-code__word visually-hidden">{{ $state->word() }}:</span> {{ $line }}</p>
    @endif
    @if ($buttons !== [])
        <div class="mh-code__actions">
            @foreach ($buttons as $button)
                @if ($button['form'] !== null && $button['form'] !== '')
                    <button type="submit" form="{{ $button['form'] }}" class="{{ $button['classes'] }}" data-testid="{{ $button['testid'] }}">{{ $button['words'] }}</button>
                @else
                    <button type="button" class="{{ $button['classes'] }}" data-testid="{{ $button['testid'] }}">{{ $button['words'] }}</button>
                @endif
            @endforeach
        </div>
    @endif
</div>
