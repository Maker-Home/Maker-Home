{{--
    A refusal on a page of an emailed link (App\Services\SignIn\LinkPages): the server's sentence, and what
    is wrong with each field it names. A key that may not sign people in (permissionMissing) never comes
    here: it is the sign-in form's own page for it. Every value came from the API, so each is escaped.
    $refusal is an App\Support\Api\ShownRefusal.
--}}
<x-alert tone="danger" :title="$refusal->message" data-testid="linkRefusal" data-code="{{ $refusal->code }}">
    @if ($refusal->fields !== [])
        <ul class="mb-0">
            @foreach ($refusal->fields as $fieldMessage)
                <li>{{ $fieldMessage }}</li>
            @endforeach
        </ul>
    @endif
</x-alert>
