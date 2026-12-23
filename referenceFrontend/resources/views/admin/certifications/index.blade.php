{{--
    The Certifications page (App\Http\Controllers\Admin\Certifications\ListCertifications, CERT-1, ADM-1):
    $certifications is a page of the API's list, grouped by area in $groups (ListCertifications::groups()),
    each group under a heading row; the server orders the list by area, so a page holds whole groups where it
    can. $bar is the list's bar (<x-list-bar>), whose Apply redraws the bar and the rows in place; $filtered
    says whether anything is set, and $kept and $cursor are the address's filters and page, for the pager. A
    row's link carries the list's address ($bar->from), so the certification's page steps through the list.
    New certification is drawn disabled, with the kit's sentence, where the person lacks the permission to
    make one.
--}}
@use('App\Enums\Tone')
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
            <x-button variant="primary" :href="route('admin.certifications.new')" testid="addCertification" operation="createCertification">New certification</x-button>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])
    <x-list-bar :bar="$bar" label="Certifications" class="mb-3" />
    <x-list-bar.results>
        <x-card title="Certifications" id="certificationsTitle" flush testid="certifications">
            @if ($certifications->items === [])
                @if (\App\Support\Admin\Lists\ListFilter::retiredAlone($kept))
                    <x-empty testid="noRetired">No deleted certifications.</x-empty>
                @elseif ($filtered)
                    <x-empty testid="noCertificationsMatch">
                        No results.
                        <x-slot:action><x-button :href="route('admin.certifications.index')" :target="\App\Support\Admin\Lists\ListBar::TARGET">Show every certification</x-button></x-slot:action>
                    </x-empty>
                @else
                    <x-empty testid="noCertifications">No certifications yet.</x-empty>
                @endif
            @else
                <x-table label="Certifications" :headings="['Name', 'Valid for', 'Status']">
                    @foreach ($groups as $group)
                        <tr data-testid="certificationGroup">
                            <th colspan="3" scope="colgroup">{{ $group['heading'] }}</th>
                        </tr>
                        @foreach ($group['certifications'] as $certification)
                            <tr data-testid="certificationRow">
                                <td><a href="{{ route('admin.certifications.show', ['certificationId' => $certification->id, ...$bar->from]) }}" data-testid="certificationName">{{ $certification->name }}</a></td>
                                <td>{{ CertificationWords::validity($certification->validityDays) }}</td>
                                <td data-testid="certificationStatus"><x-status :tone="$certification->retiredAt === null ? Tone::Success : Tone::Neutral">{{ $certification->retiredAt === null ? 'Active' : 'Deleted' }}</x-status></td>
                            </tr>
                        @endforeach
                    @endforeach
                </x-table>
            @endif
            <x-pager :list="$certifications" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$firstPage" :previous="$certifications->previousCursor !== null ? route('admin.certifications.index', [...$kept, 'cursor' => $certifications->previousCursor]) : null" :next="$certifications->nextCursor !== null ? route('admin.certifications.index', [...$kept, 'cursor' => $certifications->nextCursor]) : null" label="Pages of the certifications" />
        </x-card>
    </x-list-bar.results>
</x-layouts.admin>
