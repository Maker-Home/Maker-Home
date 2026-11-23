{{--
    One step of onboarding, a row of <x-onboarding>'s list: the mark (`mark`, App\Enums\OnboardingMark),
    a check for Done or an empty circle for To do, whose word a screen reader hears first, so the colour
    is never the only sign, or none where `mark` is null, for a step whose state the person is not shown; the step's name (`title`); under it one line of state (`line`), where there is
    one; under that, where the server refused the step, its own words (`refusal`) in the danger tone, with
    its icon and the word Error; and one button.

    The button says `action` and leads to the step's form (`href`), a link of its own. It is drawn working
    where `permitted` is true and `waitsOn` is null. Where `permitted` is false it is drawn disabled with
    the kit's sentence (<x-permitted-action>). Where the step waits on another, `waitsOn` holds the words
    that say so, such as "Check the ID first.", and the button is drawn disabled with them as its title and
    as words a screen reader reads after its label. Without `action`, or working without `href`, the row
    has no button. Where the step's form is a page that opens in the modal, `target` names the parts of the
    page under it that a save redraws, as ids, and the link is marked to open it there (data-mh-modal,
    data-mh-target); a page gives it as a constant of a class (`:target="\App\…::NAME"`), which the check
    of the parts reads where the step is drawn. The row works with script off, and draws only what the
    page gives it.

    `id` is the row's id, so the row can be drawn again alone. `testid` names the row, and with "Mark",
    "Line", "Action", "More" and "Refusal" its parts. On a phone, under 36rem, the mark, name and line stand on one
    row and the button under them at the full width; wider, the button stands at the row's end.

        <x-onboarding.step id="stepId" :mark="\App\Enums\OnboardingMark::ToDo" title="ID and legal name" line="Not checked yet." action="Check ID" :href="$form" />
        <x-onboarding.step id="stepOrientation" :mark="\App\Enums\OnboardingMark::ToDo" title="Orientation" action="Grant" :href="$form" waits-on="Check the ID first." />
        <x-onboarding.step id="stepAgreements" :mark="\App\Enums\OnboardingMark::ToDo" title="Agreements" :more="[['words' => 'Email the link', 'href' => $email, 'permitted' => true]]"><form …>…</form></x-onboarding.step>

    Classes: .mh-onboarding__step, .mh-onboarding__mark, .mh-onboarding__mark--done, .mh-onboarding__body,
    .mh-onboarding__name, .mh-onboarding__line, .mh-onboarding__refusal, .mh-onboarding__action,
    .mh-onboarding__more, .mh-onboarding__more-toggle, .mh-onboarding__more-acts.
--}}
@props(['id', 'mark', 'title', 'line' => null, 'action' => null, 'href' => null, 'target' => null, 'permitted' => true, 'waitsOn' => null, 'refusal' => null, 'more' => [], 'testid' => 'onboardingStep'])
@php
    $mark = $mark === null || $mark instanceof \App\Enums\OnboardingMark ? $mark : \App\Enums\OnboardingMark::from((string) $mark);
    $done = $mark === \App\Enums\OnboardingMark::Done;
    $hasLine = is_string($line) && $line !== '';
    $hasRefusal = is_string($refusal) && $refusal !== '';
    $waits = is_string($waitsOn) && $waitsOn !== '';
    $isPermitted = $permitted === true;
    $leads = is_string($href) && $href !== '';
    $hasAction = is_string($action) && $action !== '' && ($leads || ! $isPermitted || $waits);
    $opens = is_string($target) && trim($target) !== '';
    $own = trim((string) $slot) !== '';
    $acts = array_values(array_filter(is_array($more) ? $more : [], static fn (mixed $act): bool => is_array($act) && is_string($act['words'] ?? null) && is_string($act['href'] ?? null)));
    $hasAction = $hasAction || $own;
@endphp
<li {{ $attributes->class(['list-group-item', 'mh-onboarding__step']) }} id="{{ $id }}" data-testid="{{ $testid }}">
    @if ($mark !== null)
        <span @class(['mh-onboarding__mark', 'mh-onboarding__mark--done' => $done]) data-testid="{{ $testid }}Mark"><x-icon :name="$mark->icon()" /><span class="visually-hidden">{{ $mark->word() }}: </span></span>
    @else
        <span class="mh-onboarding__mark" aria-hidden="true"></span>
    @endif
    <div class="mh-onboarding__body">
        <span class="mh-onboarding__name">{{ $title }}</span>
        @if ($hasLine)
            <span class="mh-onboarding__line" data-testid="{{ $testid }}Line">{{ $line }}</span>
        @endif
        @if ($hasRefusal)
            <p class="mh-onboarding__refusal" data-testid="{{ $testid }}Refusal"><x-icon name="alert-circle" /> <span><span class="visually-hidden">Error: </span>{{ $refusal }}</span></p>
        @endif
    </div>
    @if ($hasAction || $acts !== [])
        <div class="mh-onboarding__action">
            @if ($own)
                {{ $slot }}
            @elseif ($hasAction)
                <x-permitted-action :when="$isPermitted" :label="$action" :testid="$testid.'Action'">
                    @if ($waits)
                        <button type="button" class="btn btn-outline-secondary" disabled title="{{ $waitsOn }}" data-testid="{{ $testid }}Action">{{ $action }}<span class="visually-hidden">, {{ $waitsOn }}</span></button>
                    @else
                        <a @class(['btn', 'btn-primary' => ! $done, 'btn-outline-secondary' => $done]) href="{{ $href }}"@if ($opens) data-mh-modal data-mh-target="{{ $target }}"@endif data-testid="{{ $testid }}Action">{{ $action }}</a>
                    @endif
                </x-permitted-action>
            @endif
            @if ($acts !== [])
                <details class="mh-onboarding__more" data-testid="{{ $testid }}More">
                    <summary class="btn btn-ghost-secondary mh-onboarding__more-toggle"><span aria-hidden="true">&hellip;</span><span class="visually-hidden">More</span></summary>
                    <div class="mh-onboarding__more-acts">
                        @foreach ($acts as $act)
                            <x-permitted-action :when="($act['permitted'] ?? true) === true" :label="$act['words']" :testid="$testid.'More'.$loop->iteration">
                                <a class="btn btn-outline-secondary" href="{{ $act['href'] }}"@if ($opens) data-mh-modal data-mh-target="{{ $target }}"@endif data-testid="{{ $testid }}More{{ $loop->iteration }}">{{ $act['words'] }}</a>
                            </x-permitted-action>
                        @endforeach
                    </div>
                </details>
            @endif
        </div>
    @endif
</li>
