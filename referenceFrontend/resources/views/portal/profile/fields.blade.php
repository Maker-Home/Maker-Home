{{--
    The form that sets the person's values of the fields the organization defines for itself
    (App\Http\Controllers\Portal\Profile\ShowFieldsForm): a form's own page (<x-modal-page>), which the
    profile opens in a modal over itself. One text field for each field ($fields), named as the
    organization names it, starting from the value on record ($values) or after a refusal from what was
    typed. With no field to fill in it says so and draws no form.
    It carries $etag, the version tag of the record it was drawn with (App\Support\Admin\RecordTags).
--}}
@use('App\Http\Controllers\Portal\Profile\SetFields')
@use('App\Http\Controllers\Portal\Profile\ShowFieldsForm')
<x-layouts.portal :title="ShowFieldsForm::TITLE" width="reading">
    @if ($fields === [])
        <section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="{{ ShowFieldsForm::TITLE }}" data-mh-modal-title-id="profileFieldsTitle" aria-labelledby="profileFieldsTitle">
            <header class="mh-modal__header">
                <h1 class="mh-modal__title" id="profileFieldsTitle">{{ ShowFieldsForm::TITLE }}</h1>
            </header>
            <p data-testid="profileFieldsNone">There is nothing more to fill in.</p>
            <footer class="mh-modal__actions">
                <a class="btn btn-link" href="{{ $back }}" data-mh-modal-close>Back</a>
            </footer>
        </section>
    @else
        <x-modal-page :title="ShowFieldsForm::TITLE" id="profileFields" testid="profileFieldsForm" save="Save the details" method="put"
                      :back="$back" :action="$action" :refusal="$faults->refusalFor(SetFields::FORM)" :etag="$etag"
                      line="Leave a field empty to clear it.">
            @foreach ($fields as $field)
                @include('portal.shared.field', [
                    'form' => SetFields::FORM,
                    'field' => SetFields::VALUES_FIELD.'.'.$field->key,
                    'name' => SetFields::VALUES_FIELD.'['.$field->key.']',
                    'label' => $field->name,
                    'value' => $values[$field->key] ?? '',
                ])
            @endforeach
        </x-modal-page>
    @endif
</x-layouts.portal>
