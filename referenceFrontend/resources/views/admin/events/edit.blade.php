{{--
    The form that changes an event's facts (App\Http\Controllers\Admin\Events\ShowChangeEvent, W-39 step
    5): admin.events.facts, drawn with what the server holds now, and beside each field, under `drawn`,
    the value it was drawn with, so only what is typed otherwise is sent. $managed is the event as
    readManagedEvent answered it and $event its calendar part; $categories and $courses what the API gave,
    or a ShownRefusal each. A published event is not offered private. Its times and place are the times
    form's. It is a form's own page (<x-modal-page>), opened in a modal from the event's page.
--}}
@use('App\ApiClient\EventAudience')
@use('App\ApiClient\EventState')
@use('App\Http\Controllers\Admin\Events\ChangeEvent')
@use('App\Http\Controllers\Admin\Events\EventInput')
@use('App\Support\Admin\MoneyAmount')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@php
    $form = ChangeEvent::FORM;
    $categoryIds = array_map(static fn ($category): string => $category->id, $event->categories);
    sort($categoryIds);
    $typed = static fn ($money): string => $money === null ? '' : MoneyAmount::typed($money->amount, $money->currency);
    $values = [
        'title' => $event->title,
        'description' => $event->description,
        'categoryIds' => implode(' ', $categoryIds),
        'courseId' => $event->course?->id ?? EventInput::NO_COURSE,
        'audience' => $event->audience instanceof \BackedEnum ? $event->audience->value : $event->audience,
        'registration' => $event->registration instanceof \BackedEnum ? $event->registration->value : $event->registration,
        'seats' => $event->seats->limit === null ? '' : (string) $event->seats->limit,
        'prices.member' => $typed($event->prices->member),
        'prices.nonmember' => $typed($event->prices->nonmember),
        'prices.materialsFee' => $typed($event->prices->materialsFee),
        'waiverAsked' => $event->waiverAsked ? '1' : '0',
    ];
    $audiences = $managed->state === EventState::Published ? [EventAudience::Everyone, EventAudience::Members] : EventAudience::cases();
@endphp
<x-layouts.admin title="Change the event" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page title="Change the event" id="changeEvent" testid="eventFactsForm" save="Save the changes" method="patch"
                  :back="route('admin.events.show', ['eventId' => $event->id])"
                  :action="route('admin.events.change', ['eventId' => $event->id])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>{{ $event->title }}. Its times and its place are changed with Times and place.</x-slot:line>
        @foreach ($values as $field => $value)
            <input type="hidden" name="{{ EventInput::DRAWN }}{{ collect(explode('.', $field))->map(fn (string $part): string => '['.$part.']')->implode('') }}" value="{{ $value }}">
        @endforeach
        @include('admin.events.facts', [
            'form' => $form, 'values' => $values, 'courses' => $courses, 'categories' => $categories,
            'keptCourse' => $event->course, 'keptCategories' => $event->categories, 'courseLeftLabel' => null,
            'audiences' => $audiences, 'fromLabel' => null, 'currency' => $organization->organization()?->currency,
        ])
    </x-modal-page>
</x-layouts.admin>
