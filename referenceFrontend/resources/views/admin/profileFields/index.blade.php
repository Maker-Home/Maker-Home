{{--
    The organization's own profile fields (App\Http\Controllers\Admin\ProfileFields\ListProfileFields,
    MEM-13): each field's name, key, type, who sees a value, the website directory and how many people
    have a value (valueCount, which the API counts for a person who manages the fields alone). $fields is a
    page of the API's list and $cursor the page's cursor. New field, Edit and Delete are each drawn
    disabled where the person may not make its call (createProfileField, changeProfileField,
    retireProfileField), and the list itself is public. New field and Edit open their form's own page in a modal; Delete
    is an "are you sure" box that opens in place with script off, saying how many values it removes and
    carrying the field's name for the sentence that says it was deleted. On a phone the table is a stack of blocks. The list is the part
    #profileFieldsList: New field's and Edit's saves and Delete redraw it in place, Delete's refusal drawn
    at its top.
--}}
@use('App\Http\Controllers\Admin\ProfileFields\RetireProfileField')
@use('App\Support\Admin\ProfileFieldWords')
@use('App\Support\Admin\RecordTags')
<x-layouts.admin title="Profile fields">
    <x-page-header title="Profile fields">
        {{ ProfileFieldWords::LINE }}
        <x-slot:actions>
            <x-permitted-action operation="createProfileField" label="New field" testid="newProfileField">
                <a class="btn btn-primary" href="{{ route('admin.profileFields.create') }}" data-mh-modal data-mh-target="profileFieldsList" data-testid="newProfileField">New field</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    <section id="profileFieldsList" data-mh-part class="card" aria-labelledby="profileFieldsTitle" data-testid="profileFields">
        <div class="card-header"><h2 class="card-title" id="profileFieldsTitle">Fields in use</h2></div>
        @if ($faults->refusalFor(RetireProfileField::FORM) !== null)
            <div class="card-body pb-0" data-testid="retireRefused"><x-refusal :refusal="$faults->refusalFor(RetireProfileField::FORM)" /></div>
        @endif
        @if ($fields->items === [])
            <div class="card-body">
                <x-empty testid="noProfileFields">
                    {{ ProfileFieldWords::EMPTY }}
                    <x-slot:action>
                        <x-permitted-action operation="createProfileField" label="New field" testid="newProfileFieldEmpty">
                            <a class="btn btn-primary" href="{{ route('admin.profileFields.create') }}" data-mh-modal data-mh-target="profileFieldsList" data-testid="newProfileFieldEmpty">New field</a>
                        </x-permitted-action>
                    </x-slot:action>
                </x-empty>
            </div>
        @else
            <x-table label="Fields in use" :headings="['Name', 'Key', 'Type', 'Visible to', 'Website directory', 'Values', 'Actions']" :actions="true">
                @foreach ($fields->items as $field)
                    <tr data-testid="profileField">
                        <td>{{ $field->name }}</td>
                        <td><code>{{ $field->key }}</code></td>
                        <td>{{ ProfileFieldWords::type($field) }}</td>
                        <td>{{ ProfileFieldWords::visibleTo($field) }}</td>
                        <td>{{ ProfileFieldWords::websiteDirectory($field) }}</td>
                        <td>{{ ProfileFieldWords::values($field) }}</td>
                        <td>
                            <div class="btn-list">
                                <x-permitted-action operation="changeProfileField" label="Edit" testid="editProfileField" small>
                                    <a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.profileFields.edit', ['profileFieldKey' => $field->key]) }}" data-mh-modal data-mh-target="profileFieldsList" data-testid="editProfileField">Edit</a>
                                </x-permitted-action>
                                <x-permitted-action operation="retireProfileField" label="Delete" testid="retireProfileField" small>
                                    <x-confirm-action :id="'retire-'.$field->key" testid="retireProfileField" label="Delete" :title="'Delete '.$field->name.'?'" confirm="Delete the field"
                                                      :action="route('admin.profileFields.retire', ['profileFieldKey' => $field->key])" method="delete" small target="profileFieldsList"
                                                      :etag="RecordTags::forForm(request(), RetireProfileField::FORM, $field->etag)">
                                        <x-slot:fields><input type="hidden" name="name" value="{{ $field->name }}"></x-slot:fields>
                                        <p>{{ ProfileFieldWords::valuesDeleted($field->valueCount) }}</p>
                                        <p class="mb-0">The key <code>{{ $field->key }}</code> can't be used again. Courses that let instructors edit this field no longer list it.</p>
                                    </x-confirm-action>
                                </x-permitted-action>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager :list="$fields" target="profileFieldsList" footer :first="$cursor !== null ? route('admin.profileFields.index') : null" :previous="$fields->previousCursor !== null ? route('admin.profileFields.index', ['cursor' => $fields->previousCursor]) : null" :next="$fields->nextCursor !== null ? route('admin.profileFields.index', ['cursor' => $fields->nextCursor]) : null" label="Pages of the profile fields" />
    </section>
</x-layouts.admin>
