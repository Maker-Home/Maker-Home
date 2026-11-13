{{--
    An admin page whose operation the API refused (App\Services\Admin\AdminAnswers::refusedPage(),
    App\Services\Admin\IntegrationScreenAnswers::unreadable()): the refusal in the API's own words.
--}}
<x-layouts.admin :title="$title">
    <div class="page-header d-print-none">
        <h1 class="page-title">{{ $title }}</h1>
    </div>
    <x-refusal :refusal="$refusal" />
</x-layouts.admin>
