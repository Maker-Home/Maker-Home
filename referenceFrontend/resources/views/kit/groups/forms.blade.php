{{--
    The kit's group Forms (App\Enums\KitGroup::Forms), in the layout of the face $face names
    (App\Support\Admin\Face): buttons, field widths and a row of fields, every type of field, the picture
    field, the combobox (on a page of its own, linked here), adding and editing in a modal, a refusal
    beside its form ($refusal, of the type the API gives) and "are you sure". Each part is an
    <x-kit.part>: its guide, its samples and where it stands.

    The modal: with script, Open a sample form opens the sample form's own page (/components/modal) in the
    modal; it can be refused (leave the name empty), saved, closed with Cancel, Escape or Back, and seen
    filling a phone's screen, and its save comes back here with its notice. Then each part as it is drawn
    without script: a form's own page, plain and refused. The opening link and the boxes are marked as
    answered by a page drawn whole (data-mh-page), the way a form that is a page by the rules is answered,
    so the modal's whole-page answer can be seen here; the answers that act in place are on the page of
    the parts that act in place (/components/inPlace). Nothing here is kept.
--}}
@php
    $sampleDone = app(\App\Services\Admin\AdminFeedback::class)->notice();
    $here = request()->url();
@endphp
<x-layouts.face :face="$face" :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.part part="buttonsTitle" testid="buttons" tag="x-button" :pages="['Events', 'People', 'My registrations', 'Billing', 'Join']" more>
        <x-slot:not>A link in a sentence: a link, or a button of the link look where it acts. The danger look outside <x-kit.link part="confirmTitle">are you sure</x-kit.link>.</x-slot:not>
        <x-slot:how>Its look is a variant: primary for the form's one main act, danger inside a confirm alone, soft on the list bar. Its word is the table's: New, Add, Create, Edit, Save, Delete, Remove, End, or the act's own verb. It stands in a head, a card, a row, a tab or a form.</x-slot:how>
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
    </x-kit.part>

    <x-kit.part part="fieldWidthsTitle" testid="fieldWidths" :tag="['x-field width', 'x-field-row', 'x-time-before']" :pages="['Events', 'People', 'Profile', 'Join', 'Hardware']" more>
        <x-slot:not>Two fields that are not read as one: a form stays one column of headed groups.</x-slot:not>
        <x-slot:how>A field's width is short for a date, a count or a postal code, medium for a phone, a city or a name, long for an email address, full for a sentence. A row wraps below the small breakpoint. A time before a start is an amount and a unit, sent as whole hours.</x-slot:how>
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
    </x-kit.part>

    <x-kit.part part="formTitle" testid="form" :tag="['x-field', 'x-choices', 'x-pills-field']" :pages="['People', 'Events', 'Hardware', 'Store', 'Join']" more>
        <x-slot:not>A search that offers rows to pick: <x-kit.link part="comboboxLinkTitle">the combobox</x-kit.link>. A set chosen from many is a line of pills, as below, never a grid of boxes.</x-slot:not>
        <x-slot:how>Each field ties its label, its hint and its error to its input, so the error is read with it. A few answers side by side are choices; a field the person may not change is drawn disabled with the kit's sentence.</x-slot:how>
        <form method="post" action="{{ route('signOut') }}" novalidate data-mh-sign-out>
            @csrf
            <x-field field="name" id="sampleName" label="Name" width="long" autocomplete="name" hint="As it should appear on the badge." />
            <x-field field="email" id="sampleEmail" label="Email" type="email" width="long" value="someone@example" autocomplete="email" required :error="$refusal->fields['email'] ?? ''" />
            <x-field field="plan" id="samplePlan" label="Plan" type="select" :options="['' => 'Choose a plan', 'first' => 'First plan', 'second' => 'Second plan']" />
            <x-field field="note" id="sampleNote" label="Note" type="textarea" />
            <x-choices class="mb-3" name="reach" id="sampleReach" label="How to be reached" stacked :hide-label="false" value="email" :choices="['email' => 'By email', 'text' => 'By text message']" />
            <div class="mb-3">
                <x-field field="agree" id="sampleAgree" label="Send me the newsletter" type="checkbox" />
            </div>
            <x-button variant="primary" type="button">Save</x-button>
        </form>
        <x-pills-field field="sampleCategoryIds" name="sampleCategoryIds" label="Categories" hint="A set chosen from many: a line of pills, each added through a search by name." :chosen="[['id' => 'sampleWoodworking', 'name' => 'Woodworking'], ['id' => 'sampleSewing', 'name' => 'Sewing']]" :search="route('admin.picks.categories')" add-label="+ Add a category" testid="samplePills" />
        <x-pills-field field="samplePlaces" name="samplePlaces" label="Places" :chosen="[]" :search="route('admin.picks.places')" add-label="+ Add" testid="sampleEmptyPills" />
    </x-kit.part>

    <x-kit.part part="pictureTitle" testid="pictureField" tag="x-field :picture" :pages="['Events', 'Classes', 'Store', 'Reimbursements', 'Class reviews']" more>
        <x-slot:not>A file that is no picture, such as a document: the file field alone, with no picture named.</x-slot:not>
        <x-slot:how>It offers Take a picture under the file field where the browser has a camera, and makes a large picture smaller before it is sent. With script off or no camera the file field alone stands. A field of several pictures is rows, with "+ Add a picture" and Remove.</x-slot:how>
        <x-field field="picture" id="samplePicture" label="Picture" type="file" :picture="\App\Enums\PictureField::ItemPicture" hint="A PNG, JPEG, GIF or WebP picture. Take a picture shows where the browser has a camera." testid="samplePicture" />
    </x-kit.part>

    <x-kit.part part="comboboxLinkTitle" testid="comboboxPartsLink" tag="x-combobox" :pages="['People', 'Events', 'Courses', 'Task lists', 'Roles']" more>
        <x-slot:not>Ten choices or fewer: a select or choices (<x-kit.link part="formTitle">form fields</x-kit.link>). Nor a list's own filter, which waits for Apply (<x-kit.link part="listBarTitle">the list bar</x-kit.link>).</x-slot:not>
        <x-slot:how>It asks as the person types, after a pause and from the fewest letters the call takes, by POST to a page that draws the rows. With script off it is a search form with Search, and the rows stand under it with their pages.</x-slot:how>
        <p class="mh-kit-part__line">A search that offers rows to pick from as a person types, live over a sample roll and in each of its states, drawn on a page of its own in the admin's layout.</p>
        <x-button :href="route('kit.combobox')">Combobox parts</x-button>
    </x-kit.part>

    <x-kit.part part="modalTitle" testid="modal" tag="x-modal-page" :pages="['Payments', 'People', 'Events', 'Teaching', 'Onboarding']" more>
        <x-slot:not>A form of more than five fields, or a record with a page of its own: <x-kit.link part="recordSavesTitle">the page is its form</x-kit.link>. Nor a form that holds a password.</x-slot:not>
        <x-slot:how>The form has a page of its own; a link marked to open in the modal shows that page over the one it was pressed on. Saved, the modal closes, its opener's parts are drawn again and a notice says what was done; refused, the form is drawn again with the server's words.</x-slot:how>
        <p class="mh-kit-part__line">A form's own page, shown over the page it was opened from. With JavaScript disabled the button opens the page itself.</p>
        @if ($sampleDone !== null)
            <x-alert tone="success" data-testid="done">{{ $sampleDone }}</x-alert>
        @endif
        <div class="btn-list mb-3">
            <x-button variant="primary" :href="route('kit.modal')" modal testid="openSampleForm" data-mh-page>Open a sample form</x-button>
        </div>
        <div class="mh-kit-samples">
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">A form's own page</h3>
                <x-modal-page title="Change the sample" id="sampleFormPlain" level="4" save="Save" :back="$here" :action="route('kit.modal.save')">
                    <x-slot:line>For Sample Person</x-slot:line>
                    <x-field form="sampleFormPlain" field="name" label="Name" width="long" value="Sample Person" autocomplete="off" />
                </x-modal-page>
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Refused, in the server's words</h3>
                <x-modal-page title="Change the email address" id="sampleFormRefused" level="4" save="Save" :back="$here" :action="route('kit.modal.save')" :refusal="$refusal">
                    <x-field form="sampleFormRefused" field="email" label="Email address" type="email" width="long" value="someone" autocomplete="off" error="This is not an email address." />
                </x-modal-page>
            </div>
        </div>
    </x-kit.part>

    <x-kit.part part="refusalTitle" testid="refusalPart" tag="x-refusal" :pages="['Events', 'People', 'Store', 'Billing', 'Teaching']" more>
        <x-slot:not>A field's own error, which stands at the field (<x-kit.link part="formTitle">form fields</x-kit.link>). Nor the refusal of a press that acts in place, which stands beside the press (<x-kit.link part="inPlaceRefusalTitle">a refusal beside the press</x-kit.link>).</x-slot:not>
        <x-slot:how>It shows the server's sentence for the person, never its message for a developer, and stays. Each field the refusal names carries its error beside it, marked invalid for a screen reader.</x-slot:how>
        <x-refusal :refusal="$refusal" />
        <x-field field="email" id="sampleRefusedEmail" label="Email" type="email" width="long" value="someone@example" autocomplete="email" :error="$refusal->fields['email'] ?? ''" />
    </x-kit.part>

    <x-kit.part part="confirmTitle" testid="confirm" tag="x-confirm-action" :pages="['People', 'Events', 'Billing', 'No-shows', 'Store']" more>
        <x-slot:not>An act that can be undone where it was made, as Enable or Check in: it acts on the first press. Never after the act: the question comes before.</x-slot:not>
        <x-slot:how>It opens in place with script off and in the modal with it. Its button says the act's word alone, as Delete, Remove or End, in the danger look, and Keep it closes it. Drawn as a line of More, it is an item of the dropdown.</x-slot:how>
        <div class="btn-list mb-3">
            <x-confirm-action id="sampleConfirm" testid="sampleConfirm" label="Remove the sample" title="Remove the sample?" confirm="Remove" :action="route('kit.modal.save')" page>
                <x-slot:fields><input type="hidden" name="name" value="The sample"></x-slot:fields>
                <p>The sample is removed for good.</p>
            </x-confirm-action>
        </div>
        <div class="mh-kit-samples">
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Are you sure, opened in place</h3>
                <x-confirm-action id="sampleConfirmOpen" testid="sampleConfirmOpen" level="4" label="End the role" title="End the role?" confirm="End it" :action="route('kit.modal.save')" open page>
                    <x-slot:fields><input type="hidden" name="name" value="The sample"></x-slot:fields>
                    <p class="mb-0">Sample Person loses what the role gives immediately.</p>
                </x-confirm-action>
            </div>
        </div>
    </x-kit.part>
</x-layouts.face>
