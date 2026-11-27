{{--
    The registered clients (App\Http\Controllers\Admin\Clients\ListClients), a page at a time: the
    frontends of this system that may send people to sign in. A client's token is all its person may do.
    On a phone the table's rows stack. Register an app opens the form in a modal, and is drawn disabled,
    with the kit's sentence, where the person may not register one. It is
    marked a page (data-mh-page): its save answers with the app's secret shown once, on a page of its own,
    never redrawn into this one.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
<x-notices.from every-refusal />
<x-layouts.admin title="Apps">
    <x-page-header title="Apps">
        Frontends of this system. An app registered here acts as each person who signs in through it.
        <x-slot:actions>
            <x-permitted-action operation="registerClient" label="Register an app" testid="newClient">
                <a class="btn btn-primary" href="{{ route('admin.clients.new') }}" data-mh-modal data-mh-page data-testid="newClient">Register an app</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    <x-card title="Apps" id="clientsTitle" part="clientsList" flush testid="clients">
        @if ($clients->items === [])
            <x-empty testid="noClients">
                No app is registered yet.
                <x-slot:action>
                    <x-permitted-action operation="registerClient" label="Register an app" testid="newClientFromEmpty">
                        <a class="btn btn-outline-primary" href="{{ route('admin.clients.new') }}" data-mh-modal data-mh-page data-testid="newClientFromEmpty">Register an app</a>
                    </x-permitted-action>
                </x-slot:action>
            </x-empty>
        @else
            <x-table label="Apps" :headings="['Name', 'Redirect URIs', 'Registered']">
                @foreach ($clients->items as $client)
                    <tr>
                        <td><a href="{{ route('admin.clients.show', ['clientId' => $client->id]) }}">{{ $client->name }}</a></td>
                        <td>
                            <ul class="list-unstyled mb-0">
                                @foreach ($client->returnAddresses as $address)
                                    <li class="text-break"><code>{{ $address }}</code></li>
                                @endforeach
                            </ul>
                        </td>
                        <td>{{ $moments->show($client->createdAt) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager target="clientsList" :list="$clients" :cursor="$clients->nextCursor" label="Pages of the apps" footer />
    </x-card>
</x-layouts.admin>
