{{--
    The kit's group Lists (App\Enums\KitGroup::Lists), in the layout of the face $face names
    (App\Support\Admin\Face): a table with its pages, a table that stacks on a phone, one that scrolls in
    its own box, filters that are links, tabs between the lists of one area, a list's bar over a sample
    list with its pages ($bar, App\Support\Admin\Lists\ListBar, from App\Support\Kit\ComponentSamples), and
    what a list says when there is nothing. Each part is an <x-kit.part>: its guide, its samples and where
    it stands. Every link and form of the samples leads back to this page.
--}}
@php
    $here = request()->url();
@endphp
<x-layouts.face :face="$face" :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.part part="tableTitle" testid="table" tag="x-table" :pages="['People', 'Payments', 'Billing', 'Events', 'Roles']" more>
        <x-slot:not>Four or fewer alike things with a picture each: <x-kit.link part="itemTilesTitle">item tiles</x-kit.link>. A handful of numbers: <x-kit.link part="tilesTitle">figure tiles</x-kit.link>.</x-slot:not>
        <x-slot:how>It takes the columns' headings and writes each cell's, so a phone can stack it. The last column may hold the row's actions. A list's pages are <code>&lt;x-admin.pager&gt;</code>, under the table in its card.</x-slot:how>
        <section id="sampleTable" data-mh-part class="card" aria-label="A sample table">
            <x-table label="The rows" :headings="['Name', 'Plan', 'Standing', 'Paid through']">
                <tr>
                    <td>Sample Person</td>
                    <td>First plan</td>
                    <td><x-status tone="success">Current</x-status></td>
                    <td>The end of the month</td>
                </tr>
                <tr>
                    <td>Another Sample</td>
                    <td>Second plan</td>
                    <td><x-status tone="danger">Lapsed</x-status></td>
                    <td>Last month</td>
                </tr>
            </x-table>
            <x-admin.pager :next="$here" target="sampleTable" footer />
        </section>
    </x-kit.part>

    <x-kit.part part="stackingTitle" testid="stackingTable" tag="x-table" :pages="['People', 'Payments', 'Billing', 'Events', 'Roles']" more>
        <x-slot:not>A wide report whose columns cannot be dropped: <x-kit.link part="scrollingTitle">the table that scrolls</x-kit.link>.</x-slot:not>
        <x-slot:how>Under 62rem each row is a block, its first cell the title and each other cell a line "heading: value"; a cell marked <code>data-minor</code> is left out, and the actions come last. Between a phone and a wide screen it shrinks to fit, and leaves nothing out.</x-slot:how>
        <div class="card">
            <x-table label="Sample people" :headings="['Name', 'Plan', 'Standing', 'Paid through', 'Note', 'Actions']" actions>
                <tr>
                    <td>Sample Person</td>
                    <td>First plan</td>
                    <td><x-status tone="success">Current</x-status></td>
                    <td>The end of the month</td>
                    <td data-minor>Prefers to be reached by email, in the evening, and not on a weekend.</td>
                    <td><x-button small :href="$here">Open</x-button></td>
                </tr>
                <tr>
                    <td>Another Sample</td>
                    <td>Second plan</td>
                    <td><x-status tone="danger">Lapsed</x-status></td>
                    <td>Last month</td>
                    <td data-minor></td>
                    <td><x-button small :href="$here">Open</x-button></td>
                </tr>
            </x-table>
        </div>
    </x-kit.part>

    <x-kit.part part="scrollingTitle" testid="scrollingTable" tag="x-table scroll" :pages="['Roles', 'Audit trail']">
        <x-slot:not>A table that can stack: <x-kit.link part="stackingTitle">every other table</x-kit.link>.</x-slot:not>
        <x-slot:how>The table scrolls sideways inside its own box, which the keyboard reaches; the page itself never scrolls sideways.</x-slot:how>
        <div class="card">
            <x-table label="Sample roles against areas" :headings="['Role', 'Room one', 'Room two', 'Room three', 'Room four', 'Room five', 'Room six', 'Room seven']" scroll>
                <tr><th scope="row">Employee</th><td>Opens</td><td>Opens</td><td>No</td><td>No</td><td>Opens</td><td>No</td><td>No</td></tr>
                <tr><th scope="row">Instructor</th><td>Opens</td><td>Opens</td><td>Opens</td><td>Opens</td><td>No</td><td>Opens</td><td>No</td></tr>
            </x-table>
        </div>
    </x-kit.part>

    <x-kit.part part="chipsTitle" testid="chips" tag="x-chips" :pages="['Plugins', 'Classes', 'People', 'Events', 'Limits and blocks']" more>
        <x-slot:not>A free search, or filters a person sets and applies: <x-kit.link part="listBarTitle">the list bar</x-kit.link>.</x-slot:not>
        <x-slot:how>Each chip is a link that adds or drops one word of the address, the chosen ones filled, and draws its target again in place. On a phone the row scrolls sideways, or, kept to one line, puts the rest behind More.</x-slot:how>
        <x-chips id="kitChips" data-mh-part label="Sample filters" target="kitChips" :chips="[
            ['label' => 'Everything', 'href' => $here, 'current' => false],
            ['label' => 'Classes', 'href' => $here, 'current' => true],
            ['label' => 'Free', 'href' => $here, 'current' => false],
        ]" />
    </x-kit.part>

    <x-kit.part part="areaTabsTitle" testid="areaTabs" tag="x-tabs" :pages="['Instructor pay', 'Class demand', 'Payments', 'Billing', 'Reimbursements']" more>
        <x-slot:not>Sibling pages that are not lists: <x-kit.link part="tabsTitle">tabs</x-kit.link>. Nor the sections of one record: <x-kit.link part="recordLinkTitle">a record's page</x-kit.link>.</x-slot:not>
        <x-slot:how>The same strip of tabs as an area's pages: each tab is a list of its own, and a word beside a tab flags the list that needs attention.</x-slot:how>
        <x-tabs label="Sample area" :tabs="['admin.instructorPay.index' => 'Waiting', 'admin.instructorPay.approved' => 'Approved', 'admin.instructorPay.paid' => 'Paid']" :flags="['admin.instructorPay.index' => 'Overdue']" current="admin.instructorPay.index" :pages="['admin.instructorPay.index', 'admin.instructorPay.approved', 'admin.instructorPay.paid']" />
        <x-tab-panel>
            <p class="mh-kit-part__line mb-0">These tabs lead out of this page to the lists of a sample area, so each is a page of its own.</p>
        </x-tab-panel>
    </x-kit.part>

    <x-kit.part part="listBarTitle" testid="listBarPart" :tag="['x-list-bar', 'x-admin.pager']" :pages="['Billing', 'Class demand', 'Violations', 'Payments', 'Store']" more>
        <x-slot:not>A handful of named views: <x-kit.link part="chipsTitle">filters that are links</x-kit.link>.</x-slot:not>
        <x-slot:how>It draws the search, a pill for each filter, Apply and Sort after it, from what the list declares. Nothing is sent until Apply. Apply and the pages draw the list again in place, and the address follows. Its guided tour starts the first time a person opens a list with the bar.</x-slot:how>
        <x-list-bar :bar="$bar" label="Sample people" class="mb-3" />
        <x-list-bar.results>
            <div class="card">
                <x-table label="Sample people" :headings="['Name', 'Standing']">
                    <tr><td>Sample Person</td><td><x-status tone="success">Current</x-status></td></tr>
                    <tr><td>Another Sample</td><td><x-status tone="danger">Lapsed</x-status></td></tr>
                </x-table>
                <x-admin.pager :next="$here" label="Pages of the sample list" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer />
            </div>
        </x-list-bar.results>
    </x-kit.part>

    <x-kit.part part="emptyTitle" testid="emptyStates" tag="x-empty" :pages="['People', 'Billing', 'Payments', 'Roles', 'Violations']" more>
        <x-slot:not>A list or a card that could not be read: it says it cannot be shown, never that nothing is there.</x-slot:not>
        <x-slot:how>One sentence, and in <code>action</code> the one thing to do, as Show everything after a search that matched nothing. Inside a card it has no frame of its own.</x-slot:how>
        <div class="mh-grid">
            <x-empty testid="sampleEmpty">Nobody is over a limit now.</x-empty>
            <x-empty icon="calendar-event" testid="sampleEmptyWithAction">
                No results.
                <x-slot:action><x-button :href="$here">Show everything</x-button></x-slot:action>
            </x-empty>
        </div>
    </x-kit.part>
</x-layouts.face>
