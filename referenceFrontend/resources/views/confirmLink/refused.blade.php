{{--
    The API's refusal to send or to open a reauthentication's emailed link, in the API's own words
    (App\Http\Controllers\ConfirmLink). It is drawn in the layout of the face given, with its way home.
--}}
<x-layouts.face :face="$face" title="Confirm it is you">
    <x-page-header title="Confirm it is you" />
    <x-refusal :refusal="$refusal" />
    <x-button :href="route($face->homeRoute())">{{ $face->homeLabel() }}</x-button>
</x-layouts.face>
