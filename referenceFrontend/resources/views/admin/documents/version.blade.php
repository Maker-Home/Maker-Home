{{--
    One version of a document, read only (App\Http\Controllers\Admin\Documents\ShowDocumentVersion, CNT-4), under
    the record head (<x-record-head>): its way back to the versions on the document's page and stepping
    through the document's versions by their numbers ($steps), the title it gave the document with its
    number, and in the head's line who made it and when. It has no Save, no main act and no More: a version
    has no press. One section, so the head draws no links: where it asks everyone who signed an earlier
    version of an agreement to sign it again, the day by which they must (AGR-3); its text as members saw
    it, drawn as that version is drawn ($text, <x-version-body>), and every file the document held then, by
    name, type and size. A file whose bytes are still kept ($files, by id) is a link that saves it, and its
    picture is drawn; one whose bytes are not kept says so. A version of a document that is a link draws, in
    place of its text and its files, the address it gave the link as text, and Open link, which opens it in
    a new tab (<x-open-link>).
--}}
@use('App\Http\Controllers\Admin\Documents\DocumentWords')
@use('App\Support\Admin\MembershipWords')
@php
    $title = $version->title.', version '.$version->number;
    $address = static fn (string $fileId): string => route('admin.documents.file', ['documentId' => $version->documentId, 'fileId' => $fileId]);
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$title" :steps="$steps" part="versionHead">
        <x-slot:line>
            <span class="text-secondary" data-testid="versionSaved">Saved <x-moment :at="$version->createdAt" />@if ($version->madeByPersonId !== null)
                by <a href="{{ route('admin.people.show', ['personId' => $version->madeByPersonId]) }}">the person who made it</a>.
            @elseif ($version->madeByIntegrationKey !== null)
                by the integration key {{ $version->madeByIntegrationKey->name }}.
            @else.
            @endif</span>
        </x-slot:line>
    </x-record-head>
    <div class="mh-record">
    <x-record-section id="versionContents" :title="'Version '.$version->number" testid="sectionVersion">
    @if ($version->signAgainBy !== null)
        <p class="mh-record__line" data-testid="agreementSignAgainBy">Everyone who signed an earlier version must sign this one by {{ MembershipWords::day($version->signAgainBy) }}.</p>
    @endif
    @if ($version->linkAddress !== null)
    <x-card title="Link" id="versionLinkTitle" testid="versionLink" :level="3">
        <x-open-link :address="$version->linkAddress" />
    </x-card>
    @else
    <x-card title="As members saw it" id="versionBodyTitle" testid="versionBody" :level="3">
        <x-version-body :body="$text" :files="$files" :address="$address" empty="The document has no text, only its title and its files." />
    </x-card>
    <x-card title="Files" id="versionFilesTitle" testid="versionFiles" flush :level="3">
        @if ($version->files === [])
            <x-empty testid="noFiles">The document held no file at this version.</x-empty>
        @else
            <x-table label="Files" :headings="['Name', 'Type', 'Size']">
                @foreach ($version->files as $file)
                    <tr data-testid="versionFile">
                        <td>
                            @if ($file->bytesKept)
                                <a href="{{ $address($file->id) }}" download>{{ $file->name }}</a>
                            @else
                                {{ $file->name }}
                                <div class="text-secondary small" data-testid="bytesNotKept">Not kept: it was replaced or removed since.</div>
                            @endif
                        </td>
                        <td>{{ DocumentWords::type($file->type) }}</td>
                        <td>{{ DocumentWords::size($file->sizeBytes) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    </x-card>
    @endif
    </x-record-section>
    </div>
</x-layouts.admin>
