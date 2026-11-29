{{--
    The organization's own profile fields (App\Http\Controllers\Admin\ProfileFields\ListProfileFields,
    MEM-13): each field's name, key, type, who sees a value, the website directory and how many people
    have a value (valueCount, which the API counts for a person who manages the fields alone). $fields is a
    page of the API's list and $cursor the page's cursor. Each field's name leads to its page, carrying the
    list's address ($from), so the page steps through the list. New field leads to its page, drawn disabled
    where the person may not make a field (createProfileField); the list itself is public. On a phone the
    table is a stack of blocks.
--}}
@use('App\Support\Admin\ProfileFieldWords')
<x-layouts.admin title="Profile fields">
    <x-page-header title="Profile fields">
        {{ ProfileFieldWords::LINE }}
        <x-slot:actions>
            <x-button variant="primary" :href="route('admin.profileFields.create')" testid="newProfileField" operation="createProfileField">New field</x-button>
        </x-slot:actions>
    </x-page-header>
    <section id="profileFieldsList" data-mh-part class="card" aria-labelledby="profileFieldsTitle" data-testid="profileFields">
        <div class="card-header"><h2 class="card-title" id="profileFieldsTitle">Fields in use</h2></div>
        @if ($fields->items === [])
            <div class="card-body">
                <x-empty testid="noProfileFields">
                    {{ ProfileFieldWords::EMPTY }}
                    <x-slot:action>
                        <x-button variant="primary" :href="route('admin.profileFields.create')" testid="newProfileFieldEmpty" operation="createProfileField">New field</x-button>
                    </x-slot:action>
                </x-empty>
            </div>
        @else
            <x-table label="Fields in use" :headings="['Name', 'Key', 'Type', 'Visible to', 'Website directory', 'Values']">
                @foreach ($fields->items as $field)
                    <tr data-testid="profileField">
                        <td><a href="{{ route('admin.profileFields.show', ['profileFieldKey' => $field->key, ...$from]) }}">{{ $field->name }}</a></td>
                        <td><code>{{ $field->key }}</code></td>
                        <td>{{ ProfileFieldWords::type($field) }}</td>
                        <td>{{ ProfileFieldWords::visibleTo($field) }}</td>
                        <td>{{ ProfileFieldWords::websiteDirectory($field) }}</td>
                        <td>{{ ProfileFieldWords::values($field) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager :list="$fields" target="profileFieldsList" footer :first="$cursor !== null ? route('admin.profileFields.index') : null" :previous="$fields->previousCursor !== null ? route('admin.profileFields.index', ['cursor' => $fields->previousCursor]) : null" :next="$fields->nextCursor !== null ? route('admin.profileFields.index', ['cursor' => $fields->nextCursor]) : null" label="Pages of the profile fields" />
    </section>
</x-layouts.admin>
