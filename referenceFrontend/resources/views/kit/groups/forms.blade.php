{{--
    The kit's group Forms (App\Enums\KitGroup::Forms), in the layout of the face $face names
    (App\Support\Admin\Face): buttons, every type of field with its widths and the picture field, a row of
    fields, choices, pills, a time before a start, the combobox (on a page of its own, linked here), a
    repeater, choosing a file, who can come, the modal's form and its head, a refusal ($refusal, of the type
    the API gives) with a field's error and a record changed since it was read, the fields kept for a
    review, "are you sure", the act on a posting to the books ($postings, App\Support\Kit\ComponentSamples)
    and the sign-in form. Each component is an <x-kit.part>.

    The modal: with script, Open a sample form opens the sample form's own page (/components/modal) in the
    modal; it can be refused (leave the name empty), saved, closed with Cancel, Escape or Back, and its save
    comes back here with its notice. The opening link and the boxes are marked as answered by a page drawn
    whole (data-mh-page). Nothing here is kept.
--}}
@php
    $sampleDone = app(\App\Services\Admin\AdminFeedback::class)->notice();
    $here = request()->url();
    $noFaults = new \App\Support\Admin\FormFaults();
@endphp
<x-layouts.face :face="$face" :title="$group->title()">
    @include('kit.groupHead')

    <x-kit.part tag="button" testid="buttons" :usage="['slot' => 'its words', 'variant' => 'primary, secondary, danger, link or soft', 'small' => 'a row\'s or a card head\'s', 'href' => 'a link that looks as a button', 'type' => 'button: sends nothing', 'name, value' => 'the pair it sends', 'icon' => 'an icon before the words', 'of' => 'what it acts on, heard alone', 'modal' => 'opens its page in the modal', 'target' => 'the parts its answer redraws', 'newTab' => 'opens in a new tab', 'showsOnly' => 'writes nothing', 'operation, also, relationships, when' => 'disabled where the person may not']" :pages="['Events', 'People', 'Sign in', 'Money', 'Registrations']" more>
        <div class="btn-list">
            <x-button variant="primary" type="button">Save</x-button>
            <x-button type="button">Cancel</x-button>
            <x-button variant="soft" type="button">Apply</x-button>
            <x-button variant="link" type="button">Details</x-button>
            <x-button variant="danger" type="button">Remove</x-button>
            <x-button small type="button" icon="search">Find</x-button>
            <x-button variant="primary" type="button" disabled>Not now</x-button>
        </div>
    </x-kit.part>

    <x-kit.part tag="field" testid="form" :usage="['field' => 'the operation\'s field', 'label' => 'its label', 'type' => 'text, email, number, date, select, textarea, checkbox, switch, file…', 'value' => 'what it holds', 'options' => 'a select\'s choices', 'hint' => 'the line under it', 'width' => 'short, medium, long or full', 'required' => 'marked required', 'disabled' => 'drawn disabled', 'noPermission' => 'disabled with the kit\'s sentence', 'form, faults, error' => 'its refusal', 'picture' => 'a picture field, with Take a picture', 'most' => 'several pictures', 'checked, mixed' => 'a checkbox\'s state', 'x-field.pictureRow' => 'one row of several pictures']" :pages="['Money', 'Events', 'People', 'Documents', 'Hardware']" more>
        <form method="post" action="{{ route('signOut') }}" novalidate data-mh-sign-out>
            @csrf
            <x-field field="name" id="sampleName" label="Name" width="long" autocomplete="name" hint="As it should appear on the badge." />
            <x-field field="email" id="sampleEmail" label="Email" type="email" width="long" value="someone@example" autocomplete="email" required :error="$refusal->fields['email'] ?? ''" />
            <x-field field="plan" id="samplePlan" label="Plan" type="select" :options="['' => 'Choose a plan', 'first' => 'First plan', 'second' => 'Second plan']" />
            <x-field field="note" id="sampleNote" label="Note" type="textarea" />
            <div class="mb-3">
                <x-field field="agree" id="sampleAgree" label="Send me the newsletter" type="checkbox" />
            </div>
            <x-button variant="primary" type="button">Save</x-button>
        </form>
        <div data-testid="fieldWidths">
            <h3 class="mh-kit-sample__title mt-3">Widths</h3>
            <x-field field="widthShort" id="sampleWidthShort" label="Short: a date" type="date" width="short" />
            <x-field field="widthMedium" id="sampleWidthMedium" label="Medium: a phone" type="tel" width="medium" />
            <x-field field="widthLong" id="sampleWidthLong" label="Long: an email address" type="email" width="long" hint="The hint wraps under the field at the form's width." />
            <x-field field="widthFull" id="sampleWidthFull" label="Full: a sentence" />
        </div>
        <div data-testid="pictureField">
            <h3 class="mh-kit-sample__title mt-3">A picture</h3>
            <x-field field="picture" id="samplePicture" label="Picture" type="file" :picture="\App\Enums\PictureField::ItemPicture" hint="A PNG, JPEG, GIF or WebP picture. Take a picture shows where the browser has a camera." testid="samplePicture" />
        </div>
    </x-kit.part>

    <x-kit.part tag="field-row" :usage="['slot' => 'two or three fields', 'testid' => 'its test id']" :pages="['Events', 'Hardware', 'Violations', 'Teaching', 'Join']" more>
        <x-field-row testid="sampleFieldRow">
            <x-field field="rowCity" id="sampleRowCity" label="City" width="medium" />
            <x-field field="rowRegion" id="sampleRowRegion" label="State or region" width="short" />
            <x-field field="rowPostalCode" id="sampleRowPostalCode" label="Postal code" width="short" />
        </x-field-row>
    </x-kit.part>

    <x-kit.part tag="choices" :usage="['name' => 'the field sent', 'label' => 'the question', 'choices' => 'each value and its words', 'value' => 'the one chosen', 'stacked' => 'rows one above the other', 'disabledChoices' => 'drawn disabled', 'hints' => 'a line under a choice', 'hint' => 'a line under the set', 'required, disabled' => 'the set\'s state', 'hideLabel' => 'the question heard alone']" :pages="['Events', 'Money', 'Documents', 'Memberships', 'Hardware']" more>
        <x-choices class="mb-3" name="reach" id="sampleReach" label="How to be reached" value="email" :choices="['email' => 'By email', 'text' => 'By text message']" />
        <x-choices name="reachStacked" id="sampleReachStacked" label="How to be reached" stacked :hide-label="false" value="email" :choices="['email' => 'By email', 'text' => 'By text message']" />
    </x-kit.part>

    <x-kit.part tag="pills-field" :usage="['field, name' => 'the field sent', 'label' => 'its legend', 'chosen' => 'each id, name and type', 'search' => 'the set\'s search page', 'addLabel' => 'the add control\'s words', 'shapes' => 'the fields each type sends', 'disabled, noPermission, unseen' => 'who may change it', 'x-pills-field.pill' => 'one pill']" :pages="['Shared', 'Courses']">
        <x-pills-field field="sampleCategoryIds" name="sampleCategoryIds" label="Categories" hint="Each added through a search by name." :chosen="[['id' => 'sampleWoodworking', 'name' => 'Woodworking'], ['id' => 'sampleSewing', 'name' => 'Sewing']]" :search="route('admin.picks.categories')" add-label="+ Add a category" testid="samplePills" />
        <x-pills-field field="samplePlaces" name="samplePlaces" label="Places" :chosen="[]" :search="route('admin.picks.places')" add-label="+ Add" testid="sampleEmptyPills" />
    </x-kit.part>

    <x-kit.part tag="time-before" :usage="['field' => 'the operation\'s field', 'label' => 'its label', 'hours' => 'what the record holds', 'form, faults' => 'its refusal', 'hint, noPermission, disabled' => 'as a field\'s']" :pages="['Shared']">
        <x-time-before form="sampleTimeBefore" :faults="$noFaults" field="sampleClosesBefore" label="Two days" :hours="48" hint="An amount and a unit, sent as whole hours." testid="sampleTimeBefore" />
        <x-time-before form="sampleTimeBefore" :faults="$noFaults" field="sampleCancelBefore" label="Five hours" :hours="5" testid="sampleTimeBeforeHours" />
    </x-kit.part>

    <x-kit.part tag="combobox" testid="comboboxPartsLink" :usage="['source' => 'the page that draws the rows', 'label' => 'its label', 'value' => 'a field of its form', 'chosen' => 'what the record holds', 'picks' => 'one or many', 'live' => 'a part it redraws', 'fewest' => 'letters before it asks', 'before' => 'none or rows', 'float' => 'its list over the page', 'x-combobox.rows' => 'the rows a source answers', 'x-combobox.row' => 'one row']" :pages="['Events', 'Hardware', 'Task lists', 'Courses', 'People']" more>
        <x-button :href="route('kit.combobox')">Combobox parts</x-button>
    </x-kit.part>

    <x-kit.part tag="repeater" :usage="['name' => 'the rows\' field', 'thing' => 'what + Add adds', 'rows' => 'the rows by place', 'blank' => 'an empty row\'s values', 'row' => 'the view of one row', 'with' => 'what that view takes', 'most, mostWords' => 'a limit', 'ordered' => 'Move up and Move down', 'columns' => 'drawn as a table', 'disabled' => 'why + Add is off', 'x-repeater.row' => 'one row with Remove']" :pages="['Events', 'Store', 'Teaching', 'Broadcasts', 'Money']" more>
        <form method="get" action="{{ $here }}" data-mh-page>
            <x-repeater name="sampleChildren" thing="child" :rows="[0 => []]" :blank="[]" row="public.events.childRow" :with="['faults' => $noFaults]" testid="sampleRepeaterRow" />
        </form>
    </x-kit.part>

    <x-kit.part tag="choose-file" :usage="['id' => 'the template\'s id', 'action' => 'where the file is sent', 'field' => 'the file\'s field', 'key' => 'the idempotency key', 'picture' => 'a picture field', 'accept' => 'the types taken']" :pages="['Violations']">
        <p class="mh-kit-part__line mb-0">A template beside an Add: with script, Add opens the file chooser and sends the file at once.</p>
        <x-choose-file id="sampleChooseFile" :action="$here" field="file" key="sampleChooseFileKey" />
    </x-kit.part>

    <x-kit.part tag="who-can-come" :usage="['form, faults' => 'its refusal', 'group' => 'who can come as read', 'readOnly' => 'words, not choices', 'course' => 'where they are changed']" :pages="['Events', 'Courses']">
        <x-who-can-come form="sampleWho" :faults="$noFaults" testid="sampleWhoCanCome" />
    </x-kit.part>

    <x-kit.part tag="modal-page" testid="modal" :usage="['title' => 'its h1', 'back' => 'Cancel\'s address', 'action, method' => 'the form\'s', 'save' => 'Save\'s words', 'line' => 'a line under the title', 'refusal' => 'the server\'s refusal', 'actions' => 'a second button', 'width' => 'reading or full', 'files' => 'sends a file', 'etag' => 'the record\'s version', 'readOnly' => 'no Save', 'operation' => 'Save disabled where the person may not']" :pages="['Money', 'Events', 'Onboarding', 'Teaching', 'People']" more>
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

    <x-kit.part tag="modal-header" :usage="['title' => 'the box\'s title', 'id' => 'the title\'s id', 'level' => 'its heading level', 'slot' => 'the line under it']" :pages="['Instructor pay', 'Events', 'Task lists', 'Courses', 'People']" more>
        <div class="mh-kit-sample"><x-modal-header title="Find a person" id="sampleModalHeader" level="3">Pick one from the roll.</x-modal-header></div>
    </x-kit.part>

    <x-kit.part tag="refusal" testid="refusalPart" :usage="['refusal' => 'the server\'s refusal', 'notice' => 'drawn at the page\'s top as a notice']" :pages="['Events', 'People', 'Store', 'Money', 'Registrations']" more>
        <x-refusal :refusal="$refusal" />
        <x-field field="email" id="sampleRefusedEmail" label="Email" type="email" width="long" value="someone@example" autocomplete="email" :error="$refusal->fields['email'] ?? ''" />
    </x-kit.part>

    <x-kit.part tag="admin.field-error" :usage="['field' => 'the field', 'id' => 'its id, which the field names']" :pages="['Hardware', 'Keys', 'Certifications', 'Roles']">
        <p class="mh-kit-part__line mb-0">Drawn under a field the last press's refusal names, as the email address above.</p>
    </x-kit.part>

    <x-kit.part tag="changed-since" :usage="['refusal' => 'the form\'s refusal', 'current' => 'the record\'s page now']" :pages="['Events', 'Documents', 'Certifications', 'Roles']">
        <x-changed-since :refusal="new \App\Support\Api\ShownRefusal('changedSinceRead', 'Someone changed this record since you opened it.', [])" :current="$here" />
    </x-kit.part>

    <x-kit.part tag="kept-fields" :usage="['values' => 'what the form typed']" :pages="['Certifications', 'Roles']">
        <p class="mh-kit-part__line mb-0">Hidden fields alone: nothing is seen.</p>
    </x-kit.part>

    <x-kit.part tag="confirm-action" testid="confirm" :usage="['label' => 'the opening button\'s words', 'title' => 'the question', 'slot' => 'what will happen', 'confirm' => 'the real button\'s words', 'action, method' => 'the form\'s', 'fields' => 'its hidden fields', 'tone' => 'danger by default', 'small' => 'a row\'s', 'item' => 'a line of More', 'target' => 'the parts its answer redraws', 'page' => 'answered as a page', 'open, opens' => 'drawn open', 'etag' => 'the record\'s version']" :pages="['Money', 'Events', 'People', 'Store', 'No shows']" more>
        <div class="btn-list mb-3">
            <x-confirm-action id="sampleConfirm" testid="sampleConfirm" label="Remove the sample" title="Remove the sample?" confirm="Remove" :action="route('kit.modal.save')" page>
                <x-slot:fields><input type="hidden" name="name" value="The sample"></x-slot:fields>
                <p>The sample is removed for good.</p>
            </x-confirm-action>
        </div>
        <div class="mh-kit-samples">
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Opened in place</h3>
                <x-confirm-action id="sampleConfirmOpen" testid="sampleConfirmOpen" level="4" label="End the role" title="End the role?" confirm="End it" :action="route('kit.modal.save')" open page>
                    <x-slot:fields><input type="hidden" name="name" value="The sample"></x-slot:fields>
                    <p class="mb-0">Sample Person loses what the role gives immediately.</p>
                </x-confirm-action>
            </div>
        </div>
    </x-kit.part>

    <x-kit.part tag="posting-act" :usage="['posting' => 'the posting', 'target' => 'the part its answer redraws', 'small' => 'a row\'s', 'step' => 'a step of the modal it stands in', 'when' => 'the page\'s own condition']" :pages="['Accounting postings', 'Payments', 'Instructor pay']">
        <p class="mh-kit-part__line">Retry and Post again work for a person who may retry a posting, and are drawn disabled for anyone else. Each press here is refused, since the samples are no postings.</p>
        <div class="mh-kit-samples">
            <div class="mh-kit-sample" id="samplePostingFailed" data-mh-part data-testid="samplePostingFailed">
                <h3 class="mh-kit-sample__title">Failed: Retry</h3>
                <x-posting-act :posting="$postings['failed']" target="samplePostingFailed" />
            </div>
            <div class="mh-kit-sample" id="samplePostingDeleted" data-mh-part data-testid="samplePostingDeleted">
                <h3 class="mh-kit-sample__title">Deleted in the books: Post again</h3>
                <x-posting-act :posting="$postings['deleted']" target="samplePostingDeleted" />
            </div>
            <div class="mh-kit-sample" id="samplePostingPosted" data-mh-part data-testid="samplePostingPosted">
                <h3 class="mh-kit-sample__title">Posted: nothing</h3>
                <x-posting-act :posting="$postings['posted']" target="samplePostingPosted" />
            </div>
            <div class="mh-kit-sample" id="samplePostingNotPermitted" data-mh-part data-testid="samplePostingNotPermitted">
                <h3 class="mh-kit-sample__title">For a person who may not retry</h3>
                <x-posting-act :posting="$postings['failed']" target="samplePostingNotPermitted" :when="false" />
            </div>
        </div>
    </x-kit.part>

    <x-kit.part tag="sign-in-form" :usage="['id' => 'the start of its fields\' ids', 'address' => 'put back in the address', 'returnTo' => 'where a sign-in comes back to', 'refusal' => 'the server\'s refusal', 'level' => 'the refusal\'s heading level', 'soft' => 'Sign in as the soft button']" :pages="['Sign in', 'Events']">
        <div class="mh-kit-sample"><x-sign-in-form id="sampleSignIn" testid="sampleSignIn" /></div>
    </x-kit.part>
</x-layouts.face>
