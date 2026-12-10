{{--
    The kit's group Lists (App\Enums\KitGroup::Lists), in the layout of the face $face names
    (App\Support\Admin\Face): a table with its pages, stacking on a phone and scrolling in its own box,
    the list's bar over a sample list with its pages ($bar, App\Support\Admin\Lists\ListBar), chips, tabs
    between the lists of one area, what a list says when there is nothing, the search box, its link and
    one of its lines ($searchLine), a person, a moment ($today), and the cells of a key's and a token's
    rows, which need a live answer. Every sample is from App\Support\Kit\ComponentSamples, and every link
    and form of the samples leads back to this page. Each component is an <x-kit.part>.
--}}
@php
    $here = request()->url();
@endphp
<x-layouts.face :face="$face" :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.part tag="table" :usage="['headings' => 'the columns\' headings', 'label' => 'its name for a screen reader', 'actions' => 'the last column holds the row\'s acts', 'scroll' => 'scrolls in its own box', 'wide' => 'scrolls where wider than its card', 'card' => 'false: no frame of its own', 'caption' => 'its caption', 'data-minor' => 'a cell a phone leaves out']" :pages="['Money', 'Events', 'People', 'Roles', 'Documents']" more>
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
        <div data-testid="stackingTable">
        <h3 class="mh-kit-sample__title mt-3">Stacked on a phone, a minor cell left out</h3>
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
        </div>
        <div data-testid="scrollingTable">
        <h3 class="mh-kit-sample__title mt-3">Scrolling in its own box</h3>
        <div class="card">
            <x-table label="Sample roles against areas" :headings="['Role', 'Room one', 'Room two', 'Room three', 'Room four', 'Room five', 'Room six', 'Room seven']" scroll>
                <tr><th scope="row">Employee</th><td>Opens</td><td>Opens</td><td>No</td><td>No</td><td>Opens</td><td>No</td><td>No</td></tr>
                <tr><th scope="row">Instructor</th><td>Opens</td><td>Opens</td><td>Opens</td><td>Opens</td><td>No</td><td>Opens</td><td>No</td></tr>
            </x-table>
        </div>
        </div>
    </x-kit.part>

    <x-kit.part tag="list-bar" testid="listBarPart" :usage="['bar' => 'what the list declares', 'label' => 'the list\'s name', 'target' => 'the parts it redraws', 'x-list-bar.results' => 'the rows, the refusal and the pager under it', 'x-list-bar.pill' => 'one filter', 'x-list-bar.choices' => 'a filter\'s fields']" :pages="['Money', 'Class demand', 'Violations', 'Store', 'People']" more>
        <x-chips id="kitChips" data-mh-part label="Sample filters" target="kitChips" :chips="[
            ['label' => 'Everything', 'href' => $here, 'current' => false],
            ['label' => 'Classes', 'href' => $here, 'current' => true],
            ['label' => 'Free', 'href' => $here, 'current' => false],
        ]" />
    </x-kit.part>

    <x-kit.part tag="admin.pager" :usage="['list' => 'the list\'s answer, for the total', 'next' => 'the next page\'s address', 'previous' => 'the page before\'s', 'first' => 'the first page\'s', 'cursor' => 'the next cursor', 'name' => 'the cursor\'s field', 'filters' => 'the fields it keeps', 'footer' => 'in a card\'s footer', 'target' => 'the parts it redraws', 'total' => 'the total\'s words']" :pages="['Money', 'People', 'Events', 'Class demand', 'Roles']" more>
        <p class="mh-kit-part__line mb-0">Under the tables above.</p>
    </x-kit.part>

    <x-kit.part tag="chips" :usage="['label' => 'its name for a screen reader', 'chips' => 'each label, address and chosen', 'target' => 'the parts a chip redraws', 'oneRow' => 'one line, the rest behind More']" :pages="['Plugins', 'Classes', 'Events', 'People', 'Teaching']" more>
        <x-chips id="kitChips" data-mh-part label="Sample filters" target="kitChips" :chips="[
            ['label' => 'Everything', 'href' => $here, 'current' => false],
            ['label' => 'Classes', 'href' => $here, 'current' => true],
            ['label' => 'Free', 'href' => $here, 'current' => false],
        ]" />
        <div data-testid="areaTabs">
        <h3 class="mh-kit-sample__title mt-3">Tabs between the lists of one area</h3>
        <x-tabs label="Sample area" :tabs="['admin.instructorPay.index' => 'Waiting', 'admin.instructorPay.approved' => 'Approved', 'admin.instructorPay.paid' => 'Paid']" :flags="['admin.instructorPay.index' => 'Overdue']" current="admin.instructorPay.index" :pages="['admin.instructorPay.index', 'admin.instructorPay.approved', 'admin.instructorPay.paid']" />
        <x-tab-panel>
            <p class="mh-kit-part__line mb-0">These tabs lead out of this page to the lists of a sample area, so each is a page of its own.</p>
        </x-tab-panel>
        </div>
    </x-kit.part>

    <x-kit.part tag="empty" testid="emptyStates" :usage="['slot' => 'one sentence', 'action' => 'the one thing to do', 'icon' => 'an icon', 'testid' => 'its test id']" :pages="['Money', 'People', 'Events', 'Roles', 'Store']" more>
        <div class="mh-grid">
            <x-empty testid="sampleEmpty">Nobody is over a limit now.</x-empty>
            <x-empty icon="calendar-event" testid="sampleEmptyWithAction">
                No results.
                <x-slot:action><x-button :href="$here">Show everything</x-button></x-slot:action>
            </x-empty>
        </div>
    </x-kit.part>

    <x-kit.part tag="search-box" :usage="['action' => 'the area\'s results page']" :pages="['Every admin and member page']">
        <div class="mh-kit-sample"><x-search-box :action="route('kit.combobox')" /></div>
    </x-kit.part>

    <x-kit.part tag="search-link" :usage="['action' => 'the area\'s results page']" :pages="['Every admin and member page, on a phone']">
        <x-search-link :action="$here" />
    </x-kit.part>

    <x-kit.part tag="search.line" :usage="['line' => 'the result', 'group' => 'its group', 'area' => 'admin or member', 'from' => 'its group\'s page', 'at' => 'its place there']" :pages="['Search']">
        <div class="list-group"><x-search.line :line="$searchLine" :group="\App\ApiClient\SearchGroup::People" :area="\App\Enums\SearchArea::Member" /></div>
    </x-kit.part>

    <x-kit.part tag="person-link" :usage="['person' => 'the mention the API gives', 'id' => 'their id', 'name' => 'their name', 'photoUrl' => 'their picture', 'size' => 'sm or md', 'plain' => 'the name alone', 'href' => 'where it leads, or false', 'words' => 'the words typed, marked']" :pages="['Money', 'People', 'Reimbursements', 'Class demand', 'Roles']" more>
        <p class="d-flex flex-wrap gap-3 mb-0">
            <x-person-link id="samplePerson" name="Sample Person" :href="$here" />
            <x-person-link id="samplePerson" name="Sample Person" size="md" :href="false" />
        </p>
    </x-kit.part>

    <x-kit.part tag="moment" :usage="['at' => 'the moment', 'day' => 'its day alone']" :pages="['Money', 'People', 'Events', 'Hooks', 'Store']" more>
        <p class="mb-0"><x-moment :at="$today" /> · <x-moment :at="$today" day /> · <x-moment /></p>
    </x-kit.part>

    <x-kit.part tag="admin.key-state" :usage="['key' => 'the key as read', 'since' => 'when it was revoked']" :pages="['Keys', 'Roles']">
        <p class="mh-kit-part__line mb-0">It is drawn from a key the server answers: open one under API keys.</p>
    </x-kit.part>

    <x-kit.part tag="admin.key-client" :usage="['key' => 'the key as read', 'name' => 'the client\'s name', 'none' => 'words for no client']" :pages="['Keys']">
        <p class="mh-kit-part__line mb-0">It is drawn from a key the server answers: open one under API keys.</p>
    </x-kit.part>

    <x-kit.part tag="admin.personal-token-cells" :usage="['token' => 'the token as read', 'words' => 'the choices\' words']" :pages="['Keys', 'People']">
        <p class="mh-kit-part__line mb-0">It is drawn from a token the server answers: open Personal access tokens.</p>
    </x-kit.part>
</x-layouts.face>
