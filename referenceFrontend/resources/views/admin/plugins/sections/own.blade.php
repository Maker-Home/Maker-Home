{{--
    The sections a plugin describes of its page (INT-6), in the API's order, a part of the page
    (#pluginSections) that a press of one of its actions redraws. Each is drawn by its type with the kit's
    components: a text by the documents' own renderer, a table a page at a time, a form, a row of actions,
    and facts. A section one of its actions opens is drawn only where the action opens it, and a type this
    frontend does not know is passed over. $own are the sections, $opened the keys of those an action opens,
    $actionKeys the idempotency key each action sends, and $actionDone the plugin's sentence of the press
    just done, drawn at their head.
--}}
@php
    use App\ApiClient\PluginSectionType;
@endphp
<div id="pluginSections" data-mh-part>
    @if ($actionDone !== null)
        <x-alert tone="success" data-testid="pluginActionDone">{{ $actionDone }}</x-alert>
    @endif
    @foreach ($own as $section)
        @continue(in_array($section->key, $opened, true))
        @if ($section->type === PluginSectionType::Text && $section->text !== null)
            @include('admin.plugins.sections.ownText')
        @elseif ($section->type === PluginSectionType::Facts && $section->facts !== null)
            @include('admin.plugins.sections.facts', ['facts' => $section->facts->lines, 'factsId' => 'pluginSection-'.$section->key, 'factsTitle' => $section->title ?? 'Facts'])
        @elseif ($section->type === PluginSectionType::Actions && $section->actions !== null)
            @include('admin.plugins.sections.ownActions')
        @elseif ($section->type === PluginSectionType::Form && $section->form !== null)
            @include('admin.plugins.sections.ownForm', ['pluginId' => $plugin->id])
        @elseif ($section->type === PluginSectionType::Table && $section->table !== null)
            <x-record-section :id="'pluginSection-'.$section->key" :title="$section->title ?? 'Table'" card flush testid="pluginTable">
                @include('admin.plugins.sections.ownTable', ['pager' => true, 'pluginId' => $plugin->id])
            </x-record-section>
        @endif
    @endforeach
</div>
