{{--
    The steps of onboarding for one person, as a card (<x-card>, flush) titled Onboarding: under the title
    the count, "{done} of {of} done" (`done`, `of`), a live region, so a screen reader hears it change;
    then the slot, the steps (<x-feature::onboarding.onboarding.step>), in a flush list. The card draws only what the page
    gives it and calls nothing.

    `id` names the card's title, which labels the card; the count's id is `id` and "Count", so the count
    can be drawn again alone. `testid` names the card, and with "Count" its count. `level` is the title's
    heading level, as <x-card> takes it. `title`, Onboarding where none is given, is the card's title, which
    the kit's page changes where it shows the card twice, since two cards on one page are told apart by it.

        <x-feature::onboarding.onboarding id="onboarding" :done="2" :of="5">
            <x-feature::onboarding.onboarding.step id="stepAgreements" :mark="\App\Enums\OnboardingMark::Done" title="Agreements" line="Signed at 9:58, on their phone" />
        </x-feature::onboarding.onboarding>

    Classes: .mh-onboarding, .mh-onboarding__count.
--}}
@props(['id', 'done', 'of', 'level' => 2, 'testid' => 'onboarding', 'title' => 'Onboarding'])
<x-card :title="$title" :id="$id" :level="$level" :testid="$testid" flush {{ $attributes->class(['mh-onboarding']) }}>
    <p class="mh-onboarding__count" id="{{ $id }}Count" role="status" data-testid="{{ $testid }}Count">{{ (int) $done }} of {{ (int) $of }} done</p>
    <ul class="list-group list-group-flush">
        {{ $slot }}
    </ul>
</x-card>
