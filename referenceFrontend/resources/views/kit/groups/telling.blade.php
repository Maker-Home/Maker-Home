{{--
    The kit's group Telling the person (App\Enums\KitGroup::Telling), in the layout of the face $face names
    (App\Support\Admin\Face): alerts, notices, which the shell draws and the samples of other pages show,
    statuses, and a control the person lacks the permission for, in each place one stands. Each part is an
    <x-kit.part>: its guide, its samples and where it stands.
--}}
@php
    $here = request()->url();
@endphp
<x-layouts.face :face="$face" :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.part part="alertsTitle" testid="alerts" tag="x-alert" :pages="['Payments', 'Events', 'People', 'Sign in', 'Security']" more>
        <x-slot:not>The outcome of a press: <x-kit.link part="noticesTitle">a notice</x-kit.link>. Nor what the server refused of a form: <x-kit.link part="refusalTitle">a refusal</x-kit.link>.</x-slot:not>
        <x-slot:how>Its tone is its colour, one colour for one meaning: success, info, warning, danger. A fault is read out at once; the rest are read as a status.</x-slot:how>
        <x-alert tone="success">The membership was saved.</x-alert>
        <x-alert tone="info">The badge is ready to be picked up.</x-alert>
        <x-alert tone="warning">The payment is due in three days.</x-alert>
        <x-alert tone="danger">The card was declined.</x-alert>
    </x-kit.part>

    <x-kit.part part="noticesTitle" testid="notices" tag="x-notices" :pages="['Every page']">
        <x-slot:not>A state that stays: <x-kit.link part="alertsTitle">an alert</x-kit.link>. Nor a result already in view: where the part drawn again shows it, nothing more is said.</x-slot:not>
        <x-slot:how>The shell draws it once and no view draws one. It is the thing, then what happened, one at a time, gone after six seconds unless the pointer or the focus is on it; a refusal that names no form stays until it is closed.</x-slot:how>
        <p class="mh-kit-part__line">Save the <x-kit.link part="modalTitle">sample form</x-kit.link>, or press anything on the <a href="{{ route('kit.inPlace') }}">page of the parts that act in place</a>, to see one.</p>
    </x-kit.part>

    <x-kit.part part="badgesTitle" testid="badges" tag="x-status" :pages="['Hardware', 'People', 'Payments', 'Billing', 'Events']" more>
        <x-slot:not>A sentence: <x-kit.link part="alertsTitle">an alert</x-kit.link>. Nor a count: <x-kit.link part="tilesTitle">figure tiles</x-kit.link>.</x-slot:not>
        <x-slot:how>Its tone is its colour, one colour for one meaning. Where a record's status is shown in several views, the record's words give the word and its tone, so it reads the same on every page.</x-slot:how>
        <div class="d-flex flex-wrap gap-2">
            <x-status tone="success">Current</x-status>
            <x-status tone="warning">Due</x-status>
            <x-status tone="info">New</x-status>
            <x-status tone="danger">Lapsed</x-status>
        </div>
    </x-kit.part>

    <x-kit.part part="noPermissionTitle" testid="noPermission" :tag="['x-permitted-action', 'no-permission']" :pages="['People', 'Courses', 'Events', 'Documents', 'Hardware']" more>
        <x-slot:not>A control that does not apply, where the record's state rules it out: that is left out. Nor a record or a field the person may not see, which is left out whole.</x-slot:not>
        <x-slot:how>The control is drawn where the person may make its call, and in its place a disabled control with the kit's sentence where they may not. A menu entry, a tab, a field and a Save are drawn so the same way. The server still decides.</x-slot:how>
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
        <x-tab-panel>
            <p class="mh-kit-part__line">The tab the person may not open is drawn greyed and says why.</p>
        </x-tab-panel>
        <x-field form="sampleNoPermissionField" :faults="new \App\Support\Admin\FormFaults()" field="name" label="Name" width="long" value="Sample Person" hint="As it should appear on the badge." no-permission />
        <form method="post" action="{{ $here }}" data-testid="sampleNoPermissionForm" data-mh-page>
            @csrf
            <fieldset disabled>
                <x-field field="note" id="sampleNoPermissionNote" label="Note" value="Bring safety glasses." />
                <x-permitted-action :when="false" label="Save" testid="sampleNoPermissionSave"><x-button variant="primary">Save</x-button></x-permitted-action>
            </fieldset>
        </form>
    </x-kit.part>
</x-layouts.face>
