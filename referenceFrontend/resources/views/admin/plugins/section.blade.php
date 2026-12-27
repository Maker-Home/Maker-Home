{{--
    A section of a plugin's page that one of its actions opens, as a page of its own (INT-6). A form of five
    fields or fewer with no secret is the kit's modal page, which the dialog shows: its fields, the server's
    refusal, and one Save in its action's words, drawn disabled with the kit's sentence or the plugin's reason
    where the person may not use it. A larger form, or one that holds a secret, is a page of the admin
    screens, sent as a page. A table is a page to read in the dialog: a page of its rows, its pages and Close.
    $section is the section, $actionKey the idempotency key its action sends, $cursorAt a cursor's address.
--}}
@php
    use App\Http\Controllers\Admin\Plugins\InvokePluginAction;
    use App\Support\Admin\IdempotencyKeys;
    use App\Support\Admin\Lists\ListUrl;
    use App\Support\Kit\NoPermission;
    $form = $section->form;
    $action = $form?->action;
    $refusal = $action === null ? null : $formFaults->refusalFor(InvokePluginAction::form($action->key));
    $inDialog = $form !== null && count($form->fields) <= 5 && ! array_any($form->fields, static fn ($field): bool => $field->secret);
    $actionKeys = $action === null ? [] : [$action->key => $actionKey];
@endphp
@if ($form !== null && $inDialog)
    <x-layouts.admin :title="$section->title ?? $action->label">
        <x-modal-page :title="$section->title ?? $action->label" :back="$back" :action="route('admin.plugins.invoke', ['pluginId' => $pluginId, 'sectionKey' => $section->key, ...$kept])" :save="$action->label" :refusal="$refusal"
                      operation="invokePluginAction" :when="$action->mayInvoke && $action->enabled" :save-disabled="$action->mayInvoke && ! $action->enabled ? $action->disabledReason : null" :testid="'pluginForm-'.$section->key">
            <input type="hidden" name="action" value="{{ $action->key }}">
            <input type="hidden" name="{{ InvokePluginAction::FORM_SENT }}" value="1">
            <input type="hidden" name="{{ InvokePluginAction::OWN_PAGE }}" value="1">
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $actionKey }}">
            @isset($kept[ListUrl::FIELD])<input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">@endisset
            @include('admin.plugins.sections.formFields', ['fields' => $form->fields, 'refusal' => $refusal])
        </x-modal-page>
    </x-layouts.admin>
@elseif ($form !== null)
    <x-layouts.admin :title="$section->title ?? $action->label">
        <x-page-header :title="$section->title ?? $action->label" />
        <x-card>
            @include('admin.plugins.sections.ownFormBody', ['ownPage' => true])
        </x-card>
    </x-layouts.admin>
@elseif ($section->table !== null)
    @php($table = $section->table)
    <x-layouts.admin :title="$section->title ?? 'Table'">
        <x-modal-page :title="$section->title ?? 'Table'" :back="$back" read-only width="full" :testid="'pluginTable-'.$section->key">
            <div id="pluginSectionRows" data-mh-part>
                @include('admin.plugins.sections.ownTable', ['pager' => false])
                <x-pager :list="$table" :first="$table->previousCursor === null ? null : route('admin.plugins.section', ['pluginId' => $pluginId, 'sectionKey' => $section->key, ...$kept])" :previous="$cursorAt($table->previousCursor)" :next="$cursorAt($table->nextCursor)" :label="'Pages of '.lcfirst($section->title ?? 'the table')" target="pluginSectionRows" />
            </div>
        </x-modal-page>
    </x-layouts.admin>
@else
    <x-layouts.admin :title="$section->title ?? 'Plugin'">
        <x-page-header :title="$section->title ?? 'Plugin'" />
        <x-empty testid="pluginSectionNotShown">This part of the plugin's page is shown on the plugin's page.</x-empty>
    </x-layouts.admin>
@endif
