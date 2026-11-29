{{--
    The review before a closure is lifted (App\Http\Controllers\Admin\Closures\ReviewLiftClosure, EVT-27), a
    step of the act drawn as a page of its own, as a certification's review is: the reopening announcement's
    title, then until when it is shown, who sees it on the website and each tick ($lines). Its one form carries
    the whole of the act's form, the form's idempotency key and the closure's version tag ($etag) included, to
    the lifting's address, the act's page's own, with the place the closure's page was opened from ($kept) in
    its query and among its fields, so the form sent again after the dialog keeps it: Lift the closure lifts it
    once and may ask the person to confirm it is them, the dialog drawn over the act's page; Back lifts
    nothing and draws the act's page again with what was typed and the same key.
--}}
@use('App\Http\Controllers\Admin\Closures\LiftClosure')
<x-layouts.admin title="Lift the closure?">
    <x-page-header title="Lift the closure?">Nothing is lifted yet. Check the announcement, then lift the closure.</x-page-header>
    <form method="post" action="{{ route('admin.closures.lift', ['closureId' => $closureId, ...$kept]) }}" data-mh-page data-testid="liftReview">
        @csrf
        <x-record-tag :etag="$etag" />
        @foreach ($input->hidden() as $field)
            <input type="hidden" name="{{ $field['name'] }}" value="{{ $field['value'] }}">
        @endforeach
        @foreach ($kept as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <section class="card mb-3" aria-labelledby="liftReviewTitle" data-testid="liftReviewAnnouncement">
            <div class="card-header"><h2 class="card-title" id="liftReviewTitle">Reopening announcement</h2></div>
            <div class="card-body">
                <p class="fw-bold mb-2" data-testid="reviewTitle">{{ $input->title }}</p>
                <ul class="mb-0" data-testid="reviewLines">
                    @foreach ($lines as $line)
                        <li>{{ $line }}</li>
                    @endforeach
                </ul>
            </div>
        </section>
        <p class="form-hint">You may be asked to confirm it is you.</p>
        <div class="btn-list">
            <x-button variant="primary" testid="reviewLift">Lift the closure</x-button>
            <x-button name="press" :value="LiftClosure::BACK" testid="reviewBack">Back</x-button>
        </div>
    </form>
</x-layouts.admin>
