{{--
    The kit's group Pages and records (App\Enums\KitGroup::Pages), in the layout of the face $face names
    (App\Support\Admin\Face): a record's page in sections and a record that is its form, each drawn on a
    page of its own and linked here, a detail page's two columns, tabs, the way back from a record with
    stepping through its list, and the admin's home. Each part is an <x-kit.part>: its guide, its samples
    and where it stands. The sample tabs lead out of this page, so each is a page of its own.
--}}
@php
    $here = request()->url();
@endphp
<x-layouts.face :face="$face" :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.part part="recordLinkTitle" testid="recordPartsLink" tag="x-record-head" :pages="['People', 'Courses', 'Events', 'Payments', 'Store']" more>
        <x-slot:not>A thing with no page of its own: its form of five fields or fewer opens <x-kit.link part="modalTitle">in a modal</x-kit.link>. Nor a page that is not one record: <x-kit.link part="splitTitle">a detail page's two columns</x-kit.link>.</x-slot:not>
        <x-slot:how>The head holds the way back, the title with its status, a tab for each section and the acts, and stays in view. Each section is an <code>&lt;x-record-section&gt;</code>; the aside keeps status and summaries beside them. A record with no field of its own has no Save: its one main act stands in Save's place, and More holds the rest.</x-slot:how>
        <p class="mh-kit-part__line">The head of a record's page that is no form, with its status, its tabs with a word beside one, the page's one main act in Save's place and More, over two sections of cards shown one at a time and beside them the record's aside, drawn on a page of its own in the admin's layout.</p>
        <x-button :href="route('kit.record')">Record parts</x-button>
    </x-kit.part>

    <x-kit.part part="recordSavesTitle" testid="recordSavesLink" tag="x-record-section" :pages="['People', 'Profile', 'Events', 'Courses', 'Store']" more>
        <x-slot:not>A thing with no page of its own: <x-kit.link part="modalTitle">a form in a modal</x-kit.link>. Nor a second form on the page without a real reason, such as moving money or sending a message.</x-slot:not>
        <x-slot:how>The page is one form, open from the start. Save cannot be pressed until a field changes; then the head says Unsaved changes, Discard stands beside Save, and leaving asks first. Save sends only what changed, in as many calls as the record's operations ask.</x-slot:how>
        <p class="mh-kit-part__line">A record's page that is its form, with a Save for each way its change can be saved, drawn on a page of its own in the admin's layout.</p>
        <x-button :href="route('kit.record.saves')">Several Saves</x-button>
    </x-kit.part>

    <x-kit.part part="splitTitle" testid="split" tag="x-split" :pages="['Events', 'Classes', 'Reports']">
        <x-slot:not>A record's page in sections, whose aside stands beside them (<x-kit.link part="recordLinkTitle">a record's page</x-kit.link>). Nor a list (<x-kit.link part="tableTitle">a table</x-kit.link>).</x-slot:not>
        <x-slot:how>The summary comes first in the page, so it is read first and stands on top on a phone; from 80rem it stands at the right and stays in view. A side taller than the screen is not sticky, so its foot stays in reach.</x-slot:how>
        <x-split>
            <x-slot:side>
                <x-card title="Summary" id="sampleSummary" level="3">
                    <dl class="mb-0">
                        <dt>Standing</dt>
                        <dd><x-status tone="success">Current</x-status></dd>
                        <dt>Plan</dt>
                        <dd class="mb-0">First plan</dd>
                    </dl>
                </x-card>
            </x-slot:side>
            <x-card title="Contact details" id="sampleContact" level="3">
                <p class="mb-0">someone@example.org</p>
            </x-card>
            <x-card title="Memberships" id="sampleMemberships" :href="$here" level="3" class="mt-3">
                <p class="mb-0">First plan, paid through the end of the month.</p>
            </x-card>
        </x-split>
    </x-kit.part>

    <x-kit.part part="tabsTitle" testid="tabs" tag="x-tabs" :pages="['Webhooks', 'Payments', 'Jobs', 'Roles', 'Security']" more>
        <x-slot:not>The sections of one record: those are the tabs of <x-kit.link part="recordLinkTitle">the record's head</x-kit.link>. Nor the named views of one list: <x-kit.link part="chipsTitle">filters that are links</x-kit.link>.</x-slot:not>
        <x-slot:how>The strip links the sibling pages, the shown one marked, and <code>&lt;x-tab-panel&gt;</code> marks what a tab switches in place: the address changes and Back returns to the tab before. A tab that leads out of the set is a page of its own. On a phone the strip scrolls sideways.</x-slot:how>
        <x-tabs label="Sample pages" :tabs="['kit.components' => 'Frontend components', 'public.home' => 'Home', 'signIn.start' => 'Sign in']" current="kit.components" :pages="['kit.components', 'public.home', 'signIn.start']" />
        <x-tab-panel>
            <p class="mh-kit-part__line mb-0">These tabs lead out of this page, so each is a page of its own. <a href="{{ route('kit.tabs') }}" data-testid="tabsInPlaceLink">Tabs that switch in place</a> are on a page of their own.</p>
        </x-tab-panel>
    </x-kit.part>

    <x-kit.part part="steppingTitle" testid="steppingParts" tag="x-stepping" :pages="['People', 'Courses', 'Events', 'Payments', 'Invoices']" more>
        <x-slot:not>A page that is not a record's: its way back is <x-kit.link part="pageHeadTitle">its head's</x-kit.link>.</x-slot:not>
        <x-slot:how>It draws Back, Previous, Next and the place, as "12 of 143", from the list's address the row's link carried, so it works with script off. At either end the missing button is disabled; a page not opened from the list draws Back alone. The record's head draws it.</x-slot:how>
        <p class="mh-kit-part__line">Opened from a list, at its last record; and opened any other way, with Back alone.</p>
        <div class="mb-3" data-testid="sampleStepsFromList">
            <x-stepping :steps="new \App\Support\Admin\Lists\Steps($here, $here, 'Sample Person', null, null, '143 of 143', true)" />
        </div>
        <div data-testid="sampleStepsBackAlone">
            <x-stepping :steps="\App\Support\Admin\Lists\Steps::backAlone($here, 'the components')" />
        </div>
    </x-kit.part>

    <x-kit.part part="homeBandsTitle" testid="homeBands" tag="x-tiles" :pages="['Home']">
        <x-slot:not>Any other page: a handful of numbers elsewhere are <x-kit.link part="tilesTitle">figure tiles</x-kit.link>.</x-slot:not>
        <x-slot:how>The shortcuts are buttons to the pages used most. What needs attention and the numbers to watch are figure tiles, each a link to what it counts, with a second line where one helps, and what the numbers mean folds open under them.</x-slot:how>
        <div class="d-flex flex-wrap gap-2 mb-3" data-testid="sampleShortcuts">
            <x-button :href="$here" icon="search">Find a person</x-button>
            <x-button :href="$here" icon="calendar-event">Today's classes</x-button>
        </div>
        <h3 class="h3 mb-3">Needs Attention <span class="badge bg-warning-lt ms-1">2</span></h3>
        <x-tiles label="Sample things that need attention" class="mb-3">
            <x-tile :href="$here" label="Payments failed" figure="3" note="The oldest is from 6 days ago" attention testid="sampleNeed" />
            <x-tile label="A list this frontend cannot open" figure="1" note="From 2 hours ago" attention />
        </x-tiles>
        <x-tiles label="Sample numbers to watch">
            <x-tile :href="$here" label="Members in good standing" figure="412" note="6 more are in their grace period" testid="sampleNumber" />
            <x-tile :href="$here" label="Seats filled" figure="82%" note="41 of 50 seats this week" :progress="[41, 50]" testid="sampleProgress" />
        </x-tiles>
        <details class="mt-3">
            <summary>What these numbers mean</summary>
            <dl class="mt-2 mb-0"><dt>Members in good standing</dt><dd>People whose standing is good now.</dd></dl>
        </details>
    </x-kit.part>
</x-layouts.face>
