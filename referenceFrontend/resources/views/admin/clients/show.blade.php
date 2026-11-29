{{--
    One app, a registered client, a page that is its form (App\Http\Controllers\Admin\Clients\ShowClient, API-14,
    ADM-1, D317). Under its head (<x-record-head>, the part #clientHead), which stays in view: the way back and
    stepping ($steps), its name; Save, which sends the form, with Discard and "Unsaved changes", drawn disabled
    with $saveWhyOff where the person may not change apps (changeClient); and More, which holds Remove the app,
    an "are you sure" box that says what stops, carries the app's version tag as it was read, says it may ask to
    confirm it is you, and is sent as a page of its own (page), since it goes on to where the page was opened
    from, or to the list of apps; it is drawn disabled with the kit's sentence for a person who may not make its
    call. Every address of the page that comes back to it keeps where it was opened from ($kept).

    For this site's own client ($ownClient) the page says, over the form, what stops working and that only a
    system admin, on the server, restores it, and names the return addresses this site uses ($ownAddresses, one
    for each of its own addresses), which must stay; the remove box says it too.

    The part #clientDetails holds the form (#clientForm, PATCH to the page's own address, acting in place), with
    $etag, its refusal, the place it was opened from as a hidden field, so it survives the dialog that confirms
    it is you, and in hidden fields the name and the return addresses as drawn, so a form sent unchanged sends
    nothing. It is one section, so the head draws no links: Name and Redirect URIs (admin.clients.form), open
    where $fieldsOpen, then when it was registered and its Client ID as text. After a refusal what was typed is
    put back and each field the API names is marked.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\Http\Controllers\Admin\Clients\ChangeClient')
@use('App\Http\Controllers\Admin\Clients\ShowClient')
@use('App\Support\Admin\Lists\ListAddress')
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
            <x-permitted-action item operation="removeClient" label="Remove the app" testid="removeClient">
                <x-confirm-action item id="removeClient" testid="removeClient" label="Remove the app" :title="'Remove '.$client->name.'?'" confirm="Remove" method="delete" page
                                  :action="route('admin.clients.remove', ['clientId' => $client->id, ...$kept])"
                                  :etag="RecordTags::forForm(request(), null, $client->etag)">
                    <x-slot:fields>@isset($kept[ListAddress::FIELD])<input type="hidden" name="{{ ListAddress::FIELD }}" value="{{ $kept[ListAddress::FIELD] }}">@endisset</x-slot:fields>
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
                @if (isset($kept[ListAddress::FIELD]))
                    <input type="hidden" name="{{ ListAddress::FIELD }}" value="{{ $kept[ListAddress::FIELD] }}">
                @endif
                <input type="hidden" name="{{ ChangeClient::DRAWN_NAME }}" value="{{ $client->name }}">
                <input type="hidden" name="{{ ChangeClient::DRAWN_ADDRESSES }}" value="{{ implode("\n", $client->returnAddresses) }}">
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
