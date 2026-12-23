{{--
    The System status page for a system admin (ADM-17): the Database card and the Server card, drawn from
    readSystemStatus ($status, with its refusal $statusRefusal in their place), and the Migrations card,
    the list's bar over its results. Nothing on the page changes the database.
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
