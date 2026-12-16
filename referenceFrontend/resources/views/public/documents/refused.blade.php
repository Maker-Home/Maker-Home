{{--
    The page the address of a version's PDF draws when the API refuses to give the file
    (App\Http\Controllers\Public\Documents\ShowVersionPdf): the refusal in the server's own words, at the
    reading width, in the page shell as a kiosk (<x-layouts.page kiosk>), with no menu and no link but
    Back to $back, the page the person came from, where it is known. As a public page it gives $canonical,
    its own address, and $description, a sentence for search results (POR-24). $refusal is
    App\Support\Api\ShownRefusal.
--}}
<x-layouts.page :title="$title" :canonical="$canonical" :description="$description" width="reading" kiosk>
    <x-page-header :title="$title" :back="$back" />
    <x-refusal :refusal="$refusal" />
</x-layouts.page>
