{{--
    The head of a page's two tabs (CNT-1, CNT-4): its title, who can see it or that it is deleted, and,
    while it is not deleted, Edit and Add file, each opening its form in a modal, and Delete, behind a box
    that asks first, each drawn disabled where the person may not manage pages ($mayManage), as the part
    #pageHead; under it the strip of tabs, Overview (admin/pages/show.blade.php) and Versions
    (admin/pages/versions.blade.php), each at its own address. A tab switches in place (<x-tabs>): the head
    stays as it stands, and each tab's page marks what is under the strip with <x-tab-panel> and loads the
    same scripts. On the Versions tab the parts Edit and Add file redraw are not drawn, so their saves go
    to the Overview tab, as their answer sends them there.
--}}
@use('App\Http\Controllers\Admin\Pages\PageWords')
<div id="pageHead" data-mh-part>
    <x-page-header :title="$page->title" :back="route('admin.pages.index')" back-label="Pages">
        @if ($page->retiredAt !== null)
            <span class="badge bg-secondary-lt" data-testid="retired">Deleted</span> Nobody is shown it. It and its versions are kept.
        @else
            Shown to: <span data-testid="audience">{{ PageWords::audience($page->audience, $names) }}</span>.
        @endif
        <x-slot:actions>
            @if ($page->retiredAt === null)
                <x-permitted-action :when="$mayManage" label="Edit" testid="editPage">
                    <a class="btn btn-primary" href="{{ route('admin.pages.edit', ['pageId' => $page->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Pages\ShowPage::PAGE }}" data-testid="editPage">Edit</a>
                </x-permitted-action>
                <x-permitted-action :when="$mayManage" label="Add file" testid="addFile">
                    <a class="btn btn-outline-primary" href="{{ route('admin.pages.files.create', ['pageId' => $page->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Pages\ShowPage::FILES }}" data-testid="addFile">Add file</a>
                </x-permitted-action>
                <x-permitted-action :when="$mayManage" label="Delete" testid="retirePage">
                    <x-confirm-action id="retirePage" testid="retirePage" label="Delete" title="Delete this page?" confirm="Delete it" method="delete" page
                                      :action="route('admin.pages.retire', ['pageId' => $page->id])">
                        <p class="mb-0">Nobody is shown it from now on, and its files are removed. The page and every version of it are kept, and stay in the list of pages.</p>
                    </x-confirm-action>
                </x-permitted-action>
            @endif
        </x-slot:actions>
    </x-page-header>
</div>
<x-tabs :label="'Pages of '.$page->title" class="mb-3" :tabs="['admin.pages.show' => 'Overview', 'admin.pages.versions' => 'Versions']" :parameters="['pageId' => $page->id]" />
