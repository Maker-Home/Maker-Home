{{--
    Every version of a document (App\Http\Controllers\Admin\Documents\ListDocumentVersions, CNT-4), the
    Versions tab of its page, under its head (admin/documents/head.blade.php, which takes $document): $document
    as it stands heads the list, and $versions is a page of the API's list, the first first, with $cursor the
    page's cursor. Each row is a link to the version, read only, with the title it gave the document, how many
    files the document held, who made it and when, a badge PDF after the title of a version given as a PDF
    (AGR-1), and for an agreement ($document->signing) the day by
    which everyone who signed an earlier version must sign it, where it asks that. On a phone the
    table is a stack of blocks.
--}}
@use('App\Support\Admin\MembershipWords')
@php
    $agreement = $document->signing !== null;
@endphp
<x-layouts.admin :title="'Versions of '.$document->title">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.documents.head')
    <x-tab-panel>
        <p class="text-secondary">Every change to the text or the files is a version, with who made it. The document stands at version {{ $document->version }}.</p>
        <x-card title="Versions" id="versionsTitle" part="versionsList" flush testid="pageVersions">
            @if ($versions->items === [])
                <x-empty testid="noVersions">No version on this page of the list.</x-empty>
            @else
                <x-table label="Versions" :headings="$agreement ? ['Version', 'Title', 'Files', 'Made by', 'Saved', 'Sign again by'] : ['Version', 'Title', 'Files', 'Made by', 'Saved']">
                    @foreach ($versions->items as $version)
                        <tr data-testid="versionRow">
                            <td><a href="{{ route('admin.documents.version', ['documentId' => $document->id, 'versionNumber' => $version->number]) }}">Version {{ $version->number }}</a></td>
                            <td>{{ $version->title }}@if ($version->bodyFormat === \App\ApiClient\DocumentBodyFormat::Pdf) <span class="badge bg-secondary-lt" data-testid="versionPdf">PDF</span>@endif</td>
                            <td>{{ count($version->files) }}</td>
                            <td>
                                @if ($version->madeByPersonId !== null)
                                    <a href="{{ route('admin.people.show', ['personId' => $version->madeByPersonId]) }}">Who made it</a>
                                @elseif ($version->madeByIntegrationKeyId !== null)
                                    An integration key
                                @endif
                            </td>
                            <td><x-moment :at="$version->createdAt" /></td>
                            @if ($agreement)
                                <td data-testid="versionSignAgainBy">{{ $version->signAgainBy === null ? '' : MembershipWords::day($version->signAgainBy) }}</td>
                            @endif
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager :list="$versions" target="versionsList" footer :first="$cursor !== null ? route('admin.documents.versions', ['documentId' => $document->id]) : null" :previous="$versions->previousCursor !== null ? route('admin.documents.versions', ['documentId' => $document->id, 'cursor' => $versions->previousCursor]) : null" :next="$versions->nextCursor !== null ? route('admin.documents.versions', ['documentId' => $document->id, 'cursor' => $versions->nextCursor]) : null" label="Pages of the versions" />
        </x-card>
    </x-tab-panel>
</x-layouts.admin>
