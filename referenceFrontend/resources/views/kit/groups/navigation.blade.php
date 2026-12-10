{{--
    The kit's group Navigation (App\Enums\KitGroup::Navigation), in the layout of the face $face names
    (App\Support\Admin\Face): the menus down the side, along the top and offline, the switch between the
    member's and the admin's areas, the account menu, and the dropdown button, each as a layout or a page
    draws it, shown here in place, and the links to another site, a document, a file and a link's own
    address. Each component is an <x-kit.part>. Every entry leads back to this page.
--}}
@php
    $here = request()->url();
@endphp
<x-layouts.face :face="$face" :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.part tag="menu" testid="menus" :usage="['variant' => 'side or top', 'label' => 'its name', 'id' => 'menu for a page\'s own', 'before' => 'first in the phone\'s sheet', 'x-menu.group' => 'label, open, secondary', 'x-menu.entry' => 'href, label, current, disabled, noPermission']" :pages="['Every page']">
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

    <x-kit.part tag="area-switch" testid="switchPart" :usage="['area' => 'member or admin', 'memberHref, adminHref' => 'the two links', 'label' => 'its name for a screen reader']" :pages="['Every page of the portal and the admin screens']">
        <div class="mh-kit-samples">
            <div class="mh-kit-sample">
                <div class="mh-kit-sample__row">
                    <x-area-switch area="member" :member-href="$here" :admin-href="$here" testid="sampleSwitchMember" label="Sample switch on the member side" />
                    <x-area-switch area="admin" :member-href="$here" :admin-href="$here" testid="sampleSwitchAdmin" label="Sample switch on the admin side" />
                </div>
            </div>
        </div>
    </x-kit.part>

    <x-kit.part tag="account-menu" testid="accountMenuPart" :usage="['name, email' => 'the person', 'photo' => 'their picture', 'slot' => 'their own entries', 'open' => 'drawn open']" :pages="['Every page']">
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

    <x-kit.part tag="dropdown" testid="dropdowns" :usage="['label' => 'the button\'s words', 'variant, small, icon' => 'the button\'s look', 'hideLabel' => 'the words heard alone', 'toggle' => 'the button\'s own content', 'align' => 'start or end', 'current' => 'a pill that is set', 'open' => 'drawn open', 'x-dropdown.item' => 'href, modal, target, current, name, value, icon, tone, operation, disabled', 'x-dropdown.header' => 'a heading over lines', 'x-dropdown.divider' => 'a rule between groups']" :pages="['Money', 'Events', 'Classes', 'Hardware', 'Broadcasts']" more>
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

    <x-kit.part tag="external-link" :usage="['title' => 'the link\'s words', 'address' => 'the other site\'s address', 'slot' => 'drawn where there is none']" :pages="['Events', 'Documents']">
        <x-external-link title="A sample guide" address="https://example.org/guide" testid="sampleExternalLink" />
    </x-kit.part>

    <x-kit.part tag="document-link" :usage="['title' => 'the document\'s title', 'address' => 'a document that is a link', 'pdf' => 'a document that is a PDF', 'slot' => 'the link to its page']" :pages="['Documents']">
        <ul class="mb-0">
            <li><x-document-link title="Shop rules" testid="sampleDocumentLink"><a href="{{ $here }}">Shop rules</a></x-document-link></li>
            <li><x-document-link title="A sample guide" address="https://example.org/guide" /></li>
        </ul>
    </x-kit.part>

    <x-kit.part tag="download-link" :usage="['href' => 'the file\'s address', 'type' => 'its type, as PDF', 'slot' => 'its words']" :pages="['Documents']">
        <x-download-link :href="$here" type="PDF" testid="sampleDownloadLink">Shop rules</x-download-link>
    </x-kit.part>

    <x-kit.part tag="open-link" :usage="['address' => 'the link\'s address']" :pages="['Documents']">
        <x-open-link address="https://example.org/guide" />
    </x-kit.part>
</x-layouts.face>
