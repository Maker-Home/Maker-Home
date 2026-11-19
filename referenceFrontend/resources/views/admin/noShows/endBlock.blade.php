{{--
    End block for one block that holds ($ended), on a block's page or a row of a person's No-shows card: a
    box that asks the reason, sent with $from, the page it goes back to. $id is the box's id, unique on its
    page, and $small draws it for a row. It is drawn disabled where the person may not decide blocks
    ($mayDecide).
--}}
<x-permitted-action :when="$mayDecide" label="End block" testid="endBlock" :small="$small">
    <x-confirm-action :id="$id" testid="endBlock" label="End block" :small="$small" title="End this block?" confirm="End block" method="put"
                      :action="route('admin.noShows.end', ['registrationBlockId' => $ended->id])">
        <x-slot:fields>
            @foreach ($from as $field => $value)
                <input type="hidden" name="{{ $field }}" value="{{ $value }}">
            @endforeach
        </x-slot:fields>
        <p>{{ $ended->person->name }} can register for classes again.</p>
        <div class="mb-0">
            <label class="form-label required" for="{{ $id }}-reason">Reason</label>
            <textarea class="form-control" id="{{ $id }}-reason" name="reason" rows="3" required></textarea>
        </div>
    </x-confirm-action>
</x-permitted-action>
