{{--
    One app, a registered client, a page that is its form under its head, with Delete in More (API-14, ADM-1). $steps is the way back and the stepping, $saveWhyOff why Save is drawn disabled, $etag its version
    tag, $fieldsOpen whether the fields are open, $ownClient whether it is this site's own client, when the page
    says over the form what stops working and that only a system admin restores it, with $ownAddresses, the
    return addresses this site uses, which must stay, and $kept the page it was opened from, which every address
    of the page keeps and the form carries as a hidden field, so it survives the dialog that confirms it is you.
    Delete is sent as a page of its own, since it goes on to where the page was opened from or to the list, and
    says what stops and that it may ask to confirm it is you. The name and the return addresses are sent as
    drawn, so a form sent unchanged sends nothing; after a refusal what was typed is put back and each field the
    API names is marked.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\Http\Controllers\Admin\Clients\ChangeClient')
@use('App\Http\Controllers\Admin\Clients\ShowClient')
@use('App\Support\Admin\Lists\ListUrl')
@use('App\Support\Admin\RecordTags')
@php
    $form = ChangeClient::FORM;
    $refused = $faults->refusalFor($form);
@endphp
<x-layouts.admin :title="$client->name">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$client->name" :steps="$steps" part="clientHead" :form="ShowClient::FORM_ID" :save-why-off="$saveWhyOff"
                   :discard="route('admin.clients.show', ['clientId' => $client->id, ...$kept])" :redraw="ShowClient::DETAILS" :changed="$faults->form === $form">
        <x-slot:actions>
            <x-permitted-action item operation="removeClient" label="Delete" testid="removeClient">
                <x-confirm-action item id="removeClient" testid="removeClient" label="Delete" :title="'Delete '.$client->name.'?'" confirm="Delete" method="delete" page
                                  :action="route('admin.clients.remove', ['clientId' => $client->id, ...$kept])"
                                  :etag="RecordTags::forForm(request(), null, $client->etag)">
                    <x-slot:fields>@isset($kept[ListUrl::FIELD])<input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">@endisset</x-slot:fields>
                    @if ($ownClient)
                        <p class="text-danger" data-testid="ownClientWarning">This is the site you are using now. Removing it revokes this site's key, so every page here stops, for you and everyone else. It also signs everyone out, and only a system admin can put it back, on the server.</p>
                    @endif
                    <p class="mb-0">People can no longer sign in to this app, and it can no longer keep anyone signed in. You may be asked to confirm it is you.</p>
                </x-confirm-action>
            </x-permitted-action>
        </x-slot:actions>
    </x-record-head>
    <div class="mh-record">
        @if ($ownClient)
            <x-alert tone="warning" title="This is the site you are using now" role="note" data-testid="ownClient">
                <p>Everyone signs in to this site through it. Removing it revokes this site's key, so every page here stops, for you and everyone else, until a system admin registers the site again on the server. The install guide says how. Removing one of the redirect URIs below stops signing in at that URL.</p>
                <p class="mb-0" data-testid="ownClientAddresses">Keep these redirect URIs, or nobody can sign in here, you included:</p>
                <ul class="mb-0">
                    @foreach ($ownAddresses as $address)
                        <li><code>{{ $address }}</code></li>
                    @endforeach
                </ul>
            </x-alert>
        @endif
        <div id="clientDetails" data-mh-part>
            <form id="{{ ShowClient::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.clients.change', ['clientId' => $client->id, ...$kept]) }}"
                  data-mh-target="{{ \App\Http\Controllers\Admin\Clients\ShowClient::DETAILS }}" data-testid="clientForm">
                @csrf
                @method('PATCH')
                <x-record-tag :etag="$etag" />
                @if (isset($kept[ListUrl::FIELD]))
                    <input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">
                @endif
                <input type="hidden" name="{{ ChangeClient::DRAWN_NAME }}" value="{{ $client->name }}">
                <input type="hidden" name="{{ ChangeClient::DRAWN_ADDRESSES }}" value="{{ implode("\n", $client->redirectUris) }}">
                @if ($refused !== null)
                    <div class="mh-record__refusal" data-testid="clientRefused"><x-refusal :refusal="$refused" /></div>
                @endif
                <x-record-section id="clientSection" title="App" card testid="sectionClient">
                    <fieldset @disabled(! $fieldsOpen) data-testid="clientFields">
                        @if ($saveWhyOff !== null)
                            <div class="form-hint mb-3" data-testid="clientNoPermission">{{ $saveWhyOff }}</div>
                        @else
                            <div class="form-hint mb-3" data-testid="clientSaveLine">Saving may ask you to confirm it is you.</div>
                        @endif
                        @include('admin.clients.form', ['client' => $client, 'refused' => $refused])
                    </fieldset>
                    <dl class="row mb-0" data-testid="clientFacts">
                        <dt class="col-5">Registered</dt>
                        <dd class="col-7">{{ $moments->show($client->createdAt) }}</dd>
                        <dt class="col-5">Client ID</dt>
                        <dd class="col-7"><code class="text-break">{{ $client->id }}</code></dd>
                    </dl>
                </x-record-section>
            </form>
        </div>
    </div>
</x-layouts.admin>
