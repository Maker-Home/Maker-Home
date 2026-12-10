{{--
    The kit's group Navigation (App\Enums\KitGroup::Navigation), in the layout of the face $face names
    (App\Support\Admin\Face): the menus down the side, along the top and offline, the switch between the
    member's and the admin's areas, the account menu, and the dropdown button, each as a layout or a page
    draws it, shown here in place. Each part is an <x-kit.part>: its guide, its samples and where it
    stands. Every entry leads back to this page.
--}}
@php
    $here = request()->url();
@endphp
<x-layouts.face :face="$face" :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.part part="menusTitle" testid="menus" :tag="['x-menu', 'x-menu.group', 'x-menu.entry']" :pages="['Every page']">
        <x-slot:not>The acts of a page: they stand in <x-kit.link part="pageHeadTitle">its head</x-kit.link>. Nor the named views of a list: <x-kit.link part="chipsTitle">filters that are links</x-kit.link>.</x-slot:not>
        <x-slot:how>The layout draws it; a page never does. A group is open where it holds the page shown. An entry the person may not open is drawn greyed and says why; offline, every entry is greyed.</x-slot:how>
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
        </div>
    </x-kit.part>

    <x-kit.part part="switchTitle" testid="switchPart" tag="x-area-switch" :pages="['Every page of the portal and the admin screens']">
        <x-slot:not>A person with one area alone: the switch is not drawn.</x-slot:not>
        <x-slot:how>Two links, the side the person is on filled. It stands in the header, and first in the menu on a phone.</x-slot:how>
        <div class="mh-kit-samples">
            <div class="mh-kit-sample">
                <div class="mh-kit-sample__row">
                    <x-area-switch area="member" :member-href="$here" :admin-href="$here" testid="sampleSwitchMember" label="Sample switch on the member side" />
                    <x-area-switch area="admin" :member-href="$here" :admin-href="$here" testid="sampleSwitchAdmin" label="Sample switch on the admin side" />
                </div>
            </div>
        </div>
    </x-kit.part>

    <x-kit.part part="accountMenuTitle" testid="accountMenuPart" tag="x-account-menu" :pages="['Every page']">
        <x-slot:not>A visitor: the header offers Sign in in its place.</x-slot:not>
        <x-slot:how>It names the person, or says they are signed in where it has no name, and holds their own pages and Sign out. It is drawn by the dropdown, so it opens with script off.</x-slot:how>
        <div class="mh-kit-samples">
            <div class="mh-kit-sample">
                <div class="mh-kit-sample__row">
                    <x-account-menu name="Sample Person" email="someone@example.org" testid="sampleAccountMenu" open>
                        <x-menu.entry :href="$here" label="Profile" />
                    </x-account-menu>
                    <x-account-menu testid="sampleAccountMenuUnnamed" />
                </div>
            </div>
        </div>
    </x-kit.part>

    <x-kit.part part="dropdownTitle" testid="dropdowns" :tag="['x-dropdown', 'x-dropdown.item']" :pages="['Payments', 'People', 'Broadcasts', 'Task lists', 'Notifications']" more>
        <x-slot:not>The page's main act: it is a button of its own, last in <x-kit.link part="pageHeadTitle">the head</x-kit.link>.</x-slot:not>
        <x-slot:how>It is a details element, so it opens with script off, and it closes on Escape or a press outside it. A line the person may not use is disabled and says why. On a phone its list is a sheet from the foot of the screen.</x-slot:how>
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
    </x-kit.part>
</x-layouts.face>
