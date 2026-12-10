{{--
    One plugin interface inside its card on the Plugin interfaces page (show.blade.php): its facts, its doc
    comment whole, its methods with each typed object of a signature leading to the object's card, and its
    abilities. `$item` is the interface as the server answers it, and `$level` its card's heading level. A column of the abilities a method needs is
    drawn only where a method needs one.
--}}
@php
    use App\Support\Admin\PluginInterfaceWords as W;
    $objects = array_map(static fn ($object): string => $object->name, $interfaces->objects);
    $heading = 'h'.min(6, $level + 1);
    $needs = array_filter($item->methods, static fn ($method): bool => $method->ability !== null) !== [];
    $start = array_values(array_filter([$item->fake, $item->conformance]));
    $isObject = in_array($item->name, $objects, true);
@endphp
<x-facts class="mb-3" testid="interfaceFacts">
    <x-facts.fact label="Part of the server" :value="W::part($item->part)" />
    <x-facts.fact label="File" :value="$item->file" />
    <x-facts.fact label="Start from" :value="$start === [] ? 'None' : $start" />
    <x-facts.fact label="Design references" :value="$item->references === [] ? 'None' : implode(', ', $item->references)" />
</x-facts>
<p class="text-secondary"><code>{{ $item->className }}</code></p>
@foreach (W::paragraphs($item->summary) as $paragraph)
    <p>{{ $paragraph }}</p>
@endforeach
@if ($isObject)
    <p><a href="#{{ W::OBJECT_ANCHOR.$item->name }}">Its fields</a></p>
@endif
@if ($item->methods !== [])
    <{{ $heading }} class="h5 mt-4">Methods</{{ $heading }}>
    <x-table wide label="The methods of {{ $item->name }}" :headings="$needs ? ['Method', 'Signature', 'What it does', 'Needs the ability', 'Refusals'] : ['Method', 'Signature', 'What it does', 'Refusals']" :card="false" data-testid="methods">
        @foreach ($item->methods as $method)
            <tr>
                <td><code>{{ $method->name }}</code></td>
                <td>{{ W::signature($method->signature, [...$method->takes, ...$method->answers]) }}</td>
                <td>{{ $method->summary }}</td>
                @if ($needs)
                    <td>
                        @if ($method->ability === null)
                            —
                        @else
                            <code>{{ $method->ability }}</code>
                        @endif
                    </td>
                @endif
                <td>
                    @if ($method->refusals === [])
                        None
                    @else
                        <code>{{ implode(', ', $method->refusals) }}</code>
                    @endif
                </td>
            </tr>
        @endforeach
    </x-table>
@endif
@if ($item->role === \App\ApiClient\PluginInterfaceRole::Common || $item->role === \App\ApiClient\PluginInterfaceRole::Capability || $item->abilities !== [])
    <{{ $heading }} class="h5 mt-4">Abilities</{{ $heading }}>
    @if ($item->abilities === [])
        <x-empty testid="noAbilities">It has no optional abilities.</x-empty>
    @else
        <x-table label="The abilities of {{ $item->name }}" :headings="['Ability', 'What a plugin that declares it can do', 'Adds the interface']" :card="false" data-testid="abilities">
            @foreach ($item->abilities as $ability)
                <tr>
                    <td><code>{{ $ability->key }}</code></td>
                    <td>{{ $ability->summary }}</td>
                    <td>
                        @if ($ability->interface === null)
                            —
                        @else
                            <code>{{ $ability->interface }}</code>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-table>
    @endif
@endif
