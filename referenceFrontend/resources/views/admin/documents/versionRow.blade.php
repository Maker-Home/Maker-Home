{{--
    One row of the versions of a document's page (admin.documents.show, CNT-4, AGR-1): $version, a link to it
    keeping the list's address, with the title it gave the document, a badge PDF after it for a version given as
    a PDF, how many files the document held, who made it and when, on an agreement ($agreement) the day by which
    everyone who signed an earlier version must sign it, and Delete behind a box that asks first, which redraws
    the versions (ShowDocument::VERSIONS). Delete is drawn disabled with why where the version is current
    ("Current"), anyone has signed it ("Signed", which the API tells whoever may delete a version of the
    document), or the person may not delete a version of it (yours.mayDeleteVersions, the kit's sentence), a
    deleted document among them.
--}}
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Kit\NoPermission')
@php
    $current = $version->number === $document->version;
    $deleteWhyOff = ! $document->yours->mayDeleteVersions ? NoPermission::WORDS : ($current ? 'Current' : ($version->signed === true ? 'Signed' : null));
@endphp
<tr data-testid="versionRow">
    <td><a href="{{ route('admin.documents.version', ['documentId' => $document->id, 'versionNumber' => $version->number, ...$fromList]) }}">Version {{ $version->number }}</a></td>
    <td>{{ $version->title }}@if ($version->bodyFormat === \App\ApiClient\DocumentBodyFormat::Pdf) <x-status tone="neutral" data-testid="versionPdf">PDF</x-status>@endif</td>
    <td>{{ count($version->files) }}</td>
    <td>
        @if ($version->madeByPersonId !== null)
            <a href="{{ route('admin.people.show', ['personId' => $version->madeByPersonId]) }}">Who made it</a>
        @elseif ($version->madeByIntegrationKey !== null)
            {{ $version->madeByIntegrationKey->name }}
        @endif
    </td>
    <td><x-moment :at="$version->createdAt" /></td>
    @if ($agreement)
        <td data-testid="versionSignAgainBy">{{ $version->signAgainBy === null ? '' : MembershipWords::day($version->signAgainBy) }}</td>
    @endif
    <td>
        <x-permitted-action :when="$document->yours->mayDeleteVersions && $deleteWhyOff === null" label="Delete" testid="deleteVersion" small :words="$deleteWhyOff ?? NoPermission::WORDS">
            <x-confirm-action :id="'deleteVersion'.$version->number" testid="deleteVersion" small label="Delete" :title="'Delete version '.$version->number.'?'" confirm="Delete it" method="delete" :target="\App\Http\Controllers\Admin\Documents\ShowDocument::VERSIONS"
                              :action="route('admin.documents.versions.delete', ['documentId' => $document->id, 'versionNumber' => $version->number, ...$fromList])">
                <p class="mb-0">Nobody has signed it, and it is not the current version. It is removed with the files only it held. The other versions keep their numbers.</p>
            </x-confirm-action>
        </x-permitted-action>
    </td>
</tr>
