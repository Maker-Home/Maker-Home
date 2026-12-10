{{--
    The parts the component page shows, in whichever layout or shell draws it (kit/components.blade.php,
    kit/shell.blade.php): first the kit's own Bootstrap parts, then each part of the frontend's own kit
    (resources/views/components) in each of its states, with sample words. $refusal is a refusal of the
    type the API gives, $events a few lines of the calendar counted from $today, $busyTimes a time an area
    is taken by a private event, which the sample calendar's month and week draw, $items two sample items
    of the Store for the item tile, and $itemPicture the picture drawn for the first
    (App\Support\Kit\ComponentSamples).
--}}
@php
    $here = request()->url();
@endphp
<div class="row row-cards">
    <div class="col-12">
        <section class="card" aria-labelledby="buttonsTitle" data-testid="buttons">
            <div class="card-header"><h2 class="card-title" id="buttonsTitle">Buttons</h2></div>
            <div class="card-body">
                <div class="btn-list">
                    <x-button variant="primary" type="button">Save</x-button>
                    <x-button type="button">Cancel</x-button>
                    <x-button type="button">Approve</x-button>
                    <x-button type="button">Hold</x-button>
                    <x-button type="button">Details</x-button>
                    <x-button variant="danger" type="button">Remove</x-button>
                    <x-button type="button">Outline</x-button>
                    <x-button variant="primary" type="button" disabled>Not now</x-button>
                </div>
            </div>
        </section>
    </div>

    <div class="col-12">
        <section class="card" aria-labelledby="fieldWidthsTitle" data-testid="fieldWidths">
            <div class="card-header"><h2 class="card-title" id="fieldWidthsTitle">Field widths and a row of fields</h2></div>
            <div class="card-body">
                <x-field field="widthShort" id="sampleWidthShort" label="Short: a date" type="date" width="short" />
                <x-field field="widthMedium" id="sampleWidthMedium" label="Medium: a phone" type="tel" width="medium" />
                <x-field field="widthLong" id="sampleWidthLong" label="Long: an email address" type="email" width="long" hint="The hint wraps under the field at the form's width." />
                <x-field field="widthFull" id="sampleWidthFull" label="Full: a sentence" />
                <x-field-row testid="sampleFieldRow">
                    <x-field field="rowCity" id="sampleRowCity" label="City" width="medium" />
                    <x-field field="rowRegion" id="sampleRowRegion" label="State or region" width="short" />
                    <x-field field="rowPostalCode" id="sampleRowPostalCode" label="Postal code" width="short" />
                </x-field-row>
                <x-time-before form="sampleTimeBefore" :faults="new \App\Support\Admin\FormFaults()" field="sampleClosesBefore" label="A time before a start: two days" :hours="48" hint="An amount and a unit, sent as whole hours." testid="sampleTimeBefore" />
                <x-time-before form="sampleTimeBefore" :faults="new \App\Support\Admin\FormFaults()" field="sampleCancelBefore" label="A time before a start: five hours" :hours="5" testid="sampleTimeBeforeHours" />
            </div>
        </section>
    </div>

    <div class="col-12 col-lg-6">
        <section class="card" aria-labelledby="formTitle" data-testid="form">
            <div class="card-header"><h2 class="card-title" id="formTitle">Form fields</h2></div>
            <div class="card-body">
                <x-refusal :refusal="$refusal" />
                <form method="post" action="{{ route('signOut') }}" novalidate data-mh-sign-out>
                    @csrf
                    <x-field field="name" id="sampleName" label="Name" width="long" autocomplete="name" hint="As it should appear on the badge." />
                    <x-field field="email" id="sampleEmail" label="Email" type="email" width="long" value="someone@example" autocomplete="email" required :error="$refusal->fields['email'] ?? ''" />
                    <x-field field="plan" id="samplePlan" label="Plan" type="select" :options="['' => 'Choose a plan', 'first' => 'First plan', 'second' => 'Second plan']" />
                    <x-field field="note" id="sampleNote" label="Note" type="textarea" />
                    <x-field field="picture" id="samplePicture" label="Picture" type="file" :picture="\App\Enums\PictureField::ItemPicture" hint="A PNG, JPEG, GIF or WebP picture. Take a picture shows where the browser has a camera." testid="samplePicture" />
                    <x-choices class="mb-3" name="reach" id="sampleReach" label="How to be reached" stacked :hide-label="false" value="email" :choices="['email' => 'By email', 'text' => 'By text message']" />
                    <div class="mb-3">
                        <x-field field="agree" id="sampleAgree" label="Send me the newsletter" type="checkbox" />
                    </div>
                    <x-button variant="primary" type="button">Save</x-button>
                </form>
                <x-pills-field field="sampleCategoryIds" name="sampleCategoryIds" label="Categories" hint="A set chosen from many: a line of pills, each added through a search by name." :chosen="[['id' => 'sampleWoodworking', 'name' => 'Woodworking'], ['id' => 'sampleSewing', 'name' => 'Sewing']]" :search="route('admin.picks.categories')" add-label="+ Add a category" testid="samplePills" />
                <x-pills-field field="samplePlaces" name="samplePlaces" label="Places" :chosen="[]" :search="route('admin.picks.places')" add-label="+ Add" testid="sampleEmptyPills" />
            </div>
        </section>
    </div>

    <div class="col-12 col-lg-6">
        <section class="card" aria-labelledby="alertsTitle" data-testid="alerts">
            <div class="card-header"><h2 class="card-title" id="alertsTitle">Alerts and badges</h2></div>
            <div class="card-body">
                <x-alert tone="success">The membership was saved.</x-alert>
                <x-alert tone="info">The badge is ready to be picked up.</x-alert>
                <x-alert tone="warning">The payment is due in three days.</x-alert>
                <x-alert tone="danger">The card was declined.</x-alert>
                <div class="d-flex flex-wrap gap-2">
                    <x-status tone="success">Current</x-status>
                    <x-status tone="warning">Due</x-status>
                    <x-status tone="info">New</x-status>
                    <x-status tone="danger">Lapsed</x-status>
                </div>
            </div>
        </section>
    </div>

    <div class="col-12">
        <section id="sampleTable" data-mh-part class="card" aria-labelledby="tableTitle" data-testid="table">
            <div class="card-header"><h2 class="card-title" id="tableTitle">Table</h2></div>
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
    </div>

</div>

<section class="mh-kit-part" aria-labelledby="menusTitle" data-testid="menus">
    <h2 class="mh-kit-part__title" id="menusTitle">Menus, the switch and the account menu</h2>
    <p class="mh-kit-part__line">Each as a layout draws it in the header or down the side, shown here in place. A group is open where it holds the page shown. An entry greyed out cannot be opened.</p>
    <div class="mh-kit-samples">
        <div class="mh-kit-sample">
            <h3 class="mh-kit-sample__title">Down the side</h3>
            <x-menu variant="side" id="sampleSideMenu" label="Sample menu down the side">
                <x-menu.entry :href="$here" label="Home" />
                <x-menu.group label="People" open>
                    <x-menu.entry :href="$here" label="People" current />
                    <x-menu.entry :href="$here" label="Plans" />
                </x-menu.group>
                <x-menu.group label="Set up">
                    <x-menu.entry :href="$here" label="Roles" />
                </x-menu.group>
            </x-menu>
        </div>
        <div class="mh-kit-sample">
            <h3 class="mh-kit-sample__title">Along the top</h3>
            <x-menu variant="top" id="sampleTopMenu" label="Sample menu along the top">
                <x-menu.entry :href="$here" label="Home" />
                <x-menu.entry :href="$here" label="Classes and events" current />
                <x-menu.group label="Community">
                    <x-menu.entry :href="$here" label="Pages" />
                </x-menu.group>
            </x-menu>
            <h3 class="mh-kit-sample__title">Offline</h3>
            <x-menu variant="top" id="sampleOfflineMenu" label="Sample menu offline">
                <x-menu.entry label="Home" disabled />
                <x-menu.entry label="Classes and events" disabled />
            </x-menu>
        </div>
        <div class="mh-kit-sample">
            <h3 class="mh-kit-sample__title">The switch</h3>
            <div class="mh-kit-sample__row">
                <x-area-switch area="member" :member-href="$here" :admin-href="$here" testid="sampleSwitchMember" label="Sample switch on the member side" />
                <x-area-switch area="admin" :member-href="$here" :admin-href="$here" testid="sampleSwitchAdmin" label="Sample switch on the admin side" />
            </div>
            <h3 class="mh-kit-sample__title">The account menu</h3>
            <div class="mh-kit-sample__row">
                <x-account-menu name="Sample Person" email="someone@example.org" testid="sampleAccountMenu" open>
                    <x-menu.entry :href="$here" label="Profile" />
                </x-account-menu>
                <x-account-menu testid="sampleAccountMenuUnnamed" />
            </div>
        </div>
    </div>
</section>

<section class="mh-kit-part" aria-labelledby="dropdownTitle" data-testid="dropdowns">
    <h2 class="mh-kit-part__title" id="dropdownTitle">The dropdown button</h2>
    <p class="mh-kit-part__line">A button that opens a list under it. It opens with script off, and closes on Escape or a press outside it. A line the person may not use says why under its words.</p>
    <div class="mh-kit-samples">
        <div class="mh-kit-sample">
            <h3 class="mh-kit-sample__title">Open</h3>
            <x-dropdown label="More" small testid="sampleDropdown" open>
                <x-dropdown.header>This record</x-dropdown.header>
                <x-dropdown.item :href="$here" current testid="sampleDropdownCurrent">Open view</x-dropdown.item>
                <x-dropdown.item :href="$here" icon="calendar-event" testid="sampleDropdownLink">Duplicate</x-dropdown.item>
                <form method="get" action="{{ $here }}">
                    <x-dropdown.item name="sample" value="1" testid="sampleDropdownButton">Send again</x-dropdown.item>
                </form>
                <x-dropdown.item :when="false" testid="sampleDropdownDisabled">Merge</x-dropdown.item>
                <x-dropdown.divider />
                <x-confirm-action item id="sampleDropdownConfirm" testid="sampleDropdownConfirm" label="Delete" title="Delete this record?" confirm="Delete" :action="$here" :level="4" page>
                    <p class="mb-0">It is kept in the history and leaves its list.</p>
                </x-confirm-action>
            </x-dropdown>
        </div>
        <div class="mh-kit-sample">
            <h3 class="mh-kit-sample__title">Closed, at the end of its row</h3>
            <div class="mh-kit-sample__row">
                <x-dropdown label="More" small align="end" testid="sampleDropdownClosed">
                    <x-dropdown.item :href="$here">Duplicate</x-dropdown.item>
                </x-dropdown>
            </div>
        </div>
    </div>
</section>

<section class="mh-kit-part" aria-labelledby="gridTitle" data-testid="grid">
    <h2 class="mh-kit-part__title" id="gridTitle">Cards in columns</h2>
    <p class="mh-kit-part__line">One column on a phone, two at 1024 pixels, three at 1440, four at 1920 in the admin area.</p>
    <x-grid>
        <x-card title="Waiting for you" id="sampleCardTaskLists" :href="$here" more="All lists" level="3">
            <x-tiles label="Sample lists">
                <x-tile :href="$here" label="System faults" figure="18" attention />
                <x-tile :href="$here" label="Security events" figure="3" attention />
                <x-tile :href="$here" label="Gone quiet" figure="0" />
            </x-tiles>
        </x-card>
        <x-card title="Failed jobs" id="sampleCardJobs" :href="$here" level="3">
            <x-empty>No job has failed.</x-empty>
        </x-card>
        <x-card title="Find a person" id="sampleCardFind" level="3">
            <form method="get" action="{{ $here }}" aria-label="Sample search">
                <x-field field="search" id="sampleSearch" label="Name or email address" type="search" width="long" placeholder="Name or email address" hide-label>
                    <x-slot:suffix><x-button variant="primary">Find</x-button></x-slot:suffix>
                </x-field>
            </form>
        </x-card>
        <x-card title="The last import" id="sampleCardImport" :href="$here" more="See the run" level="3">
            <p class="mb-0">Finished. Two records could not be placed.</p>
        </x-card>
    </x-grid>
</section>

<section class="mh-kit-part" aria-labelledby="tilesTitle" data-testid="tiles">
    <h2 class="mh-kit-part__title" id="tilesTitle">Figure tiles</h2>
    <x-tiles label="Sample figures">
        <x-tile :href="$here" label="Pending" figure="4" testid="sampleTile" />
        <x-tile :href="$here" label="In grace" figure="2" attention />
        <x-tile :href="$here" label="Lapsed" figure="11" />
        <x-tile :href="$here" label="Current" figure="128" />
    </x-tiles>
</section>

<section class="mh-kit-part" aria-labelledby="itemTilesTitle" data-testid="itemTiles">
    <h2 class="mh-kit-part__title" id="itemTilesTitle">Item tiles</h2>
    <p class="mh-kit-part__line">The Store's items as a shop shows them: with a picture, and without one.</p>
    <x-grid class="mh-shop__grid">
        @foreach ($items as $item)
            <x-item-tile :item="$item" :href="$here" :picture-address="$itemPicture" :testid="'sampleItemTile'.$loop->iteration" />
        @endforeach
    </x-grid>
</section>

<section class="mh-kit-part" aria-labelledby="galleryTitle" data-testid="gallery">
    <h2 class="mh-kit-part__title" id="galleryTitle">A gallery of pictures</h2>
    <p class="mh-kit-part__line">Pictures at one height in a row that wraps, each opening large in the modal, and as a page of its own with script off; or a picture alone with what stands under it.</p>
    <x-gallery label="Sample pictures" testid="sampleGallery">
        @foreach ([1, 2, 3, 4] as $place)
            <x-gallery.picture :picture="$items[0]->pictures[0]" :href="route('kit.modal')" :alt="'Sample picture '.$place" :src="$itemPicture" />
        @endforeach
        <x-gallery.picture :picture="$items[0]->pictures[0]" alt="Sample picture 5" :src="$itemPicture"><span class="small text-secondary">With what stands under it, and no link</span></x-gallery.picture>
    </x-gallery>
</section>

<section class="mh-kit-part" aria-labelledby="homeBandsTitle" data-testid="homeBands">
    <h2 class="mh-kit-part__title" id="homeBandsTitle">The admin's home: shortcuts, what needs attention, numbers</h2>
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
</section>

<section class="mh-kit-part" aria-labelledby="splitTitle" data-testid="split">
    <h2 class="mh-kit-part__title" id="splitTitle">A detail page's two columns</h2>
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
</section>

<section class="mh-kit-part" aria-labelledby="emptyTitle" data-testid="emptyStates">
    <h2 class="mh-kit-part__title" id="emptyTitle">When there is nothing</h2>
    <div class="mh-grid">
        <x-empty testid="sampleEmpty">Nobody is over a limit now.</x-empty>
        <x-empty icon="calendar-event" testid="sampleEmptyWithAction">
            No results.
            <x-slot:action><x-button :href="$here">Show everything</x-button></x-slot:action>
        </x-empty>
    </div>
</section>

<section class="mh-kit-part" aria-labelledby="tabsTitle" data-testid="tabs">
    <h2 class="mh-kit-part__title" id="tabsTitle">Tabs</h2>
    <x-tabs label="Sample pages" :tabs="['kit.components' => 'Components', 'public.home' => 'Home', 'signIn.start' => 'Sign in']" current="kit.components" :pages="['kit.components', 'public.home', 'signIn.start']" />
    <x-tab-panel>
        <p class="mh-kit-part__line mb-0">These tabs lead out of this page, so each is a page of its own. <a href="{{ route('kit.tabs') }}" data-testid="tabsInPlaceLink">Tabs that switch in place</a> are on a page of their own.</p>
    </x-tab-panel>
</section>

<section class="mh-kit-part" aria-labelledby="areaTabsTitle" data-testid="areaTabs">
    <h2 class="mh-kit-part__title" id="areaTabsTitle">Tabs between the lists of one area</h2>
    <p class="mh-kit-part__line">Each tab is a separate list, a page of its own, and one that needs attention says so. A record's page has no tabs: it stands in sections.</p>
    <x-tabs label="Sample area" :tabs="['admin.instructorPay.index' => 'Waiting', 'admin.instructorPay.approved' => 'Approved', 'admin.instructorPay.paid' => 'Paid']" :flags="['admin.instructorPay.index' => 'Overdue']" current="admin.instructorPay.index" :pages="['admin.instructorPay.index', 'admin.instructorPay.approved', 'admin.instructorPay.paid']" />
</section>

<section class="mh-kit-part" aria-labelledby="steppingTitle" data-testid="steppingParts">
    <h2 class="mh-kit-part__title" id="steppingTitle">The way back from a record, and stepping through its list</h2>
    <p class="mh-kit-part__line">Opened from a list, at its last record; and opened any other way, with Back alone.</p>
    <div class="mb-3" data-testid="sampleStepsFromList">
        <x-stepping :steps="new \App\Support\Admin\Lists\Steps($here, $here, 'Sample Person', null, null, '143 of 143', true)" />
    </div>
    <div data-testid="sampleStepsBackAlone">
        <x-stepping :steps="\App\Support\Admin\Lists\Steps::backAlone($here, 'the components')" />
    </div>
</section>

<section class="mh-kit-part" aria-labelledby="noPermissionTitle" data-testid="noPermission">
    <h2 class="mh-kit-part__title" id="noPermissionTitle">No permission</h2>
    <p class="mh-kit-part__line">A control the person lacks the permission for is drawn disabled and says so, and is never left out.</p>
    <div class="d-flex flex-wrap gap-2 mb-3">
        <x-permitted-action :when="true" label="Close" testid="samplePermitted"><x-button variant="primary" :href="$here" testid="samplePermitted">Close</x-button></x-permitted-action>
        <x-permitted-action :when="false" label="Close" testid="sampleNotPermitted"><x-button variant="primary" :href="$here">Close</x-button></x-permitted-action>
        <x-permitted-action :when="false" label="Remove" testid="sampleNotPermittedSmall" small><x-button small :href="$here">Remove</x-button></x-permitted-action>
    </div>
    <x-menu variant="side" id="sampleNoPermissionMenu" label="Sample menu with an entry the person may not open">
        <x-menu.entry :href="$here" label="People" current />
        <x-menu.entry :href="$here" label="Audit trail" no-permission />
    </x-menu>
    <x-tabs label="Sample pages with one the person may not open" class="my-3" :tabs="['admin.classDemand.index' => 'Demand', 'admin.classDemand.offers' => 'Offers']" current="admin.classDemand.index" :pages="['admin.classDemand.index', 'admin.classDemand.offers']"
            :disabled="\App\Support\Kit\NoPermission::tabs(['admin.classDemand.index' => 'listCourses', 'admin.classDemand.offers' => 'listTeachingOffers'], static fn (string $operation): bool => $operation === 'listCourses')" />
    <x-field form="sampleNoPermissionField" :faults="new \App\Support\Admin\FormFaults()" field="name" label="Name" width="long" value="Sample Person" hint="As it should appear on the badge." no-permission />
    <form method="post" action="{{ $here }}" data-testid="sampleNoPermissionForm" data-mh-page>
        @csrf
        <fieldset disabled>
            <x-field field="note" id="sampleNoPermissionNote" label="Note" value="Bring safety glasses." />
            <x-permitted-action :when="false" label="Save" testid="sampleNoPermissionSave"><x-button variant="primary">Save</x-button></x-permitted-action>
        </fieldset>
    </form>
</section>

<section class="mh-kit-part" aria-labelledby="stackingTitle" data-testid="stackingTable">
    <h2 class="mh-kit-part__title" id="stackingTitle">A table that stacks on a phone</h2>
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
</section>

<section class="mh-kit-part" aria-labelledby="scrollingTitle" data-testid="scrollingTable">
    <h2 class="mh-kit-part__title" id="scrollingTitle">A table that scrolls in its own box</h2>
    <div class="card">
        <x-table label="Sample roles against areas" :headings="['Role', 'Room one', 'Room two', 'Room three', 'Room four', 'Room five', 'Room six', 'Room seven']" scroll>
            <tr><th scope="row">Employee</th><td>Opens</td><td>Opens</td><td>No</td><td>No</td><td>Opens</td><td>No</td><td>No</td></tr>
            <tr><th scope="row">Instructor</th><td>Opens</td><td>Opens</td><td>Opens</td><td>Opens</td><td>No</td><td>Opens</td><td>No</td></tr>
        </x-table>
    </div>
</section>

<section class="mh-kit-part" aria-labelledby="chipsTitle" data-testid="chips">
    <h2 class="mh-kit-part__title" id="chipsTitle">Filters that are links</h2>
    <x-chips id="kitChips" data-mh-part label="Sample filters" target="kitChips" :chips="[
        ['label' => 'Everything', 'href' => $here, 'current' => false],
        ['label' => 'Classes', 'href' => $here, 'current' => true],
        ['label' => 'Free', 'href' => $here, 'current' => false],
    ]" />
</section>

<section class="mh-kit-part" aria-labelledby="calendarsTitle" data-testid="calendars">
    <h2 class="mh-kit-part__title" id="calendarsTitle">The calendar</h2>
    <p class="mh-kit-part__line">With sample events, and as every page draws it until events can be read: empty, and with a filter on that nothing matches.</p>
    <x-calendar :events="$events" :busy-times="$busyTimes" :today="$today" id="sampleCalendar" title="Sample calendar" testid="sampleCalendar" views>
        <x-card title="Members pay less" id="sampleMembersCard" level="3">
            <p class="text-secondary">Members take most classes at a lower price.</p>
            <x-button :href="$here">Sign in</x-button>
        </x-card>
    </x-calendar>
    <x-calendar :today="$today" :query="new \App\Support\Calendar\CalendarQuery()" id="emptyCalendar" title="An empty calendar" testid="emptyCalendar" class="mt-4" />
    <x-calendar :today="$today" :query="new \App\Support\Calendar\CalendarQuery(show: [\App\Enums\CalendarShow::Classes])" id="filteredCalendar" title="A calendar filtered to nothing" testid="filteredCalendar" class="mt-4" />
</section>

@include('kit.modalParts')

@include('kit.registerParts')

@include('kit.sketchParts')

<section class="mh-kit-part" aria-labelledby="rosterLinkTitle" data-testid="rosterPartsLink">
    <h2 class="mh-kit-part__title" id="rosterLinkTitle">The roster</h2>
    <p class="mh-kit-part__line">The scan panel and the roster's row, drawn on a page of their own in the member's layout.</p>
    <x-button :href="route('kit.roster')">Roster parts</x-button>
</section>

<section class="mh-kit-part" aria-labelledby="recordLinkTitle" data-testid="recordPartsLink">
    <h2 class="mh-kit-part__title" id="recordLinkTitle">A record's page in sections</h2>
    <p class="mh-kit-part__line">The head of a record's page that is no form, with its status, its tabs with a word beside one, the page's one main act in Save's place and More, over two sections of cards shown one at a time and beside them the record's aside, drawn on a page of its own in the admin's layout.</p>
    <x-button :href="route('kit.record')">Record parts</x-button>
</section>

<section class="mh-kit-part" aria-labelledby="permissionsLinkTitle" data-testid="permissionPartsLink">
    <h2 class="mh-kit-part__title" id="permissionsLinkTitle">The permissions</h2>
    <p class="mh-kit-part__line">The permissions as a role's form, the list of permissions, a person's holding, a key's page and a certification's form draw them, on a page of its own in the admin's layout.</p>
    <x-button :href="route('kit.permissions')">Permission parts</x-button>
</section>

<section class="mh-kit-part" aria-labelledby="comboboxLinkTitle" data-testid="comboboxPartsLink">
    <h2 class="mh-kit-part__title" id="comboboxLinkTitle">The combobox</h2>
    <p class="mh-kit-part__line">A search that offers rows to pick from as a person types, live over a sample roll and in each of its states, drawn on a page of its own in the admin's layout.</p>
    <x-button :href="route('kit.combobox')">Combobox parts</x-button>
</section>

<section class="mh-kit-part" aria-labelledby="inPlaceLinkTitle" data-testid="inPlacePartsLink">
    <h2 class="mh-kit-part__title" id="inPlaceLinkTitle">Acting in place</h2>
    <p class="mh-kit-part__line">Each pattern of a press that acts in place, drawn on a page of its own in the member's layout: a long list, a modal that redraws a card, a sheet with steps, a confirm, a list with its bar and pages, a refusal beside its press and an answer that does not arrive.</p>
    <x-button :href="route('kit.inPlace')">In-place parts</x-button>
</section>

<section class="mh-kit-part" aria-labelledby="onboardingLinkTitle" data-testid="onboardingPartsLink">
    <h2 class="mh-kit-part__title" id="onboardingLinkTitle">Onboarding</h2>
    <p class="mh-kit-part__line">The list of onboarding's steps, with a step in each state, drawn on a page of its own in the member's layout.</p>
    <x-button :href="route('kit.onboarding')">Onboarding parts</x-button>
</section>

<section class="mh-kit-part" aria-labelledby="tourLinkTitle" data-testid="tourPartsLink">
    <h2 class="mh-kit-part__title" id="tourLinkTitle">The guided tour</h2>
    <p class="mh-kit-part__line">A sample tour over the sample form, drawn on a page of its own in the member's layout, and the notice that offers it here.</p>
    <x-tour.offer :tour="\App\Http\Controllers\Kit\ShowTourParts::tour()" :href="route('kit.tour')">First time here? Take the tour of the sample form.</x-tour.offer>
    <x-button :href="route('kit.tour')">Tour parts</x-button>
</section>
