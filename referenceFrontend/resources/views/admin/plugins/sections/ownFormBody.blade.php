{{--
    A form a plugin describes (INT-6), whose Save presses its one action: the action, the mark that it
    sends the form, the idempotency key the page drew for it ($actionKeys), where the plugin's page was
    opened from, the form's refusal in the server's words, its fields by their types, and its Save in the
    action's words, drawn disabled where the person may not press it, with the kit's sentence or the
    plugin's reason. It is sent in place and redraws the plugin's sections, and as a page where it holds a
    secret or stands on its own page ($ownPage), which a refusal then comes back to.
--}}
@php
    use App\Http\Controllers\Admin\Plugins\InvokePluginAction;
    use App\Support\Admin\IdempotencyKeys;
    use App\Support\Admin\Lists\ListUrl;
    use App\Support\Kit\NoPermission;
    $action = $section->form->action;
    $refusal = $formFaults->refusalFor(InvokePluginAction::form($action->key));
    $asPage = $ownPage || array_any($section->form->fields, static fn ($field): bool => $field->secret);
@endphp
<form method="post" action="{{ route('admin.plugins.invoke', ['pluginId' => $pluginId, 'sectionKey' => $section->key, ...$kept]) }}" @if ($asPage) data-mh-page @else data-mh-target="{{ \App\Http\Controllers\Admin\Plugins\ShowPlugin::SECTIONS }}" @endif data-testid="pluginForm-{{ $section->key }}" novalidate>
    @csrf
    <input type="hidden" name="action" value="{{ $action->key }}">
    <input type="hidden" name="{{ InvokePluginAction::FORM_SENT }}" value="1">
    @if ($ownPage)
        <input type="hidden" name="{{ InvokePluginAction::OWN_PAGE }}" value="1">
    @endif
    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $actionKeys[$action->key] ?? '' }}">
    @isset($kept[ListUrl::FIELD])<input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">@endisset
    @if ($refusal !== null)
        <div class="mb-3" data-testid="pluginFormRefused"><x-refusal :refusal="$refusal" /></div>
    @endif
    @include('admin.plugins.sections.formFields', ['fields' => $section->form->fields, 'refusal' => $refusal])
    <div class="btn-list">
        <x-permitted-action operation="invokePluginAction" :when="$action->mayInvoke && $action->enabled" :label="$action->label" :testid="'pluginAction-'.$action->key" :words="$action->mayInvoke ? ($action->disabledReason ?? NoPermission::WORDS) : NoPermission::WORDS">
            <x-button variant="primary" :testid="'pluginAction-'.$action->key">{{ $action->label }}</x-button>
        </x-permitted-action>
        @if ($ownPage)
            <x-button variant="link" :href="route('admin.plugins.show', ['pluginId' => $pluginId, ...$kept])">Cancel</x-button>
        @endif
    </div>
</form>
