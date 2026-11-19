{{--
    The Certifications page (App\Http\Controllers\Admin\Certifications\ListCertifications, CERT-1, ADM-1):
    $certifications is a page of the API's list, by name, and $cursor the page's cursor. Each row names the
    certification with a link to its page, the area it is managed from or the whole organization, how long
    a period lasts, whether it may be granted by hand, and its status. New certification opens its form in
    a modal, and is drawn disabled, with the kit's sentence, where $mayManage says the person lacks the
    permission to manage certifications; its save goes on to the new certification's page, so it names no
    part of this one. On a phone the table is a stack of blocks.
--}}
@use('App\Http\Controllers\Admin\Certifications\ListCertifications')
@use('App\Support\Admin\CertificationWords')
<x-layouts.admin :title="ListCertifications::TITLE">
    <x-page-header :title="ListCertifications::TITLE">
        A certification is the record that a person is signed off on something, such as a tool.
        <x-slot:actions>
            <x-permitted-action :when="$mayManage" label="New certification" testid="addCertification">
                <a class="btn btn-primary" href="{{ route('admin.certifications.new') }}" data-mh-modal data-mh-page data-testid="addCertification">New certification</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    <x-card title="Certifications" id="certificationsTitle" part="certificationsList" flush testid="certifications">
        @if ($certifications->items === [])
            <x-empty testid="noCertifications">No certifications yet.</x-empty>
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
        <x-admin.pager target="certificationsList" footer :first="$cursor !== null ? route('admin.certifications.index') : null" :next="$certifications->nextCursor !== null ? route('admin.certifications.index', ['cursor' => $certifications->nextCursor]) : null" label="Pages of the certifications" />
    </x-card>
</x-layouts.admin>
