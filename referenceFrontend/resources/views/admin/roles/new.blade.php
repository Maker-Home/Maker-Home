{{-- The form that makes a role (App\Http\Controllers\Admin\Roles\ShowNewRole). --}}
<x-layouts.admin title="New role">
    <div class="page-header d-print-none">
        <h1 class="page-title">New role</h1>
    </div>
    <x-admin.flash />
    <section class="card" aria-labelledby="newRoleTitle">
        <div class="card-header"><h2 class="card-title" id="newRoleTitle">What the role may do</h2></div>
        <div class="card-body">
            @include('admin.roles.form', ['role' => null, 'apart' => $apart, 'action' => route('admin.roles.create'), 'method' => 'POST', 'submit' => 'Make the role'])
        </div>
    </section>
</x-layouts.admin>
