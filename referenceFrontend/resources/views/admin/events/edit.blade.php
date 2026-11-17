{{--
    The form that changes an event's facts (App\Http\Controllers\Admin\Events\ShowChangeEvent, W-39 step
    5): admin.events.facts, drawn with what the server holds now, and beside each field, under `drawn`,
    the value it was drawn with, so only what is typed otherwise is sent. $managed is the event as
    readManagedEvent answered it and $event its calendar part; $categories and $courses what the API gave,
    or a ShownRefusal each. A class's form asks only what is its own, and draws its course's facts read
    only. A published event is not offered private, and keeps its course. Its times and place are the times
    form's. It is a form's own page (<x-modal-page>), opened in a modal from the event's page.
--}}
@use('App\Http\Controllers\Admin\Events\ChangeEvent')
@use('App\Http\Controllers\Admin\Events\EventInput')
@use('App\Support\Admin\MoneyAmount')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@php
    $form = ChangeEvent::FORM;
    $categoryIds = array_map(static fn ($category): string => $category->id, $event->categories ?? []);
    sort($categoryIds);
    $typed = static fn ($money): string => $money === null ? '' : MoneyAmount::typed($money->amount, $money->currency);
    $values = [
        'title' => $event->title,
        'description' => $event->description ?? '',
        'categoryIds' => implode(' ', $categoryIds),
        'courseId' => $event->course?->id ?? EventInput::NO_COURSE,
        'private' => $managed->private ? '1' : '0',
        'registration' => $event->registration instanceof \BackedEnum ? $event->registration->value : (string) $event->registration,
        'seats' => $event->seats?->limit === null ? '' : (string) $event->seats->limit,
        'guestLimit' => (string) ($event->guestLimit ?? 0),
        'prices.member' => $typed($event->prices?->member),
        'prices.nonmember' => $typed($event->prices?->nonmember),
        'prices.materialsFee' => $typed($event->prices?->materialsFee),
        'waiverAsked' => $event->waiverAsked ? '1' : '0',
        'note' => $event->note ?? '',
    ];
    $published = $managed->publishedAt !== null;
    $isClass = $event->course !== null;
@endphp
<x-layouts.admin title="Edit the event" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page title="Edit the event" id="changeEvent" testid="eventFactsForm" save="Save the changes" method="patch"
                  :back="route('admin.events.show', ['eventId' => $event->id])"
                  :action="route('admin.events.change', ['eventId' => $event->id])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>{{ $event->title }}. Its times and its location are changed with Times and location.</x-slot:line>
        @foreach ($values as $field => $value)
            <input type="hidden" name="{{ EventInput::DRAWN }}{{ collect(explode('.', $field))->map(fn (string $part): string => '['.$part.']')->implode('') }}" value="{{ $value }}">
        @endforeach
        @include('admin.events.facts', [
            'form' => $form, 'values' => $values, 'courses' => $courses, 'categories' => $categories,
            'keptCourse' => $event->course, 'keptCategories' => $event->categories ?? [], 'courseLeftLabel' => null, 'courseFixed' => $published,
            'class' => $isClass ? $event : null, 'group' => $isClass ? null : $event->whoCanCome,
            'type' => $isClass ? EventInput::CLASS_TYPE : '',
            'privateOffered' => ! $published, 'fromLabel' => null, 'currency' => $organization->organization()?->currency,
        ])
    </x-modal-page>
</x-layouts.admin>
