{{--
    The kit's group Telling the person (App\Enums\KitGroup::Telling), in the layout of the face $face names
    (App\Support\Admin\Face): alerts, notices, which the shell draws and the samples of other pages show,
    statuses, the line of a record's posting to the books ($postings), a control the person lacks the
    permission for in each place one stands, a popover, the dialog that confirms it is you, which the shell
    draws, and a thread of messages ($messages; both App\Support\Kit\ComponentSamples). Each component is an <x-kit.part>.
--}}
@php
    $here = request()->url();
@endphp
<x-layouts.face :face="$face" :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.part tag="alert" testid="alerts" :usage="['slot' => 'its words', 'tone' => 'success, info, warning or danger', 'title' => 'a heading over them', 'icon' => 'an icon before them']" :pages="['Money', 'Sign in', 'Events', 'Hardware', 'People']" more>
        <x-alert tone="success">The membership was saved.</x-alert>
        <x-alert tone="info">The badge is ready to be picked up.</x-alert>
        <x-alert tone="warning" icon="alert-triangle" title="Due soon">The payment is due in three days.</x-alert>
        <x-alert tone="danger">The card was declined.</x-alert>
    </x-kit.part>

    <x-kit.part tag="notices" :usage="['drawn' => 'a refusal its box draws itself', 'x-notices.from' => 'faults, everyRefusal: what a page tells it']" :pages="['Every page']">
        <p class="mh-kit-part__line mb-0">Save the <a href="{{ route('kit.group', ['group' => 'forms']) }}#x-modal-page">sample form</a>, or press anything on the <a href="{{ route('kit.inPlace') }}">page of the parts that act in place</a>, to see one.</p>
    </x-kit.part>

    <x-kit.part tag="status" testid="badges" :usage="['slot' => 'its word', 'tone' => 'success, info, warning, danger or neutral']" :pages="['Money', 'People', 'Events', 'Store', 'Hardware']" more>
        <div class="d-flex flex-wrap gap-2">
            <x-status tone="success">Current</x-status>
            <x-status tone="warning">Due</x-status>
            <x-status tone="info">New</x-status>
            <x-status tone="danger">Lapsed</x-status>
            <x-status>Ended</x-status>
        </div>
    </x-kit.part>

    <x-kit.part tag="posting-line" :usage="['posting' => 'the record\'s posting; nothing where null', 'target' => 'the part it stands in, which its act redraws', 'books' => 'the books\' own name', 'step' => 'its act a step of the modal']" :pages="['Payments', 'Instructor pay']">
        <div class="mh-kit-samples">
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Failed</h3>
                <div id="sampleLineFailed" data-mh-part><x-posting-line :posting="$postings['failed']" target="sampleLineFailed" /></div>
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Deleted in the books</h3>
                <div id="sampleLineDeleted" data-mh-part><x-posting-line :posting="$postings['deleted']" target="sampleLineDeleted" /></div>
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Posted</h3>
                <div id="sampleLinePosted" data-mh-part><x-posting-line :posting="$postings['posted']" target="sampleLinePosted" /></div>
            </div>
        </div>
    </x-kit.part>

    <x-kit.part tag="permitted-action" testid="noPermission" :usage="['slot' => 'the working control', 'operation' => 'the call it makes', 'also' => 'calls it needs besides', 'relationships' => 'what the person is to the record', 'when' => 'the page\'s own condition', 'label' => 'the disabled button\'s words', 'words' => 'why, where not the kit\'s sentence', 'small, icon, item' => 'its look']" :pages="['Money', 'People', 'Events', 'Teaching', 'No shows']" more>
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

    <x-kit.part tag="popover" :usage="['id' => 'its id, for its host and button', 'label' => 'its name for a screen reader', 'slot' => 'what it holds', 'x-popover.button' => 'for, label: opens it on a press']" :pages="['Home', 'Classes']">
        <p class="mb-0"><span data-mh-popover-host="samplePopover">A day with two classes</span> <x-popover.button for="samplePopover" label="Show the two classes">2</x-popover.button></p>
        <x-popover id="samplePopover" label="The classes of the day"><p class="mb-0">Two sample classes.</p></x-popover>
    </x-kit.part>

    <x-kit.part tag="confirm-dialog" :usage="['dialog' => 'what the server asks to confirm']" :pages="['Every page, over a press that asks it']">
        <p class="mh-kit-part__line mb-0">The page shell draws it over the page whose press the server asks a person to confirm.</p>
    </x-kit.part>

    <x-kit.part tag="message-thread" :usage="['rows' => 'the messages, newest first', 'roles' => 'what each writer is to the registration']" :pages="['Registrations', 'Messages']">
        <x-message-thread :rows="$messages" roles />
    </x-kit.part>
</x-layouts.face>
