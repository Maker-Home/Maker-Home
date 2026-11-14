{{--
    An admin page whose operation the API refused (App\Services\Admin\AdminAnswers::refusedPage(),
    App\Services\Admin\IntegrationScreenAnswers::unreadable()): the refusal in the API's own words. A record
    not found and one the person may not reach read the same. The one refused page of the admin screens.
--}}
<x-layouts.admin :title="$title">
    <div class="page-header d-print-none">
        <h1 class="page-title">{{ $title }}</h1>
    </div>
    <x-refusal :refusal="$refusal" />
    <a class="btn btn-secondary" href="{{ route('admin.home') }}">Back to the admin home</a>
</x-layouts.admin>
