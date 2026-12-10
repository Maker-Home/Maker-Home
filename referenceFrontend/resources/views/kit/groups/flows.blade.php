{{--
    The kit's group Flows (App\Enums\KitGroup::Flows), in the layout of the face $face names
    (App\Support\Admin\Face): registering for a class (kit/registerParts.blade.php), the roster, onboarding,
    the guided tour with the notice that offers it, and the permissions, each drawn on a page of its own and
    linked here, and the badge's parts, which a phone alone shows, under 62rem. Each part is an
    <x-kit.part>: its guide, its samples and where it stands.
--}}
@php
    $badgePage = route('kit.sketch', ['sketch' => 'badge']);
@endphp
<x-layouts.face :face="$face" :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.part part="registerTitle" testid="registerPanel" tag="x-register" :pages="['Events', 'Classes', 'Home']">
        <x-slot:not>Buying from the Store, or joining: each is a flow of its own, on its own pages.</x-slot:not>
        <x-slot:how>The nonmember's side and the member's side stand with the line between them; signed in, the member's side stands alone. The member's sign-in comes back to the page it was on, and a refusal is drawn above an empty form.</x-slot:how>
        @include('kit.registerParts')
    </x-kit.part>

    <x-kit.part part="rosterLinkTitle" testid="rosterPartsLink" tag="x-roster" :pages="['Events', 'Teaching']">
        <x-slot:not>A list of registrations an admin manages: <x-kit.link part="tableTitle">a table</x-kit.link>.</x-slot:not>
        <x-slot:how>People stand in groups by who is here; Check in and its Undo act in place, with the counts drawn again beside them, and the scan panel reads a member's code with the phone's camera.</x-slot:how>
        <p class="mh-kit-part__line">The scan panel and the roster's row, drawn on a page of their own in the member's layout.</p>
        <x-button :href="route('kit.roster')">Roster parts</x-button>
    </x-kit.part>

    <x-kit.part part="onboardingLinkTitle" testid="onboardingPartsLink" tag="x-onboarding" :pages="['Onboarding', 'People']">
        <x-slot:not>A list of tasks of the admins' own: task lists.</x-slot:not>
        <x-slot:how>Each step shows its state and its one act; an act that cannot be done yet is drawn disabled with the reason.</x-slot:how>
        <p class="mh-kit-part__line">The list of onboarding's steps, with a step in each state, drawn on a page of its own in the member's layout.</p>
        <x-button :href="route('kit.onboarding')">Onboarding parts</x-button>
    </x-kit.part>

    <x-kit.part part="tourLinkTitle" testid="tourPartsLink" :tag="['x-tour', 'x-tour.offer']" :pages="['Teaching', 'Billing', 'Payments', 'People', 'Store']" more>
        <x-slot:not>Words a person needs every time: say them on the page.</x-slot:not>
        <x-slot:how>A tour is offered once by a notice and started again by the "?" button, last in its bar. Each step lights a control marked for it; a step whose control is not drawn is left out. Every list with a bar has the same tour.</x-slot:how>
        <p class="mh-kit-part__line">A sample tour over the sample form, drawn on a page of its own in the member's layout, and the notice that offers it here.</p>
        <x-tour.offer :tour="\App\Http\Controllers\Kit\ShowTourParts::tour()" :href="route('kit.tour')">First time here? Take the tour of the sample form.</x-tour.offer>
        <x-button :href="route('kit.tour')">Tour parts</x-button>
    </x-kit.part>

    <x-kit.part part="permissionsLinkTitle" testid="permissionPartsLink" tag="x-permissions" :pages="['Roles', 'API keys', 'Certifications']">
        <x-slot:not>A control the person may not use: <x-kit.link part="noPermissionTitle">no permission</x-kit.link>.</x-slot:not>
        <x-slot:how>The permissions stand in the API's groups, each with what it allows, as a form to choose them or read only where they are only shown.</x-slot:how>
        <p class="mh-kit-part__line">The permissions as a role's form, the list of permissions, a person's holding, a key's page and a certification's form draw them, on a page of its own in the admin's layout.</p>
        <x-button :href="route('kit.permissions')">Permission parts</x-button>
    </x-kit.part>

    <x-kit.part part="badgeTitle" testid="badge" :tag="['x-badge-button', 'x-badge-tile']" :pages="['Every page of the portal', 'Home']">
        <x-slot:not>A wide screen: both show under 62rem alone.</x-slot:not>
        <x-slot:how>The button stands first on the right of the portal's header, and the tile first on the member's home. Both lead to the badge page, which works with no signal.</x-slot:how>
        <div class="mh-kit-samples" data-testid="sampleBadgeParts">
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">The QR icon</h3>
                <x-icon name="qrcode" />
                <h3 class="mh-kit-sample__title">The badge button, in a header on a phone alone</h3>
                <x-badge-button :href="$badgePage" testid="sampleBadgeButton" />
                <p class="mh-kit-part__line mh-wide-only">Shown under 62rem alone.</p>
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">The badge tile, first on the member's home on a phone alone</h3>
                <x-badge-tile :href="$badgePage" testid="sampleBadgeTile" />
                <p class="mh-kit-part__line mh-wide-only">Shown under 62rem alone.</p>
            </div>
        </div>
    </x-kit.part>
</x-layouts.face>
