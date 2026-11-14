{{--
    A form already sent again after a proof, sent a second time: a second press of Finish
    (App\Http\Middleware\ResumeAfterFreshProof). Nothing was sent this time. A secret the first sending
    made is shown once, on the page that answered it, and cannot be shown again. It is drawn in the face
    of the form, whose address the second press was sent to, with that face's way home.
--}}
@php($face = \App\Support\Admin\Face::of(request()->getPathInfo()))
<x-layouts.face :face="$face" title="Already sent">
    <div class="page-header d-print-none">
        <h1 class="page-title">Already sent</h1>
    </div>
    <div class="card" data-testid="alreadySent">
        <div class="card-body">
            <p>What you asked was sent when Finish was first pressed, and nothing was sent again. If it made a key, a token or a secret that you did not see, it cannot be shown again: replace it, and the new one is shown.</p>
            <a class="btn btn-secondary" href="{{ route($face->homeRoute()) }}">{{ $face->homeLabel() }}</a>
        </div>
    </div>
</x-layouts.face>
