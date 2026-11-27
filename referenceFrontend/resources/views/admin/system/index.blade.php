{{--
    The System status page (App\Http\Controllers\Admin\System\ShowSystemStatus, ADM-17): the head, then
    three cards; what Try again left is said by the page's notice (<x-notices>), and so is its refusal
    where the list shows no row of the migration it named. The Database card (admin.system.database) and the
    Server card (admin.system.server) are drawn from readSystemStatus ($status), with its refusal
    ($statusRefusal) in their place. The Migrations card (admin.system.migrations) is the list's bar over
    its results. Nothing on the page changes the database.

    One part reads itself again: while a migration's deferred steps run or wait, the Database card, which
    redraws the results and the Server card from the same answer; otherwise the Server card alone.
--}}
@php
    use App\Http\Controllers\Admin\System\ShowSystemStatus;

    $database = $status?->database;
    $databaseReads = $database !== null && ($database->stepsRunning !== [] || $database->stepsWaiting !== []);
@endphp
<x-layouts.admin title="System status">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="System status">Where the database's migrations stand, and how the server's background work is doing. Nothing on this page changes the database.</x-page-header>
    <x-grid>
        @include('admin.system.database', ['database' => $database, 'reads' => $databaseReads])
        @include('admin.system.server', ['reads' => ! $databaseReads])
    </x-grid>
    @include('admin.system.migrations')
</x-layouts.admin>
