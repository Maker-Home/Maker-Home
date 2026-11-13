{{--
    An admin page the API would not give (App\Services\Admin\AdminPages): its refusal, in the API's own
    words. A record not found and one the person may not reach read the same.
--}}
<x-layouts.admin :title="$title">
    <div class="page-header d-print-none">
        <h1 class="page-title">{{ $title }}</h1>
    </div>
    <x-refusal :refusal="$refusal" />
    <a class="btn btn-secondary" href="{{ route('admin.home') }}">Back to the admin home</a>
</x-layouts.admin>
