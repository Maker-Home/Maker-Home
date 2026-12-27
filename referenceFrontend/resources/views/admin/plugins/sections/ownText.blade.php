{{--
    A section of text a plugin describes (INT-6, CNT-7, SEC-19): its Markdown read by the documents' own
    parser into nodes of the frontend's own and drawn with every value escaped, so markup the plugin wrote
    shows as the text it is. A plugin has no files, so a picture or a link to a file is drawn as typed.
--}}
@php
    use App\Support\Portal\DocumentMarkdown;
@endphp
<x-record-section :id="'pluginSection-'.$section->key" :title="$section->title ?? 'About'" card testid="pluginText">
    <div class="mh-document" data-testid="pluginTextBody">
        @include('documents.nodes', ['nodes' => DocumentMarkdown::nodes($section->text->text, []), 'tight' => false, 'files' => [], 'fetched' => static fn (string $id): string => '', 'level' => 2, 'links' => true])
    </div>
</x-record-section>
