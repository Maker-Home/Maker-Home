{{--
    The page form (App\Http\Controllers\Admin\Pages\PageForm, CNT-1): $page is the page changed, as it
    stands, or null for a new one; $input what the form holds (PageInput). It asks the title; the text,
    with the marks it may use listed under it; and who can see it, a choice of the audiences, with the
    plan or the role for one that names one ($choices: each list by id, or its refusal; formFits.js shows
    only the list the choice takes, and with script off both show). A page changed lists its files, each
    with the mark that puts it in the text. Preview sends the form to be drawn again with $preview, the
    text as members will see it (admin.pages.body), above the fields. The form carries $idempotencyKey,
    so a second press creates no second page and publishes no second version; a change carries
    $fromVersion, the version it was drawn from. A form's own page (<x-modal-page>), which the list or the page opens in a modal.
--}}
@use('App\Http\Controllers\Admin\Pages\PageForm')
@use('App\Http\Controllers\Admin\Pages\PageInput')
@use('App\Http\Controllers\Admin\Pages\PageWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Api\ShownRefusal')
@php
    $form = PageForm::FORM;
    $title = $page === null ? 'Create page' : 'Edit '.$page->title;
    $typed = $faults->form === $form;
    $chosen = $typed ? (string) old(PageInput::AUDIENCE, $input->audience) : $input->audience;
    $planChosen = $typed ? (string) old(PageInput::PLAN, $input->planId) : $input->planId;
    $roleChosen = $typed ? (string) old(PageInput::ROLE, $input->roleId) : $input->roleId;
    $audienceFault = $faults->fieldFor($form, PageInput::AUDIENCE);
    $recordFault = $faults->fieldFor($form, PageInput::RECORD_FIELD);
    $address = static fn (string $fileId): string => $page === null ? '' : route('admin.pages.file', ['pageId' => $page->id, 'pageFileId' => $fileId]);
    $lists = [
        PageInput::PLAN => ['label' => 'Plan', 'set' => 'onPlan', 'choices' => $choices['plans'], 'chosen' => $planChosen, 'now' => 'The plan it is for now'],
        PageInput::ROLE => ['label' => 'Role', 'set' => 'roleHolders', 'choices' => $choices['roles'], 'chosen' => $roleChosen, 'now' => 'The role it is for now'],
    ];
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="$title" id="pageForm" testid="pageForm" :save="$page === null ? 'Create page' : 'Save'" :method="$page === null ? 'post' : 'patch'"
                  :back="$page === null ? route('admin.pages.index') : route('admin.pages.show', ['pageId' => $page->id])"
                  :action="$page === null ? route('admin.pages.store') : route('admin.pages.change', ['pageId' => $page->id])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>{{ $page === null ? 'It is kept as version 1. Its files are added from its page once it is created.' : 'Saving keeps the page as version '.($page->version + 1).'. Every earlier version is kept.' }}</x-slot:line>
        @if ($preview !== null)
            <section class="card mb-3" aria-labelledby="pagePreviewTitle" data-testid="pagePreview">
                <div class="card-header"><h2 class="card-title" id="pagePreviewTitle">Preview: {{ $input->title }}</h2></div>
                <div class="card-body">
                    @include('admin.pages.body', ['blocks' => $preview, 'files' => $files, 'address' => $address])
                </div>
            </section>
        @endif
        @if ($idempotencyKey !== null)
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @endif
        @if ($fromVersion !== null)
            <input type="hidden" name="{{ PageInput::FROM_VERSION }}" value="{{ $fromVersion }}">
        @endif
        @include('admin.shared.field', ['form' => $form, 'field' => PageInput::TITLE, 'name' => PageInput::TITLE, 'label' => 'Title', 'required' => true, 'autocomplete' => 'off', 'value' => $input->title])
        @include('admin.shared.field', ['form' => $form, 'field' => PageInput::BODY, 'name' => PageInput::BODY, 'label' => 'Body', 'type' => 'textarea', 'rows' => 14, 'value' => $input->body,
            'hint' => 'Plain text with the marks below. Everything else shows exactly as typed, a tag or a script included. It may be empty.'])
        <ul class="form-hint mb-3" aria-label="Marks the body may use" data-testid="pageMarks">
            <li><code># Heading</code>, <code>## Heading</code> or <code>### Heading</code> at the start of a line: a heading.</li>
            <li><code>- Item</code> at the start of a line: an item of a list.</li>
            <li><code>*text*</code>: emphasis.</li>
            <li><code>[text](https://example.org)</code>: a link. Only http, https and mailto addresses make a link.</li>
            <li><code>[text](file:id)</code>: a link that saves a file of the page, and <code>![text](file:id)</code>: a picture of the page.</li>
        </ul>
        @if ($page !== null && ($page->files ?? []) !== [])
            <div class="mb-3" data-testid="formFiles">
                <div class="form-label">Its files, with the mark for each</div>
                <ul class="list-unstyled mb-0">
                    @foreach ($page->files ?? [] as $file)
                        <li>{{ $file->name }}: <code>{{ PageWords::mark($file->id, $file->name, $file->type) }}</code></li>
                    @endforeach
                </ul>
            </div>
        @endif
        <fieldset class="mb-3">
            <legend class="form-label required">Who can see it</legend>
            @foreach (PageWords::AUDIENCES as $value => $label)
                <label class="form-check">
                    <input @class(['form-check-input', 'is-invalid' => $audienceFault !== null]) type="radio" name="{{ PageInput::AUDIENCE }}" value="{{ $value }}" @checked($chosen === $value)>
                    <span class="form-check-label">{{ $label }}</span>
                </label>
            @endforeach
            <div class="form-hint">Everyone means anyone, signed in or not. A member who is not in the audience is told who the page is for.</div>
            @if ($audienceFault !== null)
                <div class="invalid-feedback d-block">{{ $audienceFault }}</div>
            @endif
        </fieldset>
        @foreach ($lists as $field => $list)
            <div class="mb-3" data-mh-shown-when="{{ PageInput::AUDIENCE }}:{{ $list['set'] }}">
                <label class="form-label" for="{{ $form }}-{{ $field }}">{{ $list['label'] }}</label>
                @if ($list['choices'] instanceof ShownRefusal)
                    <x-refusal :refusal="$list['choices']" />
                    @if ($list['chosen'] !== '')
                        <input type="hidden" name="{{ $field }}" value="{{ $list['chosen'] }}">
                    @endif
                @else
                    <select @class(['form-select', 'is-invalid' => $recordFault !== null && $chosen === $list['set']]) id="{{ $form }}-{{ $field }}" name="{{ $field }}">
                        <option value="">Choose one</option>
                        @if ($list['chosen'] !== '' && ! array_key_exists($list['chosen'], $list['choices']))
                            <option value="{{ $list['chosen'] }}" selected>{{ $list['now'] }}</option>
                        @endif
                        @foreach ($list['choices'] as $recordId => $name)
                            <option value="{{ $recordId }}" @selected($list['chosen'] === (string) $recordId)>{{ $name }}</option>
                        @endforeach
                    </select>
                    @if ($recordFault !== null && $chosen === $list['set'])
                        <div class="invalid-feedback">{{ $recordFault }}</div>
                    @endif
                @endif
            </div>
        @endforeach
        <div class="mb-3">
            <button type="submit" class="btn btn-outline-secondary" name="{{ PageInput::PREVIEW }}" value="1" data-testid="preview">Preview</button>
        </div>
    </x-modal-page>
</x-layouts.admin>
