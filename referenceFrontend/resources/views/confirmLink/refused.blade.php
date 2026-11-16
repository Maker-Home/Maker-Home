{{--
    The API's refusal to send or to open a reauthentication's emailed link, in the API's own words
    (App\Http\Controllers\ConfirmLink). It is drawn in the layout of the face given, with its way home.
--}}
<x-layouts.face :face="$face" title="Confirm it is you">
    <div class="page-header d-print-none">
        <h1 class="page-title">Confirm it is you</h1>
    </div>
    <x-refusal :refusal="$refusal" />
    <a class="btn btn-secondary" href="{{ route($face->homeRoute()) }}">{{ $face->homeLabel() }}</a>
</x-layouts.face>
