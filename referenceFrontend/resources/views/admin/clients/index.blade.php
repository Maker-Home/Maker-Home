{{--
    The registered clients (App\Http\Controllers\Admin\Clients\ListClients), a page at a time: the
    frontends and apps that may send people to sign in. On a phone the table's rows stack. Register an
    app, offered where $mayManage says the API lets the person register one, opens the form in a modal.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
<x-layouts.admin title="Apps">
    <x-page-header title="Apps">
        Sites and apps people sign in to with their account here.
        <x-slot:actions>
            @if ($mayManage)
                <a class="btn btn-primary" href="{{ route('admin.clients.new') }}" data-mh-modal data-testid="newClient">Register an app</a>
            @endif
        </x-slot:actions>
    </x-page-header>
    <x-admin.flash />
    <x-card title="Apps" id="clientsTitle" flush testid="clients">
        @if ($clients->items === [])
            <x-empty testid="noClients">
                No app is registered yet.
                @if ($mayManage)
                    <x-slot:action><a class="btn btn-outline-primary" href="{{ route('admin.clients.new') }}" data-mh-modal>Register an app</a></x-slot:action>
                @endif
            </x-empty>
        @else
            <x-table label="Apps" :headings="['Name', 'Sign-in return addresses', 'Registered']">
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
        <x-admin.pager :cursor="$clients->nextCursor" label="Pages of the apps" footer />
    </x-card>
</x-layouts.admin>
