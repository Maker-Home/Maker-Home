{{--
    The kit's strip of tabs that switch in place (App\Http\Controllers\Kit\ShowTabParts), in the member's
    layout: the same head on every tab, the strip (<x-tabs>), and the region its tabs switch
    (<x-tab-panel>). Overview says what a press on a tab does; Reading, flagged, holds a part that reads
    itself again while its tab is shown ($readAt); a tab the person may not open is drawn disabled with the
    kit's sentence; Components leads out of the strip, to the component page ($components), and so is a
    page. $reading says which tab is shown.
--}}
@php($kit = \App\Http\Controllers\Kit\ShowTabParts::class)
<x-layouts.portal :title="$reading ? 'Reading' : 'Tabs'" width="reading">
    <x-page-header title="Tabs" :back="$components" back-label="Components">
        Each tab switches in place: the strip and what is under it are drawn again from the tab's page, the address changes, and Back returns to the tab before.
    </x-page-header>
    <x-tabs label="Sample tabs" :tabs="[$kit::OVERVIEW => 'Overview', $kit::READING => 'Reading', 'kit.inPlace' => 'Locked', 'kit.components' => 'Components']"
            :flags="[$kit::READING => 'Overdue']" :disabled="['kit.inPlace' => \App\Support\Kit\NoPermission::WORDS]" :pages="['kit.components']" data-testid="sampleTabs" />

    <x-tab-panel>
        @if ($reading)
            <section class="mh-kit-part" aria-labelledby="tabsReadingTitle" data-testid="tabsReading">
                <h2 class="mh-kit-part__title" id="tabsReadingTitle">A part that reads itself again</h2>
                <p class="mh-kit-part__line">This part is read again every {{ $kit::READ_AGAIN_SECONDS }} seconds while its tab is shown, and stops when another tab is.</p>
                <div id="tabsClock" data-mh-part data-mh-read-again="{{ $kit::READ_AGAIN_SECONDS }}" data-testid="tabsClock">
                    <p class="mb-0">Read at <span data-testid="tabsReadAt">{{ $readAt }}</span></p>
                </div>
            </section>
        @else
            <section class="mh-kit-part" aria-labelledby="tabsOverviewTitle" data-testid="tabsOverview">
                <h2 class="mh-kit-part__title" id="tabsOverviewTitle">Overview</h2>
                <p class="mh-kit-part__line mb-0">A tab's page is read and drawn under the strip, the strip marks the tab shown, and the head above it stays as it is. With script off each tab is a page.</p>
            </section>
        @endif
    </x-tab-panel>
</x-layouts.portal>
