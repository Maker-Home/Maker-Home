{{--
    The blocked addresses (App\Http\Controllers\Admin\Limits\ListBlockedAddresses), a page at a time: the
    form that blocks one, and lifting each behind a dialog.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $refused = $refused instanceof \App\Support\Api\ShownRefusal ? $refused : null;
@endphp
<x-layouts.admin title="Blocked addresses">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col"><h1 class="page-title">Blocked addresses</h1></div>
            <div class="col-auto"><a class="btn btn-outline-secondary" href="{{ route('admin.limits.index') }}">Rate limits</a></div>
        </div>
    </div>
    <x-admin.flash />
    <div class="row row-cards">
        <div class="col-12 col-lg-7">
            <section class="card" aria-labelledby="blockedTitle" data-testid="blockedAddresses">
                <div class="card-header"><h2 class="card-title" id="blockedTitle">Every request from these is refused</h2></div>
                <div class="list-group list-group-flush">
                    @forelse ($blocked->items as $block)
                        <div class="list-group-item">
                            <div class="row align-items-center g-2">
                                <div class="col">
                                    <code>{{ $block->range }}</code>
                                    <div>{{ $block->reason }}</div>
                                    <div class="text-secondary">Blocked {{ $moments->show($block->createdAt) }}; lifts {{ $moments->show($block->endsAt, 'when lifted') }}</div>
                                </div>
                                <div class="col-auto">
                                    <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#lift-{{ $block->id }}" data-testid="lift-{{ $block->id }}">Lift<span class="visually-hidden"> the block of {{ $block->range }}</span></button>
                                </div>
                            </div>
                        </div>
                        <div class="modal modal-blur fade" id="lift-{{ $block->id }}" tabindex="-1" aria-labelledby="lift-{{ $block->id }}-title" aria-hidden="true">
                            <div class="modal-dialog modal-dialog-centered" role="document">
                                <div class="modal-content">
                                    <form method="post" action="{{ route('admin.limits.unblock', ['blockedAddressId' => $block->id]) }}">
                                        @csrf
                                        @method('DELETE')
                                        <div class="modal-header">
                                            <h2 class="modal-title h3" id="lift-{{ $block->id }}-title">Lift the block of {{ $block->range }}?</h2>
                                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                        </div>
                                        <div class="modal-body">Requests from it are answered again, within the rate limits.</div>
                                        <div class="modal-footer">
                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Keep it blocked</button>
                                            <button type="submit" class="btn btn-primary">Lift the block</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    @empty
                        <div class="list-group-item">Nothing is blocked.</div>
                    @endforelse
                </div>
                <div class="card-footer"><x-admin.pager :cursor="$blocked->nextCursor" label="Pages of the blocked addresses" /></div>
            </section>
        </div>
        <div class="col-12 col-lg-5">
            <section class="card" aria-labelledby="blockTitle">
                <div class="card-header"><h2 class="card-title" id="blockTitle">Block an address</h2></div>
                <div class="card-body">
                    <form method="post" action="{{ route('admin.limits.block') }}" novalidate data-testid="blockForm">
                        @csrf
                        <div class="mb-3">
                            <label class="form-label required" for="blockRange">Address or range</label>
                            <input type="text" @class(['form-control', 'font-monospace', 'is-invalid' => $refused?->concerns('range')]) id="blockRange" name="range" value="{{ old('range', '') }}" required minlength="2" maxlength="49" spellcheck="false" aria-describedby="blockRangeHint blockRangeError">
                            <div class="form-hint" id="blockRangeHint">One address, or a range written as 203.0.113.0/24: at least 2 and at most 49 characters.</div>
                            <x-admin.field-error field="range" id="blockRangeError" />
                        </div>
                        <div class="mb-3">
                            <label class="form-label required" for="blockReason">Why</label>
                            <input type="text" @class(['form-control', 'is-invalid' => $refused?->concerns('reason')]) id="blockReason" name="reason" value="{{ old('reason', '') }}" required maxlength="500" aria-describedby="blockReasonError">
                            <x-admin.field-error field="reason" id="blockReasonError" />
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="blockEndsAt">Lifts</label>
                            <input type="datetime-local" @class(['form-control', 'is-invalid' => $refused?->concerns('endsAt')]) id="blockEndsAt" name="endsAt" value="{{ old('endsAt', '') }}" aria-describedby="blockEndsAtHint blockEndsAtError">
                            <div class="form-hint" id="blockEndsAtHint">Leave it empty to hold until it is lifted. Times are in {{ $moments->zone()->getName() }}.</div>
                            <x-admin.field-error field="endsAt" id="blockEndsAtError" />
                        </div>
                        <label class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" name="confirmOwnAddress" value="1" @checked(old('confirmOwnAddress') === '1')>
                            <span class="form-check-label">Block it even if it holds my own address</span>
                        </label>
                        <button type="submit" class="btn btn-danger">Block</button>
                    </form>
                </div>
            </section>
        </div>
    </div>
</x-layouts.admin>
