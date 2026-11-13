{{-- One client (App\Http\Controllers\Admin\Clients\ShowClient): the form that changes it, and removing it behind a dialog. --}}
@inject('moments', 'App\Services\Admin\Moments')
<x-layouts.admin :title="$client->name">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col">
                <h1 class="page-title">{{ $client->name }}</h1>
                <p class="text-secondary mb-0">Client id <code>{{ $client->id }}</code>; registered {{ $moments->show($client->createdAt) }}</p>
            </div>
            <div class="col-auto">
                <button type="button" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#removeClient">Remove the client</button>
            </div>
        </div>
    </div>
    <x-admin.flash />
    <section class="card" aria-labelledby="changeClientTitle">
        <div class="card-header"><h2 class="card-title" id="changeClientTitle">Change it</h2></div>
        <div class="card-body">
            @include('admin.clients.form', ['client' => $client, 'action' => route('admin.clients.change', ['clientId' => $client->id]), 'method' => 'PATCH', 'submit' => 'Save the client'])
        </div>
    </section>
    <div class="modal modal-blur fade" id="removeClient" tabindex="-1" aria-labelledby="removeClientTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <form method="post" action="{{ route('admin.clients.remove', ['clientId' => $client->id]) }}">
                    @csrf
                    @method('DELETE')
                    <div class="modal-header">
                        <h2 class="modal-title h3" id="removeClientTitle">Remove {{ $client->name }}?</h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">The client can no longer send people to sign in, exchange a code or renew a token. You will be asked to prove it is you again.</div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Keep it</button>
                        <button type="submit" class="btn btn-danger">Remove</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-layouts.admin>
