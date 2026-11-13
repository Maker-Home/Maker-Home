{{-- The form that registers a client (App\Http\Controllers\Admin\Clients\ShowNewClient). --}}
<x-layouts.admin title="Register a client">
    <div class="page-header d-print-none">
        <h1 class="page-title">Register a client</h1>
    </div>
    <x-admin.flash />
    <section class="card" aria-labelledby="newClientTitle">
        <div class="card-header"><h2 class="card-title" id="newClientTitle">The client</h2></div>
        <div class="card-body">
            @include('admin.clients.form', ['client' => null, 'action' => route('admin.clients.register'), 'method' => 'POST', 'submit' => 'Register the client'])
        </div>
    </section>
</x-layouts.admin>
