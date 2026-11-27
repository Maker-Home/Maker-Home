{{-- The tick of a list's saved view that shares it with everyone who can open the list: $shared, whether it is ticked. --}}
<x-field id="listShared" :field="\App\Http\Controllers\Admin\Lists\SaveListView::SHARED" label="Share with everyone who can open this list" type="checkbox" :checked="$shared" />
