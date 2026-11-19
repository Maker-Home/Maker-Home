{{-- What End block's box (admin.noShows.endBlock) asks: what ending $ended does, and the reason, under the box's $id. --}}
<p>{{ $ended->person->name }} can register for classes again.</p>
<div class="mb-0">
    <label class="form-label required" for="{{ $id }}-reason">Reason</label>
    <textarea class="form-control" id="{{ $id }}-reason" name="reason" rows="3" required></textarea>
</div>
