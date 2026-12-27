{{--
    One action a plugin offers on its page (INT-6). It is drawn disabled, never left out, where the person
    may not use the plugin's actions or lacks the permission the action names, with the kit's sentence, and
    where the plugin does not offer it now, with the plugin's reason. One that opens a section is a link to
    that section's own page, which the dialog shows where it is a form of five fields or fewer with no
    secret, or a table, and which is a page of its own otherwise. One that asks an "are you sure" asks it
    first. Any other is a press that acts at once and redraws the plugin's sections. Each sends the
    idempotency key the page drew for it ($actionKeys).
--}}
@php
    use App\Support\Admin\IdempotencyKeys;
    use App\Support\Admin\Lists\ListUrl;
    use App\Support\Admin\PluginPage;
    use App\Support\Kit\NoPermission;
    $opens = $action->opens === null ? null : PluginPage::find($plugin, $action->opens);
    $inDialog = $opens !== null && ($opens->form === null || (count($opens->form->fields) <= 5 && ! array_any($opens->form->fields, static fn ($field): bool => $field->secret)));
    $testid = 'pluginAction-'.$action->key;
@endphp
<x-permitted-action operation="invokePluginAction" :when="$action->mayInvoke && $action->enabled" :label="$action->label" :testid="$testid" :words="$action->mayInvoke ? ($action->disabledReason ?? NoPermission::WORDS) : NoPermission::WORDS">
    @if ($opens !== null && $inDialog)
        <x-button :href="route('admin.plugins.section', ['pluginId' => $plugin->id, 'sectionKey' => $opens->key, ...$kept])" modal :target="\App\Http\Controllers\Admin\Plugins\ShowPlugin::SECTIONS" :testid="$testid">{{ $action->label }}</x-button>
    @elseif ($opens !== null)
        <x-button :href="route('admin.plugins.section', ['pluginId' => $plugin->id, 'sectionKey' => $opens->key, ...$kept])" :testid="$testid">{{ $action->label }}</x-button>
    @elseif ($action->confirm !== null)
        <x-confirm-action :id="'pluginConfirm-'.$action->key" :testid="$testid" :label="$action->label" :title="$action->confirm" :confirm="$action->label"
                          :action="route('admin.plugins.invoke', ['pluginId' => $plugin->id, 'sectionKey' => $section->key, ...$kept])" :target="\App\Http\Controllers\Admin\Plugins\ShowPlugin::SECTIONS">
            <x-slot:fields>
                <input type="hidden" name="action" value="{{ $action->key }}">
                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $actionKeys[$action->key] ?? '' }}">
                @isset($kept[ListUrl::FIELD])<input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">@endisset
            </x-slot:fields>
            <p class="mb-0 text-secondary">You will be asked to confirm it is you.</p>
        </x-confirm-action>
    @else
        <form method="post" action="{{ route('admin.plugins.invoke', ['pluginId' => $plugin->id, 'sectionKey' => $section->key, ...$kept]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Plugins\ShowPlugin::SECTIONS }}" data-testid="{{ $testid }}">
            @csrf
            <input type="hidden" name="action" value="{{ $action->key }}">
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $actionKeys[$action->key] ?? '' }}">
            @isset($kept[ListUrl::FIELD])<input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">@endisset
            <x-button :testid="$testid">{{ $action->label }}</x-button>
        </form>
    @endif
</x-permitted-action>
