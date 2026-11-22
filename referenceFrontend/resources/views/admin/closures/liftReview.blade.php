{{--
    The confirm before a closure is lifted (App\Http\Controllers\Admin\Closures\ReviewLiftClosure, EVT-27):
    the reopening announcement's title, then until when it is shown, who sees it on the website and each
    tick ($lines). Its form carries the whole form, the form's idempotency key and the closure's version tag
    ($etag) included, to Lift the closure, which lifts it once and may ask the person to confirm it is
    them; Back, sent to the same address, lifts nothing and draws the form again with what was typed and
    the same key. A form's own page (<x-modal-page>), which the modal that held the form shows in its place.
--}}
@use('App\Http\Controllers\Admin\Closures\LiftClosure')
<x-layouts.admin title="Lift the closure?" width="reading">
    <x-modal-page title="Lift the closure?" id="liftReview" testid="liftReview" save="Lift the closure"
                  :back="route('admin.closures.show', ['closureId' => $closureId])" :action="route('admin.closures.lift', ['closureId' => $closureId])" :etag="$etag">
        @foreach ($input->hidden() as $field)
            <input type="hidden" name="{{ $field['name'] }}" value="{{ $field['value'] }}">
        @endforeach
        <p class="fw-bold mb-2" data-testid="reviewTitle">{{ $input->title }}</p>
        <ul class="mb-0" data-testid="reviewLines">
            @foreach ($lines as $line)
                <li>{{ $line }}</li>
            @endforeach
        </ul>
        <x-slot:actions>
            <button type="submit" class="btn btn-secondary" name="press" value="{{ LiftClosure::BACK }}" data-testid="reviewBack">Back</button>
        </x-slot:actions>
    </x-modal-page>
</x-layouts.admin>
