{{--
    A portal page whose operation the API refused (App\Services\Portal\PortalResponses): the refusal in the
    API's own words, in the portal's layout.
--}}
<x-layouts.portal :title="$title">
    <x-page-header :title="$title" />
    <x-refusal :refusal="$refusal" />
</x-layouts.portal>
