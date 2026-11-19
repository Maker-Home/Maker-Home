{{--
    One page as it stands (App\Http\Controllers\Admin\Pages\ShowPage, CNT-1, CNT-3, CNT-4): who can see
    it, with the name of the plan or role ($names, by id), the version it stands at and when it was
    saved, or that it is deleted. It is the Overview tab of the page (admin/pages/head.blade.php), and
    the Versions tab lists every version of it. Its text as members see it
    ($blocks, admin.pages.body), and its files ($page->files), each a link that saves it, with its type,
    its size and the mark that puts it in the text. While the page is not deleted it offers Edit and Add
    file, each opening its form in a modal, Delete, and Remove on each file, each behind a box that asks
    first: each drawn disabled where the person may not manage pages ($mayManage). Edit's save redraws the
    head, what it is and the text in place (ShowPage::PAGE); a file added or removed redraws the files and
    the text (ShowPage::FILES), with Remove's refusal in the files' card. Delete goes on to the list, a
    page of its own.
--}}
@use('App\Http\Controllers\Admin\Pages\PageWords')
@use('App\Http\Controllers\Admin\Pages\RemovePageFile')
@use('App\Http\Controllers\Admin\Pages\RetirePage')
@php
    $address = static fn (string $fileId): string => route('admin.pages.file', ['pageId' => $page->id, 'pageFileId' => $fileId]);
@endphp
<x-layouts.admin :title="$page->title">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.pages.head')
    <x-tab-panel>
        @include('admin.shared.done')
        @include('admin.shared.formRefusal', ['form' => RetirePage::FORM])
        <x-split>
            <x-slot:side>
                <x-card title="About it" id="aboutTitle" part="pageFacts" testid="facts">
                    <dl class="row mb-0">
                        <dt class="col-6">Who can see it</dt><dd class="col-6">{{ PageWords::audience($page->audience, $names) }}</dd>
                        <dt class="col-6">Version</dt><dd class="col-6" data-testid="version">Version {{ $page->version }}</dd>
                        <dt class="col-6">Last updated</dt><dd class="col-6"><x-moment :at="$page->changedAt" /></dd>
                        @if ($page->retiredAt !== null)
                            <dt class="col-6">Deleted</dt><dd class="col-6"><x-moment :at="$page->retiredAt" /></dd>
                        @endif
                    </dl>
                </x-card>
            </x-slot:side>
            <x-card title="As members see it" id="pageBodyTitle" part="pageBody" testid="pageBody">
                @include('admin.pages.body', ['blocks' => $blocks, 'files' => $files, 'address' => $address])
            </x-card>
            <x-card title="Files" id="pageFilesTitle" part="pageFiles" testid="pageFiles" flush class="mt-3">
                @if ($faults->refusalFor(RemovePageFile::FORM) !== null)
                    <div class="card-body pb-0">@include('admin.shared.formRefusal', ['form' => RemovePageFile::FORM])</div>
                @endif
                @if (($page->files ?? []) === [])
                    <x-empty testid="noFiles">{{ $page->retiredAt !== null ? 'A deleted page holds no files.' : 'No file yet.' }}</x-empty>
                @else
                    <x-table label="Files" :headings="['Name', 'Type', 'Size', 'Mark for the text', 'Actions']" actions>
                        @foreach ($page->files ?? [] as $file)
                            <tr data-testid="pageFile">
                                <td><a href="{{ $address($file->id) }}" download>{{ $file->name }}</a></td>
                                <td>{{ PageWords::type($file->type) }}</td>
                                <td>{{ PageWords::size($file->sizeBytes) }}</td>
                                <td><code>{{ PageWords::mark($file->id, $file->name, $file->type) }}</code></td>
                                <td>
                                    <x-permitted-action :when="$mayManage" label="Remove" testid="removeFile" small>
                                        <x-confirm-action :id="'removeFile'.$loop->index" testid="removeFile" small :label="'Remove'" :title="'Remove '.$file->name.'?'" confirm="Remove it" method="delete" :target="\App\Http\Controllers\Admin\Pages\ShowPage::FILES"
                                                          :action="route('admin.pages.files.remove', ['pageId' => $page->id, 'pageFileId' => $file->id])">
                                            <p class="mb-0">It can no longer be fetched, and its bytes are not kept. The versions that held it still list it. Text that names it shows the mark as typed.</p>
                                        </x-confirm-action>
                                    </x-permitted-action>
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
            </x-card>
        </x-split>
    </x-tab-panel>
</x-layouts.admin>
