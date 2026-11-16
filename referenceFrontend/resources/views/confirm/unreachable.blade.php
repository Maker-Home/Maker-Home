{{--
    An answer of the dialog given while the member system could not say who is signed in
    (App\Services\Admin\Reauthentications::answer()). Nothing was sent, and what the person asked still waits.
    It is drawn in the face of the address it was sent to.
--}}
@php($face = \App\Support\Admin\Face::of(request()->getPathInfo()))
<x-layouts.face :face="$face" title="Try again in a moment">
    <div class="page-header d-print-none">
        <h1 class="page-title">Try again in a moment</h1>
    </div>
    <div class="card" data-testid="confirmUnreachable">
        <div class="card-body">
            <p class="mb-0">The member system cannot be reached just now, so nothing was sent. What you asked still waits for a few minutes: go back and press Confirm again.</p>
        </div>
    </div>
</x-layouts.face>
