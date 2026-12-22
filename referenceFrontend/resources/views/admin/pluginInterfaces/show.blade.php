{{--
    One of the server's plugin interfaces (App\Http\Controllers\Admin\PluginInterfaces\ShowPluginInterface),
    on a page of its own under the index (index.blade.php), which the head leads back to: the head names it,
    a capability by its key with its class and version under it, any other by its class with its version;
    then one card of the interface (interface.blade.php), and under The objects a card each
    (object.blade.php) of the objects `$objects` its methods take and answer and those they hold, which every
    typed object of a signature on the page leads to. Every word but the headings is the server's. No script.
--}}
@php
    use App\ApiClient\PluginInterfaceRole;
    use App\Http\Controllers\Admin\PluginInterfaces\ListPluginInterfaces;
    $capability = $item->role === PluginInterfaceRole::Capability;
    $title = $capability ? $item->id : $item->name;
    $version = $item->version === null ? null : 'version '.$item->version;
    $line = $capability ? $item->name.($version === null ? '' : ', '.$version) : ($version === null ? '' : ucfirst($version));
@endphp
<x-layouts.admin :title="$title">
    <x-page-header :title="$title" :back="route('admin.pluginInterfaces')" :back-label="ListPluginInterfaces::TITLE">{{ $line }}</x-page-header>

    <x-card title="The interface" id="interface-{{ $item->id }}" class="mb-3" testid="interfaceCard">
        @include('admin.pluginInterfaces.interface', ['item' => $item, 'level' => 2])
    </x-card>

    @if ($objects !== [])
        <h2 class="h3 mt-4 mb-3" id="objects">The objects</h2>
        @foreach ($objects as $object)
            @include('admin.pluginInterfaces.object', ['object' => $object])
        @endforeach
    @endif
</x-layouts.admin>
