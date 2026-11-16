{{--
    An answer of the dialog that nothing waits for (App\Services\Admin\Reauthentications::answer()): what it
    confirmed was cancelled, has run out, was asked in another browser, or belongs to someone else. It is
    drawn in the face of the address it was sent to, with that face's way home.
--}}
@php($face = \App\Support\Admin\Face::of(request()->getPathInfo()))
<x-layouts.face :face="$face" title="Nothing waits">
    <div class="page-header d-print-none">
        <h1 class="page-title">Nothing waits</h1>
    </div>
    <div class="card" data-testid="nothingWaits">
        <div class="card-body">
            <p>Nothing here waits for you to confirm it is you. It may have run out or been cancelled. Start again from the page you were on.</p>
            <a class="btn btn-secondary" href="{{ route($face->homeRoute()) }}">{{ $face->homeLabel() }}</a>
        </div>
    </div>
</x-layouts.face>
