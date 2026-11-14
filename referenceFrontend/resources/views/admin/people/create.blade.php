{{-- A new person, with no sign-in (App\Http\Controllers\Admin\People\ShowCreatePerson, MEM-1). $idempotencyKey is the key the form sends, so a second press makes no second person. --}}
<x-layouts.admin title="New person">
    <div class="page-header d-print-none">
        <div class="page-pretitle"><a href="{{ route('admin.people.index') }}">People</a></div>
        <h1 class="page-title">New person</h1>
    </div>
    <section class="card" aria-labelledby="createTitle">
        <div class="card-header"><h2 class="card-title" id="createTitle">Their record</h2></div>
        <div class="card-body">
            @include('admin.shared.done')
            @include('admin.shared.formRefusal', ['form' => 'create'])
            <form method="post" action="{{ route('admin.people.store') }}" data-testid="createPerson">
                @csrf
                <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                @include('admin.shared.field', ['form' => 'create', 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off'])
                @include('admin.shared.field', ['form' => 'create', 'field' => 'dateOfBirth', 'name' => 'dateOfBirth', 'label' => 'Date of birth', 'type' => 'date', 'autocomplete' => 'off'])
                @include('admin.people.detailsFields', ['form' => 'create', 'person' => null])
                <button type="submit" class="btn btn-primary">Add the person</button>
            </form>
        </div>
    </section>
</x-layouts.admin>
