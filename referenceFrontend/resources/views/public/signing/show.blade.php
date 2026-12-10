{{--
    The page a code or a link to sign opens on the person's own phone
    (App\Http\Controllers\Public\Signing\ShowSignatureRequest), one column at the reading width: the
    agreement's name, and under it whom it is for with the class and its day. Under that, the part each
    Sign redraws in place (ShowSignatureRequest::PART): what the last press left ($done, with the success
    look; a refusal of a form no longer drawn, $topRefusal), for a person under 18 the line that both they
    and a parent or guardian sign ($minor) and each part signed already, with who signs now ($signedParts), then the whole text once, drawn as the
    version the request asks is drawn ($text, <x-feature::documents.version-body>), and a form for each part still to sign ($parts, in order): for a person under 18 under
    its own heading, "{name} signs" or "A parent or guardian signs". Each form has the required box, the
    full legal name, and Sign, and carries the agreement and the version drawn ($signForm), whose part it
    signs, and its own idempotency key. A refusal of a form is drawn inside it in the server's words, and
    the box or the name left empty at that field, with the name typed put back. A request signed already,
    or one that no longer works ($state), says so and draws no form. The page is a link's landing: with
    script off each form is an ordinary form and the page is drawn whole.
--}}
<x-layouts.public :title="$heading['title']" width="reading">
    @include('public.signing.body')
</x-layouts.public>
