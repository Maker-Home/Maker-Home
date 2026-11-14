{{-- The registered clients (App\Http\Controllers\Admin\Clients\ListClients), a page at a time. --}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
<x-layouts.admin title="Clients">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col"><h1 class="page-title">Clients</h1></div>
            <div class="col-auto"><a class="btn btn-primary" href="{{ route('admin.clients.new') }}">Register a client</a></div>
        </div>
    </div>
    <x-admin.flash />
    <section class="card" aria-labelledby="clientsTitle" data-testid="clients">
        <div class="card-header"><h2 class="card-title" id="clientsTitle">Frontends and apps</h2></div>
        <div class="table-responsive" tabindex="0" role="region" aria-label="The clients, which scroll sideways on a narrow screen">
            <table class="table card-table table-vcenter">
                <thead>
                    <tr><th scope="col">Name</th><th scope="col">Returns to</th><th scope="col">Registered</th></tr>
                </thead>
                <tbody>
                    @forelse ($clients->items as $client)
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
                    @empty
                        <tr><td colspan="3">No clients.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer"><x-admin.pager :cursor="$clients->nextCursor" label="Pages of the clients" /></div>
    </section>
</x-layouts.admin>
