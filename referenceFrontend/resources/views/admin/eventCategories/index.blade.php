{{--
    The categories of event (App\Http\Controllers\Admin\EventCategories\ListEventCategories, EVT-29):
    $categories is a page of the API's list, by name, $cursor the page's cursor, and $mayManage whether the
    API says the person may make, rename and retire a category, which alone draws those buttons: the list
    itself is public. New and Rename open their form's own page in a modal; Delete is an "are you sure" box
    that opens in place with script off. On a phone the table is a stack of blocks.
--}}
<x-layouts.admin title="Event categories">
    <x-page-header title="Event categories">
        A category groups events on the calendar, and a person can pick one to see only those. An event can be in several.
        @if ($mayManage)
            <x-slot:actions>
                <a class="btn btn-primary" href="{{ route('admin.eventCategories.create') }}" data-mh-modal data-testid="newCategory">New category</a>
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    <section class="card" aria-labelledby="categoriesTitle" data-testid="categories">
        <div class="card-header"><h2 class="card-title" id="categoriesTitle">Categories in use</h2></div>
        @if ($categories->items === [])
            <div class="card-body">
                @if ($mayManage)
                    <x-empty testid="noCategories">
                        No category yet. Add the first one, and events can be put in it.
                        <x-slot:action><a class="btn btn-primary" href="{{ route('admin.eventCategories.create') }}" data-mh-modal>New category</a></x-slot:action>
                    </x-empty>
                @else
                    <x-empty testid="noCategories">No category yet. An admin who keeps the categories adds them here.</x-empty>
                @endif
            </div>
        @else
            <x-table label="Categories in use" :headings="$mayManage ? ['Name', 'What can be done'] : ['Name']" :actions="$mayManage">
                @foreach ($categories->items as $category)
                    <tr data-testid="category">
                        <td>{{ $category->name }}</td>
                        @if ($mayManage)
                            <td>
                                <div class="btn-list">
                                    <a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.eventCategories.rename', ['eventCategoryId' => $category->id]) }}" data-mh-modal>Rename</a>
                                    <x-confirm-action :id="'retire-'.$category->id" testid="retireCategory" label="Delete" :title="'Delete '.$category->name.'?'" confirm="Delete the category"
                                                      :action="route('admin.eventCategories.retire', ['eventCategoryId' => $category->id])" method="delete" small>
                                        <p>It is kept in the history and can no longer be used. Events in it keep it, and the calendar no longer offers it as a choice.</p>
                                    </x-confirm-action>
                                </div>
                            </td>
                        @endif
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager footer :first="$cursor !== null ? route('admin.eventCategories.index') : null" :next="$categories->nextCursor !== null ? route('admin.eventCategories.index', ['cursor' => $categories->nextCursor]) : null" label="Pages of the categories" />
    </section>
</x-layouts.admin>
