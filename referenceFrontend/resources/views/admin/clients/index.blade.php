{{--
    The registered clients (App\Http\Controllers\Admin\Clients\ListClients), a page at a time: the
    frontends of this system that may send people to sign in. A client's token is all its person may do.
    Each app's name leads to its page, carrying the list's address ($from), so the page steps through the
    list. On a phone the table's rows stack. Register an app opens the form in a modal, and is drawn disabled,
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
            <x-button variant="primary" :href="route('admin.clients.new')" modal testid="newClient" data-mh-page operation="registerClient">Register an app</x-button>
        </x-slot:actions>
    </x-page-header>
    <x-card title="Apps" id="clientsTitle" part="clientsList" flush testid="clients">
        @if ($clients->items === [])
            <x-empty testid="noClients">
                No app is registered yet.
                <x-slot:action>
                    <x-button :href="route('admin.clients.new')" modal testid="newClientFromEmpty" data-mh-page operation="registerClient">Register an app</x-button>
                </x-slot:action>
            </x-empty>
        @else
            <x-table label="Apps" :headings="['Name', 'Redirect URIs', 'Registered']">
                @foreach ($clients->items as $client)
                    <tr>
                        <td><a href="{{ route('admin.clients.show', ['clientId' => $client->id, ...$from]) }}">{{ $client->name }}</a></td>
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
