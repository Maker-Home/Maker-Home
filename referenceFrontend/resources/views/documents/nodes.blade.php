{{--
    Nodes of a document's text written in Markdown (App\Support\Portal\DocumentNode, CNT-7, SEC-19), drawn
    one after another into markup of the frontend's own, each node's own nodes drawn by this same view.
    Every value is written escaped with {{ }}, so whatever the writer typed, a script or a tag among it,
    shows as the text it is, and nothing but these elements is ever drawn. `nodes` are the nodes; `files`
    the document's files by id, `fetched` a closure of a file's id that gives the address it is fetched
    from, `level` the level of the heading the text stands under, and `links` false where a link and a file
    are drawn as their text alone (<x-feature::documents.version-body>). `tight` is true for the blocks of an item of a tight
    list, whose paragraphs are drawn without a paragraph's space. The view is written with no indentation,
    each line inside a line of text ended by a directive, so that no space is drawn that the writer did not
    type.
--}}@use('App\Enums\DocumentNodeType')
@foreach ($nodes as $node)
@switch ($node->type)
@case (DocumentNodeType::Text)
{{ $node->text }}@break
@case (DocumentNodeType::Paragraph)
@if ($tight)
@include('documents.nodes', ['nodes' => $node->children, 'tight' => false])
@else
<p>@include('documents.nodes', ['nodes' => $node->children, 'tight' => false])</p>
@endif
@break
@case (DocumentNodeType::Heading)
<h{{ $node->level + $level }} class="mt-3">@include('documents.nodes', ['nodes' => $node->children, 'tight' => false])</h{{ $node->level + $level }}>
@break
@case (DocumentNodeType::BulletList)
<ul>@include('documents.nodes', ['nodes' => $node->children, 'tight' => $node->tight])</ul>
@break
@case (DocumentNodeType::NumberedList)
<ol @if ($node->start !== 1)start="{{ $node->start }}"@endif>@include('documents.nodes', ['nodes' => $node->children, 'tight' => $node->tight])</ol>
@break
@case (DocumentNodeType::Item)
<li>@include('documents.nodes', ['nodes' => $node->children, 'tight' => $tight])</li>
@break
@case (DocumentNodeType::BlockQuote)
<blockquote class="blockquote">@include('documents.nodes', ['nodes' => $node->children, 'tight' => false])</blockquote>
@break
@case (DocumentNodeType::Rule)
<hr>
@break
@case (DocumentNodeType::Emphasis)
<em>@include('documents.nodes', ['nodes' => $node->children, 'tight' => false])</em>@break
@case (DocumentNodeType::Strong)
<strong>@include('documents.nodes', ['nodes' => $node->children, 'tight' => false])</strong>@break
@case (DocumentNodeType::Link)
@if ($links)
<a href="{{ $node->address }}" rel="noopener noreferrer"@if ($node->title !== null) title="{{ $node->title }}"@endif>@include('documents.nodes', ['nodes' => $node->children, 'tight' => false])</a>@else
@include('documents.nodes', ['nodes' => $node->children, 'tight' => false])
@endif
@break
@case (DocumentNodeType::File)
@if ($links)
<a href="{{ $fetched((string) $node->fileId) }}" download>@endif
@if ($node->children === [])
{{ $files[$node->fileId]->name ?? '' }}@else
@include('documents.nodes', ['nodes' => $node->children, 'tight' => false])
@endif
@if ($links)
</a>@endif
@break
@case (DocumentNodeType::Picture)
<img class="img-fluid rounded" src="{{ $fetched((string) $node->fileId) }}" alt="{{ $node->text }}"@if ($node->title !== null) title="{{ $node->title }}"@endif>@break
@case (DocumentNodeType::LineBreak)
<br>@break
@endswitch
@endforeach
