{{--
    The server's plugin interfaces (App\Http\Controllers\Admin\PluginInterfaces\ShowPluginInterfaces), for
    someone writing a plugin: under the head a row of links to each section and each capability; how a
    plugin is written, with its manifest's fields and the services a manifest may name; what every plugin
    implements; the capabilities, as a table and then a card each; the interfaces a plugin implements beside
    its capability; the objects, a card each, which every signature on the page links to; and what the core
    hands a plugin. Every word but the headings and the lead paragraph is the server's. No script. An
    object's card says to a screen reader that it is an object, since an interface of what the core hands a
    plugin may bear the same name, and two landmarks are never named alike.
--}}
@php
    use App\ApiClient\PluginInterfaceRole;
    use App\Support\Admin\PluginInterfaceWords as W;
    $byRole = static fn (PluginInterfaceRole ...$roles): array => array_values(array_filter($interfaces->items, static fn ($item): bool => in_array($item->role, $roles, true)));
    $common = $byRole(PluginInterfaceRole::Common);
    $capabilities = $byRole(PluginInterfaceRole::Capability);
    $beside = $byRole(PluginInterfaceRole::Receiver, PluginInterfaceRole::Rule, PluginInterfaceRole::Declared);
    $context = $byRole(PluginInterfaceRole::Context);
    $links = [
        ['label' => 'Writing a plugin', 'href' => '#writingPlugin'],
        ['label' => 'Every plugin', 'href' => '#everyPlugin'],
        ['label' => 'Capabilities', 'href' => '#capabilities'],
    ];
    foreach ($capabilities as $item) {
        $links[] = ['label' => $item->id, 'href' => '#'.W::INTERFACE_ANCHOR.$item->id];
    }
    array_push($links,
        ['label' => 'Beside a capability', 'href' => '#besideCapability'],
        ['label' => 'Objects', 'href' => '#objects'],
        ['label' => 'What the core hands a plugin', 'href' => '#pluginContext'],
    );
@endphp
<x-layouts.admin title="Plugin interfaces">
    <x-page-header title="Plugin interfaces">The PHP interfaces a plugin of the server implements, and what each supports: read this to write a plugin. A plugin is a folder under <code>server/plugins</code> that connects one outside system to the core through one capability interface; the core calls the interface and never a product. Everything here is read from the server's code.</x-page-header>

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

    @foreach ($common as $item)
        <x-card title="Every plugin" id="everyPlugin" class="mb-3" testid="everyPluginCard">
            @include('admin.pluginInterfaces.interface', ['item' => $item, 'level' => 2])
        </x-card>
    @endforeach

    <x-card title="The capabilities" id="capabilities" class="mb-3" flush testid="capabilitiesCard">
        <x-table label="The capabilities" :headings="['Capability', 'Part of the server', 'Version', 'What it does']" data-testid="capabilities">
            @foreach ($capabilities as $item)
                <tr>
                    <td><a href="#{{ W::INTERFACE_ANCHOR.$item->id }}"><code>{{ $item->id }}</code></a></td>
                    <td>{{ W::part($item->part) }}</td>
                    <td>{{ $item->version ?? '—' }}</td>
                    <td>{{ W::firstSentence($item->summary) }}</td>
                </tr>
            @endforeach
        </x-table>
    </x-card>

    @foreach ($capabilities as $item)
        <x-card :title="$item->id" :id="W::INTERFACE_ANCHOR.$item->id" :subtitle="$item->name.($item->version === null ? '' : ', version '.$item->version)" :level="3" class="mb-3" testid="capabilityCard">
            @include('admin.pluginInterfaces.interface', ['item' => $item, 'level' => 3])
        </x-card>
    @endforeach

    <x-card title="Beside a capability" id="besideCapability" class="mb-3" flush testid="besideCard">
        <x-table label="The interfaces a plugin implements beside its capability" :headings="['Interface', 'Declared by', 'Version', 'What it does']" data-testid="beside">
            @foreach ($beside as $item)
                <tr>
                    <td><a href="#{{ W::INTERFACE_ANCHOR.$item->id }}"><code>{{ $item->name }}</code></a></td>
                    <td>{{ $item->declaredBy ?? '—' }}</td>
                    <td>{{ $item->version ?? '—' }}</td>
                    <td>{{ W::firstSentence($item->summary) }}</td>
                </tr>
            @endforeach
        </x-table>
    </x-card>

    @foreach ($beside as $item)
        <x-card :title="$item->name" :id="W::INTERFACE_ANCHOR.$item->id" :subtitle="$item->version === null ? null : 'Version '.$item->version" :level="3" class="mb-3" testid="besideInterfaceCard">
            @include('admin.pluginInterfaces.interface', ['item' => $item, 'level' => 3])
        </x-card>
    @endforeach

    <h2 class="h3 mt-4 mb-3" id="objects">The objects</h2>
    @foreach ($interfaces->objects as $object)
        <x-card :title="new \Illuminate\Support\HtmlString(e($object->name).'<span class=visually-hidden>, an object</span>')" :id="W::OBJECT_ANCHOR.$object->name" :level="3" class="mb-3" testid="objectCard">
            <x-slot:actions><x-status data-testid="objectType">{{ W::objectType($object->type) }}</x-status></x-slot:actions>
            <p class="text-secondary"><code>{{ $object->className }}</code></p>
            @foreach (W::paragraphs($object->summary) as $paragraph)
                <p>{{ $paragraph }}</p>
            @endforeach
            @if ($object->fields !== [])
                <x-table label="The fields of {{ $object->name }}" :headings="['Field', 'Type', 'What it holds', 'Required']" :card="false" data-testid="objectFields">
                    @foreach ($object->fields as $field)
                        <tr>
                            <td><code>{{ $field->name }}</code></td>
                            <td><code>{{ $field->type }}</code></td>
                            <td>{{ $field->summary }}</td>
                            <td>{{ $field->required ? 'Yes' : 'No' }}</td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            @if ($object->constructors !== [])
                <x-table wide label="How {{ $object->name }} is made" :headings="['Made by', 'Signature', 'What it does']" :card="false" data-testid="objectConstructors">
                    @foreach ($object->constructors as $method)
                        <tr>
                            <td><code>{{ $method->name }}</code></td>
                            <td>{{ W::signature($method->signature, []) }}</td>
                            <td>{{ $method->summary }}</td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            @if ($object->constants !== [])
                <x-table label="The constants of {{ $object->name }}" :headings="['Constant', 'Value', 'What it is']" :card="false" data-testid="objectConstants">
                    @foreach ($object->constants as $constant)
                        <tr>
                            <td><code>{{ $constant->name }}</code></td>
                            <td><code>{{ $constant->value }}</code></td>
                            <td>{{ $constant->summary }}</td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
        </x-card>
    @endforeach

    <x-card title="What the core hands a plugin" id="pluginContext" class="mb-3" flush testid="contextCard">
        <x-table label="What the core hands a plugin" :headings="['Interface', 'What it gives']" data-testid="context">
            @foreach ($context as $item)
                <tr>
                    <td><a href="#{{ W::INTERFACE_ANCHOR.$item->id }}"><code>{{ $item->name }}</code></a></td>
                    <td>{{ W::firstSentence($item->summary) }}</td>
                </tr>
            @endforeach
        </x-table>
    </x-card>

    @foreach ($context as $item)
        <x-card :title="$item->name" :id="W::INTERFACE_ANCHOR.$item->id" :level="3" class="mb-3" testid="contextInterfaceCard">
            @include('admin.pluginInterfaces.interface', ['item' => $item, 'level' => 3])
        </x-card>
    @endforeach
</x-layouts.admin>
