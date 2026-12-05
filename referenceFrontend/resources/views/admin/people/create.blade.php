{{--
    A new person's page (App\Http\Controllers\Admin\People\ShowCreatePerson, MEM-1, D317), which the list's New
    person leads to: the person's page empty, a page that is its form, under the record head (<x-record-head>,
    the part #personHead) with Back alone to the list ($steps), Create where Save stands, and no More and no
    Discard. Its one section is the Details section of a person's page with no person
    (admin.people.detailsSection), so the head draws no links. The form is sent as a page, its refusal drawn at
    the top of it and a field's beside the field with what was typed kept, and Create can be pressed from the
    start. Where the person may not make a person ($saveWhyOff, the kit's sentence) the fields and Create are
    drawn disabled with it. The section is one column of headed groups beside the Photo card and What happens
    next, which says a new person gets no sign-in. Create leads to the new person's page. The page loads
    public/assets/camera.js for the photo field and public/assets/newPerson.js for the Guardian group.
--}}
@use('App\Http\Controllers\Admin\People\CreatePerson')
@use('App\Http\Controllers\Admin\People\ShowPerson')
<x-layouts.admin title="New person">
    <x-slot:scripts>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        <script src="/assets/newPerson.js?v={{ (int) filemtime(public_path('assets/newPerson.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head title="New person" :steps="$steps" :form="ShowPerson::FORM_ID" save="Create" :save-why-off="$saveWhyOff" part="personHead" :changed="$faults->form === CreatePerson::FORM" />
    <div class="mh-record">
        @include('admin.people.detailsSection', ['person' => null])
    </div>
</x-layouts.admin>
