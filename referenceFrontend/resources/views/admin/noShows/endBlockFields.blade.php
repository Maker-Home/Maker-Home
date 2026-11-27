{{-- What End block's box (admin.noShows.endBlock) asks: what ending $ended does, and the reason, under the box's $id. --}}
<p>{{ $ended->person->name }} can register for classes again.</p>
<x-field field="reason" :id="$id.'-reason'" label="Reason" type="textarea" required />
