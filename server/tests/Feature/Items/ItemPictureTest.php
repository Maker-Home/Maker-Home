<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Requests\Items\AddItemPictureRequest;
use App\Http\Requests\Items\ChangeItemRequest;
use App\Models\Files\StoredFile;
use App\Models\Items\Item;
use App\Models\Items\ItemPicture;
use App\Services\Items\ItemPictures;
use App\Services\Items\Items;
use App\Support\Items\ItemChange;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\ItemFixture;
use Database\Fixtures\Samples\RestSamples;
use Database\Fixtures\Samples\SampleContext;
use Database\Fixtures\Samples\SampleSetWords;
use Database\Fixtures\Samples\SampleSize;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\People\PersonProfileTestCase;

/**
 * An item's pictures through the operations (docs/design.md SVC-1, POR-20, SEC-17): added by an admin with
 * the type read from the bytes and the width and height from the header, at most six, in an order the
 * admin sets through the item's change; listed in that order on the item and on the list; read back byte
 * for byte by whoever may read the item and by nobody else; removed with the file before the record, the
 * pictures after it moving up; and refused for a file that is no picture, too large, too wide or too tall.
 * On the directory's base for its store of files and its pictures, as a person's photo is tested.
 */
final class ItemPictureTest extends PersonProfileTestCase
{
    /** The form requests the tests bind, forgotten after each call. */
    private const array FORM_REQUESTS = [AddItemPictureRequest::class, ChangeItemRequest::class];

    private ItemFixture $items;

    /** @var array<string, string> */
    private array $admin;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(SystemSettings::ORGANIZATION_CURRENCY, 'USD');
        $this->app->forgetInstance(Items::class);
        $this->items = $this->app->make(ItemFixture::class);
        [, $this->admin] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);
    }

    /**
     * Call an operation, forgetting the tests' form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->forget();

        return $response;
    }

    /**
     * Call an operation with a body that is not JSON, forgetting the tests' form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  string  $body  The body as it is sent.
     * @param  string  $contentType  What it is said to be.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperationWithBody(string $method, string $uri, string $body, string $contentType, array $headers = []): TestResponse
    {
        $response = parent::callOperationWithBody($method, $uri, $body, $contentType, $headers);
        $this->forget();

        return $response;
    }

    public function test_a_picture_is_added_by_its_bytes_listed_in_order_and_read_back_byte_for_byte(): void
    {
        $item = $this->items->item();
        $bare = $this->items->item();
        $first = self::png(40, 30).random_bytes(300);
        $second = self::jpeg(640, 480);

        $added = $this->add($item, $first, 'image/gif')->assertStatus(201);
        $this->add($item, $second)->assertStatus(201);

        $this->assertSame(['id', 'type', 'sizeBytes', 'width', 'height'], array_keys((array) $added->json()));
        $this->assertSame(['png', strlen($first), 40, 30], [$added->json('type'), $added->json('sizeBytes'), $added->json('width'), $added->json('height')], 'Its type is read from its bytes, never from what it is said to be.');
        $read = $this->callOperation('GET', $this->path($item))->assertStatus(200);
        $this->assertSame([[$added->json('id'), 'png', 40, 30], [$read->json('pictures.1.id'), 'jpeg', 640, 480]], array_map(static fn (array $picture): array => [$picture['id'], $picture['type'], $picture['width'], $picture['height']], (array) $read->json('pictures')));
        $this->callOperation('GET', $this->path($bare))->assertStatus(200)->assertJsonPath('pictures', []);
        $listed = array_values(array_filter((array) $this->callOperation('GET', '/api/v1/items?limit=200')->assertStatus(200)->json('items'), static fn (array $one): bool => $one['id'] === $item->public_id));
        $this->assertSame($read->json('pictures'), $listed[0]['pictures'], 'The list gives each item\'s pictures, in order.');

        $file = $this->callOperation('GET', $this->path($item, 'pictures/'.$added->json('id')))->assertStatus(200);
        $this->assertSame($first, $file->streamedContent());
        $this->assertSame('image/png', $file->headers->get('Content-Type'));
        $this->assertSame('nosniff', $file->headers->get('X-Content-Type-Options'));
        $this->assertSame(1, $this->stored(StoredFile::class)->where('purpose', ItemPictures::PURPOSE)->where('owner_id', $this->record($added)->id)->whereNull('encrypted_key')->count(), 'A picture is no person\'s, so it is not kept encrypted.');
    }

    public function test_a_seventh_picture_is_refused_and_nothing_is_kept_for_it(): void
    {
        $item = $this->items->item();
        for ($picture = 0; $picture < ItemPictures::MOST; $picture++) {
            $this->add($item, self::png(2, 2).random_bytes(40))->assertStatus(201);
        }

        $this->add($item, self::png(2, 2))->assertStatus(422)->assertJsonPath('error.code', 'itemPictureLimitReached')->assertJsonPath('error.message', 'An item has at most six pictures. Remove one before adding another.');

        $this->assertSame(ItemPictures::MOST, $this->stored(ItemPicture::class)->where('item_id', $item->id)->count());
        $this->assertSame([0, 1, 2, 3, 4, 5], $this->stored(ItemPicture::class)->where('item_id', $item->id)->orderBy('position')->pluck('position')->all());
    }

    public function test_a_file_that_is_no_picture_one_too_large_and_one_too_wide_or_tall_are_refused_and_keep_nothing(): void
    {
        $item = $this->items->item();
        $head = self::png(2, 2);
        $largest = $head.str_repeat("\xA5", ItemPictures::MAX_BYTES - strlen($head));

        $this->add($item, '%PDF-1.7 not a picture')->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->add($item, $largest."\xA5")->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->add($item, self::png(ItemPictures::MAX_WIDTH + 1, 10))->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->add($item, self::jpeg(10, ItemPictures::MAX_HEIGHT + 1))->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->add($item, self::PNG.random_bytes(50))->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->assertSame(0, $this->stored(ItemPicture::class)->where('item_id', $item->id)->count(), 'A refused picture leaves no record.');

        $this->add($item, $largest)->assertStatus(201)->assertJsonPath('sizeBytes', ItemPictures::MAX_BYTES);
        $this->add($item, self::webp(ItemPictures::MAX_WIDTH, ItemPictures::MAX_HEIGHT))->assertStatus(201)->assertJsonPath('type', 'webp');
    }

    public function test_the_order_is_changed_by_the_items_change_and_a_wrong_list_is_refused(): void
    {
        $item = $this->items->item();
        $ids = [];
        for ($picture = 0; $picture < 3; $picture++) {
            $ids[] = (string) $this->add($item, self::png(2 + $picture, 2))->assertStatus(201)->json('id');
        }
        $other = (string) $this->add($this->items->item(), self::png(2, 2))->assertStatus(201)->json('id');

        $changed = $this->callOperationFromRead('PATCH', $this->path($item), ['pictureIds' => [$ids[2], $ids[0], $ids[1]]], $this->admin)->assertStatus(200);

        $this->assertSame([$ids[2], $ids[0], $ids[1]], array_column((array) $changed->json('pictures'), 'id'));
        foreach ([[$ids[0], $ids[1]], [$ids[0], $ids[1], $ids[2], $other], [$ids[0], $ids[1], $other], [$ids[0], $ids[0], $ids[1]], []] as $wrong) {
            $this->callOperationFromRead('PATCH', $this->path($item), ['pictureIds' => $wrong, 'name' => 'Not kept'], $this->admin)
                ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['pictureIds']]]);
        }
        $read = $this->callOperation('GET', $this->path($item))->assertStatus(200);
        $this->assertSame([$ids[2], $ids[0], $ids[1]], array_column((array) $read->json('pictures'), 'id'), 'A wrong list changes nothing.');
        $this->assertNotSame('Not kept', $read->json('name'));
    }

    public function test_a_picture_removed_loses_its_file_then_its_record_and_the_others_move_up(): void
    {
        $item = $this->items->item();
        $ids = [];
        for ($picture = 0; $picture < 3; $picture++) {
            $ids[] = (string) $this->add($item, self::png(2, 2).random_bytes(20))->assertStatus(201)->json('id');
        }
        $removed = $this->stored(ItemPicture::class)->where('public_id', $ids[0])->sole();

        $this->callOperationFromRead('DELETE', $this->path($item, 'pictures/'.$ids[0]), headers: $this->admin)->assertStatus(204);

        $this->assertSame(0, $this->stored(StoredFile::class)->where('purpose', ItemPictures::PURPOSE)->where('owner_id', $removed->id)->count(), 'Its file is gone.');
        $this->assertSame(0, $this->stored(ItemPicture::class)->whereKey($removed->id)->count());
        $this->assertSame([[$ids[1], 0], [$ids[2], 1]], $this->stored(ItemPicture::class)->where('item_id', $item->id)->orderBy('position')->get()->map(static fn (ItemPicture $one): array => [$one->public_id, $one->position])->all());
        $this->callOperation('GET', $this->path($item, 'pictures/'.$ids[0]))->assertStatus(404);
        $this->callOperationFromRead('DELETE', $this->path($item, 'pictures/'.$ids[0]), headers: $this->admin)->assertStatus(404);
    }

    public function test_a_picture_is_read_by_anyone_whether_its_item_is_offered_or_not_and_only_under_its_own_item(): void
    {
        $offered = $this->items->item();
        $hidden = $this->items->item();
        $shown = (string) $this->add($offered, self::png(3, 3))->assertStatus(201)->json('id');
        $kept = (string) $this->add($hidden, self::png(3, 3))->assertStatus(201)->json('id');
        $this->assertInstanceOf(Item::class, $this->app->make(Items::class)->change($hidden, new ItemChange(offered: false)));
        [, $member] = $this->member();

        foreach (['visitor' => [], 'member' => $member, 'admin' => $this->admin] as $headers) {
            $this->callOperation('GET', $this->path($offered, 'pictures/'.$shown), headers: $headers)->assertStatus(200);
            $this->callOperation('GET', $this->path($hidden, 'pictures/'.$kept), headers: $headers)->assertStatus(200);
            $this->callOperation('GET', $this->path($offered, 'pictures/'.$kept), headers: $headers)->assertStatus(404);
        }
        $this->callOperation('GET', $this->path($offered, 'pictures/'.$kept))->assertJsonPath('error.code', 'notFound');
    }

    public function test_pictures_are_added_and_removed_only_under_the_items_permission_with_a_full_token(): void
    {
        $item = $this->items->item();
        $id = (string) $this->add($item, self::png(2, 2))->assertStatus(201)->json('id');
        [, $member] = $this->member();
        $key = [KeepIdempotency::HEADER => 'picture-'.bin2hex(random_bytes(8))];

        $this->callOperationWithBody('POST', $this->path($item, 'pictures'), self::png(2, 2), 'image/png', $key)->assertStatus(401);
        $this->callOperationWithBody('POST', $this->path($item, 'pictures'), self::png(2, 2), 'image/png', [...$member, ...$key])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('DELETE', $this->path($item, 'pictures/'.$id), headers: $member)->assertStatus(403);
        $this->callOperationWithBody('POST', $this->path($item, 'pictures').'?name=front', self::png(2, 2), 'image/png', [...$this->admin, ...$key])->assertStatus(400)->assertJsonPath('error.fields.name', 'The operation takes no such field.');

        $this->assertSame(1, $this->stored(ItemPicture::class)->where('item_id', $item->id)->count());
    }

    public function test_a_picture_sent_twice_with_one_key_is_added_once(): void
    {
        $item = $this->items->item();
        $key = [KeepIdempotency::HEADER => 'picture-'.bin2hex(random_bytes(8))];
        $picture = self::png(5, 5).random_bytes(64);

        $first = $this->callOperationWithBody('POST', $this->path($item, 'pictures'), $picture, 'image/png', [...$this->admin, ...$key])->assertStatus(201);
        $again = $this->callOperationWithBody('POST', $this->path($item, 'pictures'), $picture, 'image/png', [...$this->admin, ...$key])->assertStatus(201);

        $this->assertSame($first->json('id'), $again->json('id'));
        $this->assertSame(1, $this->stored(ItemPicture::class)->where('item_id', $item->id)->count());
        $this->callOperationWithBody('POST', $this->path($item, 'pictures'), $picture, 'image/png', $this->admin)->assertStatus(400);
    }

    public function test_the_samples_give_two_donations_and_two_storage_items_a_flat_colour_picture_on_any_load_and_add_none_where_one_is(): void
    {
        $now = CarbonImmutable::now()->toDateTimeImmutable();
        $size = SampleSize::small();
        $context = new SampleContext($size, $now, $now->modify('-'.($size->weeksWalked * 7).' days'));
        $context->admin = $this->people->person();
        $load = fn (): int => DB::transaction(fn (): int => $this->app->make(RestSamples::class)->start($context));
        // The load finds each item by its name, the newest of that name where another test left one.
        $found = fn (string $name): Item => $this->stored(Item::class)->where('name', $name)->orderByDesc('id')->firstOrFail();
        $pictures = fn (string $name): array => $this->stored(ItemPicture::class)->where('item_id', $found($name)->id)->orderBy('position')->get()->map(static fn (ItemPicture $one): array => [$one->public_id, $one->width, $one->height, $one->position])->all();
        $names = [SampleSetWords::DONATIONS['giving'][0], SampleSetWords::DONATIONS['drinks'][0], SampleSetWords::ITEMS['totes'][0], SampleSetWords::ITEMS['lockers'][0]];
        // The items are made in this test's currency, which the run's stored setting need not be, and a
        // later load of the samples finds them by their names and prices them in the stored one: the work is
        // undone at the end, so the run's database keeps none of them.
        DB::beginTransaction();
        try {
            $this->loadTwice($load, $found, $pictures, $names);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Load the samples' rest twice, a picture taken off one item between the loads, and hold what each gave.
     *
     * @param  callable(): int  $load  One load.
     * @param  callable(string): Item  $found  The newest item of a name.
     * @param  callable(string): array<int, array{0: string, 1: int, 2: int, 3: int}>  $pictures  An item's pictures.
     * @param  list<string>  $names  The items that are given a picture.
     */
    private function loadTwice(callable $load, callable $found, callable $pictures, array $names): void
    {
        $load();

        $first = [];
        foreach ($names as $name) {
            $first[$name] = $pictures($name);
            $this->assertCount(1, $first[$name], $name);
            $this->assertSame([400, 300, 0], array_slice($first[$name][0], 1), $name);
        }
        $locker = $found(SampleSetWords::ITEMS['lockers'][0]);
        $this->assertTrue($this->app->make(ItemPictures::class)->remove($locker, $this->stored(ItemPicture::class)->where('item_id', $locker->id)->sole()));

        $load();

        foreach ($names as $name) {
            $again = $pictures($name);
            $this->assertCount(1, $again, $name);
            if ($name === $locker->name) {
                $this->assertNotSame($first[$name][0][0], $again[0][0], 'An item found with no picture is given one again.');
            } else {
                $this->assertSame($first[$name], $again, 'An item with a picture is given nothing.');
            }
        }
    }

    /**
     * Add a picture to an item as the admin, under a key of its own.
     *
     * @param  Item  $item  The item.
     * @param  string  $picture  The picture's bytes.
     * @param  string  $contentType  What it is said to be.
     * @return TestResponse<Response>
     */
    private function add(Item $item, string $picture, string $contentType = 'image/png'): TestResponse
    {
        return $this->callOperationWithBody('POST', $this->path($item, 'pictures'), $picture, $contentType, [...$this->admin, KeepIdempotency::HEADER => 'picture-'.bin2hex(random_bytes(8))]);
    }

    /**
     * The path of an item, or of something under it.
     *
     * @param  Item  $item  The item.
     * @param  string  $tail  What follows the item's id; empty for the item.
     */
    private function path(Item $item, string $tail = ''): string
    {
        return '/api/v1/items/'.$item->public_id.($tail === '' ? '' : '/'.$tail);
    }

    /**
     * The record of a picture an answer names.
     *
     * @param  TestResponse<Response>  $answer  The answer of adding it.
     */
    private function record(TestResponse $answer): ItemPicture
    {
        return $this->stored(ItemPicture::class)->where('public_id', (string) $answer->json('id'))->sole();
    }

    /**
     * Forget the form requests, which the input step would hand the next call.
     */
    private function forget(): void
    {
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }
    }
}
