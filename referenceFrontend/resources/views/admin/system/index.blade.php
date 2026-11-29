{{--
    The System status page (App\Http\Controllers\Admin\System\ShowSystemStatus, ADM-17): the head, then
    three cards; what Try again left is said by the page's notice (<x-notices>), and so is its refusal
    where the list shows no row of the migration it named. The Database card (admin.system.database) and the
    Server card (admin.system.server) are drawn from readSystemStatus ($status), with its refusal
    ($statusRefusal) in their place. The Migrations card (admin.system.migrations) is the list's bar over
    its results. Nothing on the page changes the database. The cards show the status as it was when the
    page was loaded, and the browser's reload shows it as it now is.
--}}
@php
    $database = $status?->database;
@endphp
<x-layouts.admin title="System status">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="System status">Where the database's migrations stand, and how the server's background work is doing. Nothing on this page changes the database.</x-page-header>
    <x-grid>
        @include('admin.system.database', ['database' => $database])
        @include('admin.system.server')
    </x-grid>
    @include('admin.system.migrations')
</x-layouts.admin>
