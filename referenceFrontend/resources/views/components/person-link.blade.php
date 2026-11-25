{{--
    A person's name, leading to their page where the signed-in person may open it as far as is known with
    no read (App\Services\Admin\CurrentPerson::mayOpenPersonUnread()), and the name as plain text
    otherwise: a name is not a control, so it is never drawn disabled. Any other attribute (a data-testid,
    a class) goes on the link, or on a span around the text where there is none. A page that reads the
    signed-in person's own record for what they are to others asks mayOpenPerson() itself.

        <x-person-link :id="$entry->person->id" :name="$entry->person->name" data-testid="payer" />
--}}@props(['id', 'name'])@if (app(\App\Services\Admin\CurrentPerson::class)->mayOpenPersonUnread($id))<a {{ $attributes->merge(['href' => route('admin.people.show', ['personId' => $id])]) }}>{{ $name }}</a>@elseif ($attributes->isEmpty()){{ $name }}@else<span {{ $attributes }}>{{ $name }}</span>@endif