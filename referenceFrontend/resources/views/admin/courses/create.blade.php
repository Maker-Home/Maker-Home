{{--
    A new course (App\Http\Controllers\Admin\Courses\ShowCreateCourse, EVT-1): a form's own page
    (<x-modal-page>), which the list of courses opens in a modal and which is a page of its own with
    script off. $idempotencyKey is the key the form sends, so a second press makes no second course;
    $currency is the organization's currency, which its prices are typed in.
--}}
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin title="New course" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.shared.done')
    <x-modal-page title="New course" id="courseNew" testid="courseForm" save="Create the course"
                  :back="route('admin.courses.index')" :action="route('admin.courses.store')"
                  :refusal="$faults->refusalFor('course')">
        <x-slot:line>What it is, who can attend, and what every class of it starts from.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @include('admin.courses.fields', ['course' => null])
    </x-modal-page>
</x-layouts.admin>
