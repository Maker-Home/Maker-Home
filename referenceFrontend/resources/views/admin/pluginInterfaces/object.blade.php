{{--
    One object's card on the page of a plugin interface (show.blade.php): its use, its class, its doc comment,
    its fields, how it is made and its constants. `$object` is the object as the server answers it. Its title
    says to a screen reader that it is an object, since an interface of what the core hands a plugin may bear
    the same name, and two landmarks are never named alike.
--}}
@php
    use App\Support\Admin\PluginInterfaceWords as W;
@endphp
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
