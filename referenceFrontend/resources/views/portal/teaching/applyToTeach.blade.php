{{--
    I can teach that! (App\Http\Controllers\Portal\Teaching\ShowApplyToTeach, EVT-41, POR-12), a page of
    its own made for a phone (<x-modal-page>), the course's name ($line) under its title. One field, What
    you know about it, required, and Submit. A refusal is drawn at the top in the server's words and at the
    field, what was typed kept. $idempotencyKey is the key the form sends, so a second press applies once.
--}}
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" id="applyToTeach" testid="applyToTeachForm" save="Submit"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)">
        <x-slot:line>{{ $line }}</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="courseId" value="{{ $courseId }}">
        @include('admin.shared.field', ['form' => $form, 'field' => 'note', 'name' => 'note', 'label' => 'What you know about it', 'type' => 'textarea', 'required' => true])
    </x-modal-page>
</x-layouts.portal>
