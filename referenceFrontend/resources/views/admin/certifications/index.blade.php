{{--
    The Certifications page (App\Http\Controllers\Admin\Certifications\ListCertifications, CERT-1, ADM-1):
    $certifications is a page of the API's list, by name. Over it stands the list's bar (<x-list-bar>, $bar),
    drawn from what the list declares (App\Http\Controllers\Admin\Certifications\CertificationList): the
    search, then one form with Required to enter and Carries permissions, the rest under Add filter, sent by
    its one Apply, which redraws the bar and the results in place; then Clear all. Views holds the saved
    views of the list's report, and Export of the report, with every filter of the address, stands in the
    header, drawn disabled for a person who may not run it; a refusal of Export, or of a saved view's form,
    is shown above the bar. $filtered says whether anything is set, and $kept and $cursor are
    the address's filters and page, for the pager. Each row names the
    certification with a link to its page, the area it is managed from or the whole organization, how long
    a period lasts, whether it may be granted by hand, and its status. New certification opens its form in
    a modal, and is drawn disabled, with the kit's sentence, where $mayManage says the person lacks the
    permission to manage certifications; its save goes on to the new certification's page, so it names no
    part of this one. On a phone the table is a stack of blocks.
--}}
@use('App\Http\Controllers\Admin\Certifications\ListCertifications')
@use('App\Support\Admin\CertificationWords')
@php
    $firstPage = $cursor !== null ? route('admin.certifications.index', $kept) : null;
@endphp
<x-layouts.admin :title="ListCertifications::TITLE">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="ListCertifications::TITLE">
        A certification is the record that a person is signed off on something, such as a tool.
        <x-slot:actions>
            @if ($bar->export !== null)
                <x-admin.list-export :export="$bar->export" />
            @endif
            <x-permitted-action :when="$mayManage" label="New certification" testid="addCertification">
                <a class="btn btn-primary" href="{{ route('admin.certifications.new') }}" data-mh-modal data-mh-page data-testid="addCertification">New certification</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Reports\ExportListReport::FORM])
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])
    <x-list-bar :bar="$bar" label="Certifications" class="mb-3" />
    <x-list-bar.results>
        <x-card title="Certifications" id="certificationsTitle" flush testid="certifications">
            @if ($certifications->items === [])
                @if ($filtered)
                    <x-empty testid="noCertificationsMatch">
                        No results.
                        <x-slot:action><a class="btn btn-outline-secondary" href="{{ route('admin.certifications.index') }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">Show every certification</a></x-slot:action>
                    </x-empty>
                @else
                    <x-empty testid="noCertifications">No certifications yet.</x-empty>
                @endif
            @else
                <x-table label="Certifications" :headings="['Name', 'Managed from', 'Valid for', 'Granted by hand', 'Status']">
                    @foreach ($certifications->items as $certification)
                        <tr data-testid="certificationRow">
                            <td><a href="{{ route('admin.certifications.show', ['certificationId' => $certification->id]) }}" data-testid="certificationName">{{ $certification->name }}</a></td>
                            <td>{{ CertificationWords::managedFrom($certification) }}</td>
                            <td>{{ CertificationWords::validity($certification->validityDays) }}</td>
                            <td>{{ $certification->grantedByHand ? 'Yes' : 'No' }}</td>
                            <td data-testid="certificationStatus"><span @class(['badge', 'bg-success-lt' => $certification->retiredAt === null, 'bg-secondary-lt' => $certification->retiredAt !== null])>{{ $certification->retiredAt === null ? 'Active' : 'Deleted' }}</span></td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$firstPage" :next="$certifications->nextCursor !== null ? route('admin.certifications.index', [...$kept, 'cursor' => $certifications->nextCursor]) : null" label="Pages of the certifications" />
        </x-card>
    </x-list-bar.results>
</x-layouts.admin>
