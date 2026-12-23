{{--
    One version of a document, read only, under the record head: its text as members saw it, the files the
    document held then, and for a link the address it gave (CNT-4, AGR-3). $steps is the way back to the
    versions on the document's page and the stepping through them by number; $text the version's text, drawn as
    that version is drawn; $files the files by id, each a link that saves it as the version held it, its picture
    drawn through the version. The version has no Save, no main act and no More, and where an agreement's
    version asks everyone who signed an earlier one to sign again, the day by which they must is said first.
--}}
@use('App\Http\Controllers\Admin\Documents\DocumentWords')
@use('App\Support\Admin\MembershipWords')
@php
    $title = $version->title.', version '.$version->number;
    $address = static fn (string $fileId): string => route('admin.documents.versions.file', ['documentId' => $version->documentId, 'versionNumber' => $version->number, 'fileId' => $fileId]);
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
    @if ($version->linkUrl !== null)
    <x-card title="Link" id="versionLinkTitle" testid="versionLink" :level="3">
        <x-open-link :address="$version->linkUrl" />
    </x-card>
    @else
    <x-card title="As members saw it" id="versionBodyTitle" testid="versionBody" :level="3">
        <x-feature::documents.version-body :body="$text" :files="$files" :address="$address" empty="The document has no text, only its title and its files." />
    </x-card>
    <x-card title="Files" id="versionFilesTitle" testid="versionFiles" flush :level="3">
        @if ($version->files === [])
            <x-empty testid="noFiles">The document held no file at this version.</x-empty>
        @else
            <x-table label="Files" :headings="['Name', 'Type', 'Size']">
                @foreach ($version->files as $file)
                    <tr data-testid="versionFile">
                        <td><a href="{{ $address($file->id) }}" download>{{ $file->name }}</a></td>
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
