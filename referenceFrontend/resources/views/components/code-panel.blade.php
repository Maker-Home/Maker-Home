{{--
    The code panel of a code a person scans with their own phone, on the page of the code that the
    instructor's card opens in the modal: the code, and what is so with it, in one of four states (`state`,
    App\Enums\CodePanelState). Its words
    are the session walk-in's unless the page gives its own: `steps`, the lines of the open code, and
    `used` and `ended`, the line of each of those states; the code to sign gives all three.

    Open: a square place for the code, which is the slot (the page draws the code there), on a white
    ground with a quiet zone round it, so a phone reads it in a dark theme too; beside it, or under it in
    a narrow panel, the lines of what to do, as a list, the walk-in's four, the last saying whom one code is
    for and how long it lasts (`minutes`, 10 unless the page says otherwise); then "New code", and "Close" where
    the page names `close-form` (the walk-in's page names none: the box's own Close is its one Close).
    Paying: "A person is paying." and "Add another walk-in".
    Used: the walk-in's "{name} is on the roster. Check them in.", the name being `name`, unless the page
    gives `used`, as the card does for a person and the people they registered; then "Add another walk-in"
    where the page names `let-in-form`, or else "New code" where it names `new-code-form`.
    Ended: the walk-in's "The code ran out. Nobody used it.", then "New code" where the page names
    `new-code-form`.

    The line that says what is so is a live region, there in every state, so a change is read out. Each
    state has its icon and its word read aloud first, so the colour is never the only sign; while the
    code is open the code and its list say what is so, and the line holds the word alone, for a screen
    reader only.

    Each button submits the page's own form, named by its id (`new-code-form`, `close-form`,
    `let-in-form`), so the page decides the address, the method and the key, and it works with script
    off. New code of the open code and Add another walk-in of the paying code, with no form named, are plain
    buttons for the page's script; Close of the open code, and a button of a code used or ended, is drawn only
    where its form is named. `testid` names the panel,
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
            ['words' => 'New code', 'form' => $newCodeForm, 'testid' => $testid.'NewCode'],
            ...(is_string($closeForm) && $closeForm !== '' ? [['words' => 'Close', 'form' => $closeForm, 'testid' => $testid.'Close']] : []),
        ],
        \App\Enums\CodePanelState::Paying => [
            ['words' => 'Add another walk-in', 'form' => $letInForm, 'testid' => $testid.'LetIn'],
        ],
        \App\Enums\CodePanelState::Used => match (true) {
            is_string($letInForm) && $letInForm !== '' => [['words' => 'Add another walk-in', 'form' => $letInForm, 'testid' => $testid.'LetIn']],
            is_string($newCodeForm) && $newCodeForm !== '' => [['words' => 'New code', 'form' => $newCodeForm, 'testid' => $testid.'NewCode']],
            default => [],
        },
        \App\Enums\CodePanelState::Ended => is_string($newCodeForm) && $newCodeForm !== '' ? [['words' => 'New code', 'form' => $newCodeForm, 'testid' => $testid.'NewCode']] : [],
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
                    <x-button :testid="$button['testid']" :form="$button['form']">{{ $button['words'] }}</x-button>
                @else
                    <x-button :testid="$button['testid']" type="button">{{ $button['words'] }}</x-button>
                @endif
            @endforeach
        </div>
    @endif
</div>
