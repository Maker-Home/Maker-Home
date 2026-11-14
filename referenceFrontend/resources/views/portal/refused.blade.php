{{--
    A portal page whose operation the API refused (App\Services\Portal\PortalAnswers): the refusal in the
    API's own words, in the portal's layout.
--}}
<x-layouts.portal :title="$title">
    <div class="page-header d-print-none">
        <h1 class="page-title">{{ $title }}</h1>
    </div>
    <x-refusal :refusal="$refusal" />
</x-layouts.portal>
