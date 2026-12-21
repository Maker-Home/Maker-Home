{{--
    The categories of session (App\Http\Controllers\Admin\Categories\ListCategories, EVT-29):
    $categories is a page of the API's list, by name, $cursor the page's cursor. New, Rename, and Delete
    in a row's More, are each drawn disabled where the person may not make its call (createCategory,
    changeCategory, retireCategory), and the list itself is public. New and Rename open their form's own page in a modal; Delete is an "are you sure" box
    that opens in place with script off. On a phone the table is a stack of blocks. The list is the part
    #categoriesList: New's and Rename's saves and Delete redraw it in place, Delete's refusal drawn at its
    top.
--}}
<x-layouts.admin title="Categories">
    <x-page-header title="Categories">
        A category groups sessions on the calendar, and a person can pick one to see only those. A session can be in several.
        <x-slot:actions>
            <x-button variant="primary" :href="route('admin.categories.create')" modal target="categoriesList" testid="newCategory" operation="createCategory">New category</x-button>
        </x-slot:actions>
    </x-page-header>
    <section id="categoriesList" data-mh-part class="card" aria-labelledby="categoriesTitle" data-testid="categories">
        <div class="card-header"><h2 class="card-title" id="categoriesTitle">Categories in use</h2></div>
        @if ($faults->refusalFor(\App\Http\Controllers\Admin\Categories\RetireCategory::FORM) !== null)
            <div class="card-body pb-0" data-testid="retireRefused"><x-refusal :refusal="$faults->refusalFor(\App\Http\Controllers\Admin\Categories\RetireCategory::FORM)" /></div>
        @endif
        @if ($categories->items === [])
            <div class="card-body">
                <x-empty testid="noCategories">
                    No category yet. Add the first one, and sessions can be put in it.
                    <x-slot:action>
                        <x-button variant="primary" :href="route('admin.categories.create')" modal target="categoriesList" testid="newCategoryEmpty" operation="createCategory">New category</x-button>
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
                                <x-button small :href="route('admin.categories.rename', ['categoryId' => $category->id])" modal target="categoriesList" testid="renameCategory" operation="changeCategory">Rename</x-button>
                                <x-dropdown label="More" small align="end" :testid="'more-'.$category->id">
                                    <x-permitted-action item operation="retireCategory" label="Delete" testid="retireCategory">
                                        <x-confirm-action item :id="'retire-'.$category->id" testid="retireCategory" label="Delete" :title="'Delete '.$category->name.'?'" confirm="Delete"
                                                          :action="route('admin.categories.retire', ['categoryId' => $category->id])" method="delete" target="categoriesList"
                                                          :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Categories\RetireCategory::FORM, $category->etag)">
                                            <p>It is kept in the history and can no longer be used. Sessions in it keep it, and the calendar no longer offers it as a choice.</p>
                                        </x-confirm-action>
                                    </x-permitted-action>
                                </x-dropdown>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-pager :list="$categories" target="categoriesList" footer :first="$cursor !== null ? route('admin.categories.index') : null" :previous="$categories->previousCursor !== null ? route('admin.categories.index', ['cursor' => $categories->previousCursor]) : null" :next="$categories->nextCursor !== null ? route('admin.categories.index', ['cursor' => $categories->nextCursor]) : null" label="Pages of the categories" />
    </section>
</x-layouts.admin>
