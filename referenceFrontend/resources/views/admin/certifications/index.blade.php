{{--
    The Certifications page (App\Http\Controllers\Admin\Certifications\ListCertifications, CERT-1, ADM-1):
    $certifications is a page of the API's list, by name. Over it stands the list's bar (<x-list-bar>, $bar),
    drawn from what the list declares (App\Http\Controllers\Admin\Certifications\CertificationList): the
    search, then one form with Required to enter, Carries permissions and Deleted, the rest under Add filter, sent by
    its one Apply, which redraws the bar and the results in place; then Clear all. Views holds the saved
    views of the list's report; a refusal of a saved view's form is shown above the bar. $filtered says whether anything is set, and $kept and $cursor are
    the address's filters and page, for the pager. Each row names the
    certification with a link to its page, which carries the list's address ($bar->from) so that page steps
    through the list, how long a period lasts, and its status. The rows are grouped by area ($groups,
    ListCertifications::groups()), each group under a heading row with the area's name or the whole
    organization; the server orders the list by area, so a page holds whole groups where it can. New certification leads to a new
    certification's page, and is drawn disabled, with the kit's sentence, where the person lacks the
    permission to make one. On a phone the
    table is a stack of blocks.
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
                        <tr class="table-light" data-testid="certificationGroup">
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
