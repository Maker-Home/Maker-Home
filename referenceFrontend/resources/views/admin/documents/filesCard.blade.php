{{--
    The Files card of a document's page (App\Http\Controllers\Admin\Documents\ShowDocument, CNT-3, CNT-7), the
    part #documentFiles, which stands after the page's form: the document's files ($document->files), each a
    link that saves it, with its type, its size and the mark that puts it in the text, and Remove behind a box
    that asks first, with its refusal in the card; in its head Add file, which opens its form in a modal. Each
    is drawn disabled where the document says the person may not change it, and Add file on an agreement,
    which holds no file, with the words that say so. A file is a record of its own: its press redraws this
    card, the version's line, the versions and the head (ShowDocument::FILES), never the form, so what is
    typed stays as typed. The part carries the list the editor offers to insert ($editorFiles, in
    data-mh-document-files), which the editor reads again each time the part is redrawn. A deleted document
    offers no press and says it holds no files.
--}}
@use('App\Http\Controllers\Admin\Documents\DocumentWords')
@use('App\Http\Controllers\Admin\Documents\RemoveDocumentFile')
@use('App\Http\Controllers\Admin\Documents\ShowDocument')
@use('App\Support\Kit\NoPermission')
<x-card title="Files" id="documentFilesTitle" part="documentFiles" testid="pageFiles" flush :level="3" data-mh-document-files="{{ json_encode($editorFiles, JSON_THROW_ON_ERROR) }}">
    @if ($open)
        <x-slot:actions>
            <x-permitted-action :when="$document->yours->mayChange && ! $agreement" label="Add file" testid="addFile" small :words="$agreement ? ShowDocument::NO_FILES : NoPermission::WORDS">
                <x-button small :href="route('admin.documents.files.create', ['documentId' => $document->id, ...$fromList])" modal :target="\App\Http\Controllers\Admin\Documents\ShowDocument::FILES" testid="addFile">Add file</x-button>
            </x-permitted-action>
        </x-slot:actions>
    @endif
    @if ($faults->refusalFor(RemoveDocumentFile::FORM) !== null)
        <div class="card-body pb-0">@include('admin.shared.formRefusal', ['form' => RemoveDocumentFile::FORM])</div>
    @endif
    @if (($document->files ?? []) === [])
        <x-empty testid="noFiles">{{ ! $open ? 'A deleted document holds no files.' : ($agreement ? ShowDocument::NO_FILES : 'No file yet.') }}</x-empty>
    @else
        <x-table label="Files" :headings="['Name', 'Type', 'Size', 'Mark for the text', 'Actions']" actions>
            @foreach ($document->files ?? [] as $file)
                <tr data-testid="pageFile">
                    <td><a href="{{ $address($file->id) }}" download>{{ $file->name }}</a></td>
                    <td>{{ DocumentWords::type($file->type) }}</td>
                    <td>{{ DocumentWords::size($file->sizeBytes) }}</td>
                    <td><code>{{ DocumentWords::mark($file->id, $file->name, $file->type) }}</code></td>
                    <td>
                        <x-permitted-action :when="$document->yours->mayChange" label="Remove" testid="removeFile" small>
                            <x-confirm-action :id="'removeFile'.$loop->index" testid="removeFile" small :label="'Remove'" :title="'Remove '.$file->name.'?'" confirm="Remove it" method="delete" :target="\App\Http\Controllers\Admin\Documents\ShowDocument::FILES"
                                              :action="route('admin.documents.files.remove', ['documentId' => $document->id, 'fileId' => $file->id, ...$fromList])">
                                <p class="mb-0">It can no longer be fetched, and its bytes are not kept. The versions that held it still list it. Text that names it shows the mark as typed.</p>
                            </x-confirm-action>
                        </x-permitted-action>
                    </td>
                </tr>
            @endforeach
        </x-table>
    @endif
</x-card>
