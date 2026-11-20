{{--
    One client (App\Http\Controllers\Admin\Clients\ShowClient): its name, its id, when it was registered and
    its return addresses. Its actions lead, in the page's header: Edit, which opens the client's form in a modal,
    and Remove, an "are you sure" box that says what stops. Each is drawn disabled, with the kit's sentence,
    where $mayManage says the person lacks the permission to manage clients. Edit's save redraws the head
    and the return addresses in place (ShowClient::PARTS); Remove goes on to the list of apps, a page of
    its own. For this site's own client ($ownClient) the page and the box say what stops working
    and that only a system admin, on the server, restores it; $ownAddresses are the return addresses this
    site uses, one for each of its own addresses.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
<x-layouts.admin :title="$client->name">
    <div id="clientHead" data-mh-part>
        <x-page-header :title="$client->name" :back="route('admin.clients.index')" back-label="Apps">
            <x-slot:actions>
                <x-permitted-action :when="$mayManage" label="Edit" testid="changeClient">
                    <a class="btn btn-outline-primary" href="{{ route('admin.clients.edit', ['clientId' => $client->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Clients\ShowClient::PARTS }}" data-testid="changeClient">Edit</a>
                </x-permitted-action>
                <x-permitted-action :when="$mayManage" label="Remove the app" testid="removeClient">
                    <x-confirm-action id="removeClient" testid="removeClient" label="Remove the app" :title="'Remove '.$client->name.'?'" confirm="Remove" method="delete" page
                                      :action="route('admin.clients.remove', ['clientId' => $client->id])"
                                      :etag="\App\Support\Admin\RecordTags::forForm(request(), null, $client->etag)">
                        @if ($ownClient)
                            <p class="text-danger" data-testid="ownClientWarning">This is the site you are using now. Removing it revokes this site's key, so every page here stops, for you and everyone else. It also signs everyone out, and only a system admin can put it back, on the server.</p>
                        @endif
                        <p class="mb-0">People can no longer sign in to this app, and it can no longer keep anyone signed in. You may be asked to confirm it is you.</p>
                    </x-confirm-action>
                </x-permitted-action>
            </x-slot:actions>
        </x-page-header>
    </div>
    <x-admin.flash />
    @if ($ownClient)
        <div class="alert alert-warning" role="note" data-testid="ownClient">
            <h2 class="alert-title h4">This is the site you are using now</h2>
            <p>Everyone signs in to this site through it. Removing it revokes this site's key, so every page here stops, for you and everyone else, until a system admin registers the site again on the server. The install guide says how. Removing one of the redirect URIs below stops signing in at that URL.</p>
            <p class="mb-0">The redirect URIs this site uses:</p>
            <ul class="mb-0">
                @foreach ($ownAddresses as $address)
                    <li><code>{{ $address }}</code></li>
                @endforeach
            </ul>
        </div>
    @endif
    <x-split>
        <x-slot:side>
            <x-card title="What it is" id="clientFactsTitle" testid="clientFacts">
                <dl class="row mb-0">
                    <dt class="col-5">Registered</dt>
                    <dd class="col-7">{{ $moments->show($client->createdAt) }}</dd>
                    <dt class="col-5">Client ID</dt>
                    <dd class="col-7"><code class="text-break">{{ $client->id }}</code></dd>
                </dl>
            </x-card>
        </x-slot:side>
        <x-card title="Redirect URIs" id="clientAddressesTitle" part="clientAddresses" testid="clientAddresses">
            <p class="form-hint">Where people land after signing in. Sign-in fails for any URL not listed here exactly.</p>
            <ul class="list-unstyled mb-0">
                @foreach ($client->returnAddresses as $address)
                    <li class="text-break"><code>{{ $address }}</code></li>
                @endforeach
            </ul>
        </x-card>
    </x-split>
</x-layouts.admin>
