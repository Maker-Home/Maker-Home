{{--
    The index of the server's plugin interfaces (App\Http\Controllers\Admin\PluginInterfaces\ListPluginInterfaces),
    for someone writing a plugin: under the head a row of links to each section; how a plugin is written,
    with its manifest's fields and the services a manifest may name; then what every plugin implements, the
    capabilities, the interfaces a plugin implements beside its capability, and what the core hands a plugin,
    each a table whose first column leads to the interface's own page (show.blade.php), with the part of the
    server that calls it, its version and its first sentence. A capability is named by its key, the others by
    their class. Every word but the headings and the lead paragraph is the server's. No script.
--}}
@php
    use App\ApiClient\PluginInterfaceRole;
    use App\Support\Admin\PluginInterfaceWords as W;
    $byRole = static fn (PluginInterfaceRole ...$roles): array => array_values(array_filter($interfaces->items, static fn ($item): bool => in_array($item->role, $roles, true)));
    $groups = [
        ['id' => 'everyPlugin', 'title' => 'Every plugin', 'label' => 'What every plugin implements', 'testid' => 'everyPlugin', 'items' => $byRole(PluginInterfaceRole::Common), 'declared' => false],
        ['id' => 'capabilities', 'title' => 'The capabilities', 'label' => 'The capabilities', 'testid' => 'capabilities', 'items' => $byRole(PluginInterfaceRole::Capability), 'declared' => false],
        ['id' => 'besideCapability', 'title' => 'Beside a capability', 'label' => 'The interfaces a plugin implements beside its capability', 'testid' => 'beside', 'items' => $byRole(PluginInterfaceRole::Receiver, PluginInterfaceRole::Rule, PluginInterfaceRole::Declared), 'declared' => true],
        ['id' => 'pluginContext', 'title' => 'What the core hands a plugin', 'label' => 'What the core hands a plugin', 'testid' => 'context', 'items' => $byRole(PluginInterfaceRole::Context), 'declared' => false],
    ];
    $links = [['label' => 'Writing a plugin', 'href' => '#writingPlugin'], ...array_map(static fn (array $group): array => ['label' => $group['title'], 'href' => '#'.$group['id']], $groups)];
@endphp
<x-layouts.admin :title="\App\Http\Controllers\Admin\PluginInterfaces\ListPluginInterfaces::TITLE">
    <x-page-header :title="\App\Http\Controllers\Admin\PluginInterfaces\ListPluginInterfaces::TITLE">The PHP interfaces a plugin of the server implements, and what each supports: read this to write a plugin. A plugin is a folder under <code>server/plugins</code> that connects one outside system to the core through one capability interface; the core calls the interface and never a product. Everything here is read from the server's code.</x-page-header>

    <nav class="mb-3" aria-label="Sections of this page" data-testid="sectionLinks">
        <ul class="list-inline mb-0">
            @foreach ($links as $link)
                <li class="list-inline-item"><a href="{{ $link['href'] }}">{{ $link['label'] }}</a></li>
            @endforeach
        </ul>
    </nav>

    <x-card title="Writing a plugin" id="writingPlugin" class="mb-3" testid="writingPluginCard">
        <ol data-testid="steps">
            @foreach ($interfaces->steps as $step)
                <li>{{ $step }}</li>
            @endforeach
        </ol>
        <h3 class="h4 mt-4" id="manifestTitle">The manifest</h3>
        <x-table label="The fields of the manifest" :headings="['Field', 'Meaning', 'Required']" :card="false" data-testid="manifestFields">
            @foreach ($interfaces->manifestFields as $field)
                <tr>
                    <td><code>{{ $field->name }}</code></td>
                    <td>{{ $field->summary }}</td>
                    <td>{{ $field->required ? 'Yes' : 'No' }}</td>
                </tr>
            @endforeach
        </x-table>
        <h3 class="h4 mt-4" id="servicesTitle">The services a manifest may name</h3>
        <ul class="mb-0" data-testid="allowedServices">
            @foreach ($interfaces->allowedServices as $service)
                <li><code>{{ $service }}</code></li>
            @endforeach
        </ul>
    </x-card>

    @foreach ($groups as $group)
        <x-card :title="$group['title']" :id="$group['id']" class="mb-3" flush :testid="$group['testid'].'Card'">
            <x-table :label="$group['label']" :headings="$group['declared'] ? ['Interface', 'Declared by', 'Part of the server', 'Version', 'What it does'] : ['Interface', 'Part of the server', 'Version', 'What it does']" :data-testid="$group['testid']">
                @foreach ($group['items'] as $item)
                    <tr data-testid="interfaceRow">
                        <td><a href="{{ route('admin.pluginInterfaces.show', ['pluginInterfaceId' => $item->id]) }}"><code>{{ $item->role === PluginInterfaceRole::Capability ? $item->id : $item->name }}</code></a></td>
                        @if ($group['declared'])
                            <td>{{ $item->declaredBy ?? '—' }}</td>
                        @endif
                        <td>{{ W::part($item->part) }}</td>
                        <td>{{ $item->version ?? '—' }}</td>
                        <td>{{ W::firstSentence($item->summary) }}</td>
                    </tr>
                @endforeach
            </x-table>
        </x-card>
    @endforeach
</x-layouts.admin>
