{{--
    End block for one block that holds ($ended), on a block's page or a row of a person's No-shows card: a
    box that asks the reason, sent with $from, the page it goes back to. $id is the box's id, unique on its
    page, and $small draws it for a row. It carries the block's version tag as the page drew it. It is drawn disabled where the person may not call
    endRegistrationBlock, saying so in $words where given, and otherwise in the kit's sentence. It acts in place (public/assets/parts.js): on a row it redraws the history the row is in
    (NoShowHistory::PART), and on the block's page the head, the facts and the history (ShowBlock::WHOLE).
--}}
<x-permitted-action operation="endRegistrationBlock" label="End block" testid="endBlock" :small="$small" :words="$words ?? \App\Support\Kit\NoPermission::WORDS">
    @if ($small)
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
    @else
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
    @endif
</x-permitted-action>
