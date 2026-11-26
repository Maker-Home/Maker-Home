{{--
    The categories of event (App\Http\Controllers\Admin\EventCategories\ListEventCategories, EVT-29):
    $categories is a page of the API's list, by name, $cursor the page's cursor. New, Rename and Delete
    are each drawn disabled where the person may not make its call (createEventCategory,
    changeEventCategory, retireEventCategory), and the list itself is public. New and Rename open their form's own page in a modal; Delete is an "are you sure" box
    that opens in place with script off. On a phone the table is a stack of blocks. The list is the part
    #categoriesList: New's and Rename's saves and Delete redraw it in place, Delete's refusal drawn at its
    top.
--}}
<x-layouts.admin title="Event categories">
    <x-page-header title="Event categories">
        A category groups events on the calendar, and a person can pick one to see only those. An event can be in several.
        <x-slot:actions>
            <x-permitted-action operation="createEventCategory" label="New category" testid="newCategory">
                <a class="btn btn-primary" href="{{ route('admin.eventCategories.create') }}" data-mh-modal data-mh-target="categoriesList" data-testid="newCategory">New category</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    <section id="categoriesList" data-mh-part class="card" aria-labelledby="categoriesTitle" data-testid="categories">
        <div class="card-header"><h2 class="card-title" id="categoriesTitle">Categories in use</h2></div>
        @if ($faults->refusalFor(\App\Http\Controllers\Admin\EventCategories\RetireEventCategory::FORM) !== null)
            <div class="card-body pb-0" data-testid="retireRefused"><x-refusal :refusal="$faults->refusalFor(\App\Http\Controllers\Admin\EventCategories\RetireEventCategory::FORM)" /></div>
        @endif
        @if ($categories->items === [])
            <div class="card-body">
                <x-empty testid="noCategories">
                    No category yet. Add the first one, and events can be put in it.
                    <x-slot:action>
                        <x-permitted-action operation="createEventCategory" label="New category" testid="newCategoryEmpty">
                            <a class="btn btn-primary" href="{{ route('admin.eventCategories.create') }}" data-mh-modal data-mh-target="categoriesList" data-testid="newCategoryEmpty">New category</a>
                        </x-permitted-action>
                    </x-slot:action>
                </x-empty>
            </div>
        @else
            <x-table label="Categories in use" :headings="['Name', 'Actions']" :actions="true">
                @foreach ($categories->items as $category)
                    <tr data-testid="category">
                        <td>{{ $category->name }}</td>
                        <td>
                            <div class="btn-list">
                                <x-permitted-action operation="changeEventCategory" label="Rename" testid="renameCategory" small>
                                    <a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.eventCategories.rename', ['eventCategoryId' => $category->id]) }}" data-mh-modal data-mh-target="categoriesList" data-testid="renameCategory">Rename</a>
                                </x-permitted-action>
                                <x-permitted-action operation="retireEventCategory" label="Delete" testid="retireCategory" small>
                                    <x-confirm-action :id="'retire-'.$category->id" testid="retireCategory" label="Delete" :title="'Delete '.$category->name.'?'" confirm="Delete the category"
                                                      :action="route('admin.eventCategories.retire', ['eventCategoryId' => $category->id])" method="delete" small target="categoriesList"
                                                      :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\EventCategories\RetireEventCategory::FORM, $category->etag)">
                                        <p>It is kept in the history and can no longer be used. Events in it keep it, and the calendar no longer offers it as a choice.</p>
                                    </x-confirm-action>
                                </x-permitted-action>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager :list="$categories" target="categoriesList" footer :first="$cursor !== null ? route('admin.eventCategories.index') : null" :previous="$categories->previousCursor !== null ? route('admin.eventCategories.index', ['cursor' => $categories->previousCursor]) : null" :next="$categories->nextCursor !== null ? route('admin.eventCategories.index', ['cursor' => $categories->nextCursor]) : null" label="Pages of the categories" />
    </section>
</x-layouts.admin>
