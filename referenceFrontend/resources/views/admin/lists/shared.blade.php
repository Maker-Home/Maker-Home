{{-- The tick of a list's saved view that shares it with everyone who can open the list: $shared, whether it is ticked. --}}
<div class="mb-3">
    <label class="form-check">
        <input class="form-check-input" type="checkbox" name="{{ \App\Http\Controllers\Admin\Lists\SaveListView::SHARED }}" value="1" @checked($shared)>
        <span class="form-check-label">Share with everyone who can open this list</span>
    </label>
</div>
