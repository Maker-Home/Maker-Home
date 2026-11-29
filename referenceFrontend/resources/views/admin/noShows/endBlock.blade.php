{{--
    End block for one block that holds ($ended), as the main act of a block's page or on a row of a person's
    No-shows card: a box that asks the reason, sent with $from, the page it goes back to. $id is the box's id,
    unique on its page, and $small draws it small, as the head and a row draw a button. It carries the block's
    version tag as the page drew it. It is drawn disabled with the kit's words where the person may not call
    endRegistrationBlock. It acts in place (public/assets/parts.js) and redraws, on a row, the history the row is
    in (NoShowHistory::PART), and, as the head's act ($inHead), the head, the
    notice under it, the facts and the history (ShowBlock::WHOLE).
--}}
<x-permitted-action operation="endRegistrationBlock" label="End block" testid="endBlock" :small="$small">
    @if ($inHead ?? false)
        <x-confirm-action :id="$id" testid="endBlock" label="End block" :small="$small" title="End this block?" confirm="End block" method="put"
                          :action="route('admin.noShows.end', ['registrationBlockId' => $ended->id])"
                          :target="\App\Http\Controllers\Admin\NoShows\ShowBlock::WHOLE"
                          :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\NoShows\NoShowForms::end($ended->id), $ended->etag)">
            <x-slot:fields>
                @foreach ($from as $field => $value)
                    <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                @endforeach
            </x-slot:fields>
            @include('admin.noShows.endBlockFields')
        </x-confirm-action>
    @else
        <x-confirm-action :id="$id" testid="endBlock" label="End block" :small="$small" title="End this block?" confirm="End block" method="put"
                          :action="route('admin.noShows.end', ['registrationBlockId' => $ended->id])"
                          :target="\App\Http\Controllers\Admin\NoShows\NoShowHistory::PART"
                          :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\NoShows\NoShowForms::end($ended->id), $ended->etag)">
            <x-slot:fields>
                @foreach ($from as $field => $value)
                    <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                @endforeach
            </x-slot:fields>
            @include('admin.noShows.endBlockFields')
        </x-confirm-action>
    @endif
</x-permitted-action>
