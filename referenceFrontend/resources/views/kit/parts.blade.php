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
                    <button type="button" class="btn btn-primary">Save</button>
                    <button type="button" class="btn btn-secondary">Cancel</button>
                    <button type="button" class="btn btn-success">Approve</button>
                    <button type="button" class="btn btn-warning">Hold</button>
                    <button type="button" class="btn btn-info">Details</button>
                    <button type="button" class="btn btn-danger">Remove</button>
                    <button type="button" class="btn btn-outline-primary">Outline</button>
                    <button type="button" class="btn btn-primary" disabled>Not now</button>
                </div>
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
                    <div class="mb-3">
                        <label class="form-label" for="sampleName">Name</label>
                        <input type="text" class="form-control" id="sampleName" name="name" autocomplete="name" aria-describedby="sampleNameHelp">
                        <div class="form-hint" id="sampleNameHelp">As it should appear on the badge.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label required" for="sampleEmail">Email</label>
                        <input type="email" @class(['form-control', 'is-invalid' => $refusal->concerns('email')]) id="sampleEmail" name="email" value="someone@example" autocomplete="email" required aria-invalid="true" aria-describedby="sampleEmailError">
                        <div class="invalid-feedback" id="sampleEmailError">{{ $refusal->fields['email'] ?? '' }}</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="samplePlan">Plan</label>
                        <select class="form-select" id="samplePlan" name="plan">
                            <option value="">Choose a plan</option>
                            <option value="first">First plan</option>
                            <option value="second">Second plan</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="sampleNote">Note</label>
                        <textarea class="form-control" id="sampleNote" name="note" rows="3"></textarea>
                    </div>
                    <fieldset class="mb-3">
                        <legend class="form-label">How to be reached</legend>
                        <label class="form-check">
                            <input class="form-check-input" type="radio" name="reach" value="email" checked>
                            <span class="form-check-label">By email</span>
                        </label>
                        <label class="form-check">
                            <input class="form-check-input" type="radio" name="reach" value="text">
                            <span class="form-check-label">By text message</span>
                        </label>
                    </fieldset>
                    <label class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="agree" value="1">
                        <span class="form-check-label">Send me the newsletter</span>
                    </label>
                    <button type="button" class="btn btn-primary">Save</button>
                </form>
            </div>
        </section>
    </div>

    <div class="col-12 col-lg-6">
        <section class="card" aria-labelledby="alertsTitle" data-testid="alerts">
            <div class="card-header"><h2 class="card-title" id="alertsTitle">Alerts and badges</h2></div>
            <div class="card-body">
                <div class="alert alert-success" role="status">The membership was saved.</div>
                <div class="alert alert-info" role="status">The badge is ready to be picked up.</div>
                <div class="alert alert-warning" role="status">The payment is due in three days.</div>
                <div class="alert alert-danger" role="alert">The card was declined.</div>
                <div class="d-flex flex-wrap gap-2">
                    <span class="badge bg-success text-success-fg">Current</span>
                    <span class="badge bg-warning text-warning-fg">Due</span>
                    <span class="badge bg-info text-info-fg">New</span>
                    <span class="badge bg-danger text-danger-fg">Lapsed</span>
                    <span class="badge bg-success-lt">Current</span>
                    <span class="badge bg-warning-lt">Due</span>
                    <span class="badge bg-info-lt">New</span>
                    <span class="badge bg-danger-lt">Lapsed</span>
                </div>
            </div>
        </section>
    </div>

    <div class="col-12">
        <section class="card" aria-labelledby="tableTitle" data-testid="table">
            <div class="card-header"><h2 class="card-title" id="tableTitle">Table</h2></div>
            <div class="table-responsive" tabindex="0" role="region" aria-label="The rows, which scroll sideways on a narrow screen">
                <table class="table card-table table-vcenter">
                    <thead>
                        <tr>
                            <th scope="col">Name</th>
                            <th scope="col">Plan</th>
                            <th scope="col">Standing</th>
                            <th scope="col">Paid through</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>Sample Person</td>
                            <td>First plan</td>
                            <td><span class="badge bg-success-lt">Current</span></td>
                            <td>The end of the month</td>
                        </tr>
                        <tr>
                            <td>Another Sample</td>
                            <td>Second plan</td>
                            <td><span class="badge bg-danger-lt">Lapsed</span></td>
                            <td>Last month</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="card-footer">
                <nav aria-label="Pages of the list">
                    <ul class="pagination m-0 justify-content-end">
                        <li class="page-item disabled"><span class="page-link">Previous</span></li>
                        <li class="page-item"><a class="page-link" href="{{ $here }}">Next</a></li>
                    </ul>
                </nav>
            </div>
        </section>
    </div>

</div>

<section class="mh-kit-part" aria-labelledby="menusTitle" data-testid="menus">
    <h2 class="mh-kit-part__title" id="menusTitle">Menus, the switch and the account menu</h2>
    <p class="mh-kit-part__line">Each as a layout draws it in the header or down the side, shown here in place. A group is open where it holds the page shown. An entry greyed out is how the offline page draws one.</p>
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

<section class="mh-kit-part" aria-labelledby="gridTitle" data-testid="grid">
    <h2 class="mh-kit-part__title" id="gridTitle">Cards in columns</h2>
    <p class="mh-kit-part__line">One column on a phone, two at 1024 pixels, three at 1440, four at 1920 in the admin area.</p>
    <x-grid>
        <x-card title="Waiting for you" id="sampleCardQueues" :href="$here" more="All lists" level="3">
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
            <form method="get" action="{{ $here }}" class="d-flex gap-2" aria-label="Sample search">
                <label class="visually-hidden" for="sampleSearch">Name or email address</label>
                <input type="search" class="form-control" id="sampleSearch" name="search" placeholder="Name or email address">
                <button type="submit" class="btn btn-primary">Find</button>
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

<section class="mh-kit-part" aria-labelledby="homeBandsTitle" data-testid="homeBands">
    <h2 class="mh-kit-part__title" id="homeBandsTitle">The admin's home: shortcuts, what needs attention, numbers</h2>
    <div class="d-flex flex-wrap gap-2 mb-3" data-testid="sampleShortcuts">
        <a class="btn btn-outline-secondary" href="{{ $here }}"><x-icon name="search" />Find a person</a>
        <a class="btn btn-outline-secondary" href="{{ $here }}"><x-icon name="calendar-event" />Today's classes</a>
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
                    <dd><span class="badge bg-success-lt">Current</span></dd>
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
            <x-slot:action><a class="btn btn-outline-secondary" href="{{ $here }}">Show everything</a></x-slot:action>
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

<section class="mh-kit-part" aria-labelledby="recordTabsTitle" data-testid="recordTabs">
    <h2 class="mh-kit-part__title" id="recordTabsTitle">Tabs for one record</h2>
    <x-tabs label="Sample record" :parameters="['discountCodeId' => 'sample']" :tabs="['admin.discountCodes.show' => 'Overview', 'admin.discountCodes.claims' => 'Claims']" :flags="['admin.discountCodes.claims' => 'Overdue']" current="admin.discountCodes.show" :pages="['admin.discountCodes.show', 'admin.discountCodes.claims']" />
</section>

<section class="mh-kit-part" aria-labelledby="steppingTitle" data-testid="steppingParts">
    <h2 class="mh-kit-part__title" id="steppingTitle">The way back from a record, and stepping through its list</h2>
    <p class="mh-kit-part__line">Opened from a list, at its last record; and opened any other way, with Back alone.</p>
    <div class="mb-3" data-testid="sampleStepsFromList">
        <x-stepping :steps="new \App\Support\Admin\Lists\Steps($here, $here, 'Sample Person', null, null, '143 of 143', true)" />
    </div>
    <div data-testid="sampleStepsBackAlone">
        <x-stepping :steps="\App\Support\Admin\Lists\Steps::backAlone($here)" />
    </div>
</section>

<section class="mh-kit-part" aria-labelledby="noPermissionTitle" data-testid="noPermission">
    <h2 class="mh-kit-part__title" id="noPermissionTitle">No permission</h2>
    <p class="mh-kit-part__line">A control the person lacks the permission for is drawn disabled and says so, and is never left out.</p>
    <div class="d-flex flex-wrap gap-2 mb-3">
        <x-permitted-action :when="true" label="Close" testid="samplePermitted"><a class="btn btn-primary" href="{{ $here }}" data-testid="samplePermitted">Close</a></x-permitted-action>
        <x-permitted-action :when="false" label="Close" testid="sampleNotPermitted"><a class="btn btn-primary" href="{{ $here }}">Close</a></x-permitted-action>
        <x-permitted-action :when="false" label="Remove" testid="sampleNotPermittedSmall" small><a class="btn btn-sm btn-outline-secondary" href="{{ $here }}">Remove</a></x-permitted-action>
    </div>
    <x-menu variant="side" id="sampleNoPermissionMenu" label="Sample menu with an entry the person may not open">
        <x-menu.entry :href="$here" label="People" current />
        <x-menu.entry :href="$here" label="Audit trail" no-permission />
    </x-menu>
    <x-tabs label="Sample pages with one the person may not open" class="my-3" :tabs="['admin.classDemand.index' => 'Demand', 'admin.classDemand.offers' => 'Offers']" current="admin.classDemand.index" :pages="['admin.classDemand.index', 'admin.classDemand.offers']"
            :disabled="\App\Support\Kit\NoPermission::tabs(['admin.classDemand.index' => 'listCourses', 'admin.classDemand.offers' => 'listTeachingOffers'], static fn (string $operation): bool => $operation === 'listCourses')" />
    @include('admin.shared.field', ['form' => 'sampleNoPermissionField', 'faults' => new \App\Support\Admin\FormFaults(), 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'value' => 'Sample Person', 'hint' => 'As it should appear on the badge.', 'noPermission' => true])
    <form method="post" action="{{ $here }}" data-testid="sampleNoPermissionForm" data-mh-page>
        @csrf
        <fieldset disabled>
            <div class="mb-3">
                <label class="form-label" for="sampleNoPermissionNote">Note</label>
                <input type="text" class="form-control" id="sampleNoPermissionNote" name="note" value="Bring safety glasses.">
            </div>
            <x-permitted-action :when="false" label="Save the note" testid="sampleNoPermissionSave"><button type="submit" class="btn btn-primary">Save the note</button></x-permitted-action>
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
                <td><span class="badge bg-success-lt">Current</span></td>
                <td>The end of the month</td>
                <td data-minor>Prefers to be reached by email, in the evening, and not on a weekend.</td>
                <td><a class="btn btn-sm btn-outline-secondary" href="{{ $here }}">Open</a></td>
            </tr>
            <tr>
                <td>Another Sample</td>
                <td>Second plan</td>
                <td><span class="badge bg-danger-lt">Lapsed</span></td>
                <td>Last month</td>
                <td data-minor></td>
                <td><a class="btn btn-sm btn-outline-secondary" href="{{ $here }}">Open</a></td>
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
            <a class="btn btn-outline-secondary" href="{{ $here }}">Sign in</a>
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
    <a class="btn btn-outline-primary" href="{{ route('kit.roster') }}">Roster parts</a>
</section>

<section class="mh-kit-part" aria-labelledby="certificationLinkTitle" data-testid="certificationPartsLink">
    <h2 class="mh-kit-part__title" id="certificationLinkTitle">The certification card</h2>
    <p class="mh-kit-part__line">A certification's card in each state a person can stand in with one, drawn on a page of its own in the member's layout.</p>
    <a class="btn btn-outline-primary" href="{{ route('kit.certifications') }}">Certification parts</a>
</section>

<section class="mh-kit-part" aria-labelledby="permissionsLinkTitle" data-testid="permissionPartsLink">
    <h2 class="mh-kit-part__title" id="permissionsLinkTitle">The permissions</h2>
    <p class="mh-kit-part__line">The permissions as a role's form, the list of permissions, a person's holding, a key's page and a certification's form draw them, on a page of its own in the admin's layout.</p>
    <a class="btn btn-outline-primary" href="{{ route('kit.permissions') }}">Permission parts</a>
</section>

<section class="mh-kit-part" aria-labelledby="inPlaceLinkTitle" data-testid="inPlacePartsLink">
    <h2 class="mh-kit-part__title" id="inPlaceLinkTitle">Acting in place</h2>
    <p class="mh-kit-part__line">Each pattern of a press that acts in place, drawn on a page of its own in the member's layout: a long list, a modal that redraws a card, a sheet with steps, a confirm, a list with its bar and pages, a part that reads itself again, a refusal beside its press and an answer that does not arrive.</p>
    <a class="btn btn-outline-primary" href="{{ route('kit.inPlace') }}">In-place parts</a>
</section>

<section class="mh-kit-part" aria-labelledby="onboardingLinkTitle" data-testid="onboardingPartsLink">
    <h2 class="mh-kit-part__title" id="onboardingLinkTitle">Onboarding</h2>
    <p class="mh-kit-part__line">The list of onboarding's steps, with a step in each state, drawn on a page of its own in the member's layout.</p>
    <a class="btn btn-outline-primary" href="{{ route('kit.onboarding') }}">Onboarding parts</a>
</section>

<section class="mh-kit-part" aria-labelledby="tourLinkTitle" data-testid="tourPartsLink">
    <h2 class="mh-kit-part__title" id="tourLinkTitle">The guided tour</h2>
    <p class="mh-kit-part__line">A sample tour over the sample form, drawn on a page of its own in the member's layout, and the notice that offers it here.</p>
    <x-tour.offer :tour="\App\Http\Controllers\Kit\ShowTourParts::tour()" :href="route('kit.tour')">First time here? Take the tour of the sample form.</x-tour.offer>
    <a class="btn btn-outline-primary" href="{{ route('kit.tour') }}">Tour parts</a>
</section>
