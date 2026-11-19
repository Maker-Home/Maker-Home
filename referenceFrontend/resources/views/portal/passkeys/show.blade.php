{{--
    The person's own passkeys and security keys (App\Http\Controllers\Portal\Passkeys\ShowPasskeys), under
    the tab How you sign in: a table, which stacks on a phone, of each with when it was added and last
    used and a Remove button, one of another site with that site and the sentence that it works only
    there; and beside it the form that adds a new one. Every form works with script switched off; making
    the passkey itself, on the page this one leads to, does not. Each form holds or changes a way to sign
    in, so each is a page of its own (data-mh-page) and never acts in place.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    $addForm = \App\Http\Controllers\Portal\Passkeys\ShowPasskeys::ADD_FORM;
    $listForm = \App\Http\Controllers\Portal\Passkeys\ShowPasskeys::LIST_FORM;
    $nameFault = $faults->fieldFor($addForm, 'name');
@endphp
<x-layouts.portal :title="\App\Http\Controllers\Portal\Passkeys\ShowPasskeys::TITLE">
    <x-page-header :title="\App\Http\Controllers\Portal\Passkeys\ShowPasskeys::TITLE" :back="route('portal.secondFactors')" back-label="Second factors" />
    @include('portal.security.tabs')
    @include('admin.shared.done')
    <x-grid>
        <x-card title="Your passkeys and security keys" id="passkeysTitle" testid="passkeys" flush>
            @if ($faults->refusalFor($listForm) !== null)
                <div class="card-body pb-0"><x-refusal :refusal="$faults->refusalFor($listForm)" /></div>
            @endif
            @if ($passkeys === [])
                <div class="card-body"><x-empty icon="user" testid="noPasskeys">You have no passkeys or security keys yet.</x-empty></div>
            @else
                <x-table label="Your passkeys and security keys" :headings="['Name', 'Added', 'Last used', 'Remove']" actions>
                    @foreach ($passkeys as $passkey)
                        <tr data-testid="passkey">
                            <td>
                                <span class="fw-bold">{{ $passkey->name }}</span>
                                @unless ($passkey->worksHere)
                                    <span class="d-block text-secondary" data-testid="passkeysNotHere">This one only works at {{ $passkey->origin }}, where you created it. It does not work on this site. Remove it if you no longer sign in there.</span>
                                @endunless
                            </td>
                            <td>{{ $moments->show($passkey->createdAt) }}</td>
                            <td>{{ $moments->show($passkey->lastUsedAt) }}</td>
                            <td>
                                <form method="post" action="{{ route('portal.security.passkeys.remove', ['passkeyId' => $passkey->id]) }}" data-mh-page>
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-outline-danger btn-sm">Remove<span class="visually-hidden"> {{ $passkey->name }}</span></button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <div class="card-footer">
                <p class="form-hint mb-0">You may be asked to confirm it is you before one is removed.</p>
            </div>
        </x-card>
        <x-card title="Add a passkey or security key" id="addPasskeyTitle">
            @if ($faults->refusalFor($addForm) !== null)
                <x-refusal :refusal="$faults->refusalFor($addForm)" />
            @endif
            <form method="post" action="{{ route('portal.security.passkeys.begin') }}" novalidate data-mh-page data-testid="addPasskeyForm">
                @csrf
                <div class="mb-3">
                    <label class="form-label" for="passkeyName">Name</label>
                    <input type="text" @class(['form-control', 'is-invalid' => $nameFault !== null]) id="passkeyName" name="name"
                           value="{{ $faults->form === $addForm ? old('name', '') : '' }}" maxlength="100" autocomplete="off"
                           @if ($nameFault !== null) aria-invalid="true" @endif
                           aria-describedby="passkeyNameHint{{ $nameFault !== null ? ' passkeyNameError' : '' }}">
                    <div class="form-hint" id="passkeyNameHint">What you will call it, such as the phone or the key it is on.</div>
                    @if ($nameFault !== null)
                        <div class="invalid-feedback" id="passkeyNameError">{{ $nameFault }}</div>
                    @endif
                </div>
                <p class="form-hint">You may be asked to confirm it is you. The new passkey works on this site only. You also get new recovery codes, and your old ones stop working.</p>
                @if ($numberAddress)
                    <p class="form-hint" data-testid="passkeysNumberAddress">Passkeys do not work when a site is opened by its IP address, as now. Open the site by its name to add one.</p>
                @endif
                <button type="submit" class="btn btn-primary">Add a passkey or security key</button>
            </form>
        </x-card>
    </x-grid>
</x-layouts.portal>
