{{--
    The API's refusal to ask for a fresh proof again, for a form kept across a new sign-in
    (App\Http\Controllers\FreshProof\ResumeAfterSignIn), in the API's own words. It is drawn in the layout
    of the face the form belongs to (App\Support\Admin\Face), with that face's way home.
--}}
<x-layouts.face :face="$face" title="Prove it is you">
    <div class="page-header d-print-none">
        <h1 class="page-title">Prove it is you</h1>
    </div>
    <x-refusal :refusal="$refusal" />
    <a class="btn btn-secondary" href="{{ route($face->homeRoute()) }}">{{ $face->homeLabel() }}</a>
</x-layouts.face>
