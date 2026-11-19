{{--
    The Agreements page (App\Http\Controllers\Admin\Agreements\ListAgreements, AGR-1, AGR-3): $agreements
    is a page of the API's list and $cursor the page's cursor. Each row names the agreement, the version
    people sign now with when it took effect and a link to its text, how long a signature counts and
    whether it holds memberships (AgreementWords). Add agreement, and on each row Edit and Publish a new
    version, each open its form in a modal, and are drawn disabled where the person may not manage
    agreements ($mayManage). On a phone the table is a stack of blocks. Each modal's save comes back to the
    list as the person had it and redraws it in place (agreementsList), with its sentence as the notice.
    $notChanged is the one sentence of a version published whose change of expiry the API refused, or
    null: it is said as a notice that stays (role="alert").
--}}
@use('App\Support\Admin\AgreementWords')
<x-layouts.admin title="Agreements">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Agreements">
        What people sign, such as the liability waiver. A change of wording is a new version, and everyone who signed an earlier one stays current.
        <x-slot:actions>
            <x-permitted-action :when="$mayManage" label="Add agreement" testid="addAgreement">
                <a class="btn btn-primary" href="{{ route('admin.agreements.new') }}" data-mh-modal data-mh-target="agreementsList" data-testid="addAgreement">Add agreement</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    @if ($notChanged !== null)
        <div class="alert alert-warning" role="alert" data-mh-notice data-testid="expiryNotChanged">{{ $notChanged }}</div>
    @endif
    <x-card title="Agreements" id="agreementsTitle" part="agreementsList" flush testid="agreements">
        @if ($agreements->items === [])
            <x-empty testid="noAgreements">No agreement yet. Nobody is asked to sign anything.</x-empty>
        @else
            <x-table label="Agreements" :headings="['Name', 'Version', 'A signature counts', 'Holds memberships']" actions>
                @foreach ($agreements->items as $agreement)
                    <tr data-testid="agreementRow">
                        <td>{{ $agreement->name }}</td>
                        <td>
                            <a href="{{ route('admin.agreements.version', ['agreementKey' => $agreement->key, 'versionNumber' => $agreement->currentVersion->number]) }}" data-testid="readVersion">Version {{ $agreement->currentVersion->number }}</a>
                            <div class="text-secondary small">Since <x-moment :at="$agreement->currentVersion->takesEffectAt" /></div>
                        </td>
                        <td>{{ AgreementWords::lifetime($agreement->signatureLifetimeDays) }}</td>
                        <td>{{ AgreementWords::holds($agreement->holdsMembershipsFrom) }}</td>
                        <td>
                            <div class="btn-list">
                                <x-permitted-action :when="$mayManage" label="Edit" testid="changeAgreement" small>
                                    <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.agreements.edit', ['agreementKey' => $agreement->key]) }}" data-mh-modal data-mh-target="agreementsList" data-testid="changeAgreement">Edit<span class="visually-hidden"> {{ $agreement->name }}</span></a>
                                </x-permitted-action>
                                <x-permitted-action :when="$mayManage" label="Publish a new version" testid="publishVersion" small>
                                    <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.agreements.newVersion', ['agreementKey' => $agreement->key]) }}" data-mh-modal data-mh-target="agreementsList" data-testid="publishVersion">Publish a new version<span class="visually-hidden"> of {{ $agreement->name }}</span></a>
                                </x-permitted-action>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager target="agreementsList" footer :first="$cursor !== null ? route('admin.agreements.index') : null" :next="$agreements->nextCursor !== null ? route('admin.agreements.index', ['cursor' => $agreements->nextCursor]) : null" label="Pages of the agreements" />
    </x-card>
</x-layouts.admin>
