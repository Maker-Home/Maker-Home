{{--
    The text of the waiver a person signs as they register for an event
    (App\Http\Controllers\Public\Events\ShowEventWaiver), at the reading width, with the way back to the
    event: in the member's layout for a person signed in, and in the public layout for a visitor. The
    text is plain text, one paragraph a line ($paragraphs); $back is the event's page.
--}}
@php
    $title = 'Liability waiver';
@endphp
@if ($signedIn)
    <x-layouts.portal :title="$title" width="reading">
        <x-page-header :title="$title" :back="$back" back-label="Back to the event" />
        <section class="card" aria-label="{{ $title }}" data-testid="waiverText">
            <div class="card-body">
                @foreach ($paragraphs as $paragraph)
                    <p @class(['mb-0' => $loop->last])>{{ $paragraph }}</p>
                @endforeach
            </div>
        </section>
    </x-layouts.portal>
@else
    <x-layouts.public :title="$title" width="reading" :site-name="$organizationName" :sign-in-return-to="$here">
        <x-page-header :title="$title" :back="$back" back-label="Back to the event" />
        <section class="card" aria-label="{{ $title }}" data-testid="waiverText">
            <div class="card-body">
                @foreach ($paragraphs as $paragraph)
                    <p @class(['mb-0' => $loop->last])>{{ $paragraph }}</p>
                @endforeach
            </div>
        </section>
    </x-layouts.public>
@endif
