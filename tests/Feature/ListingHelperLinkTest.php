<?php

namespace Tests\Feature;

use App\Models\AiListing;
use App\Models\AiUsage;
use App\Models\Product;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * The listing helper from a link: the shop pastes the address of the product's page instead of taking photos.
 * The page is read safely, the helper reads the product from it, the page's photos are offered (used only
 * with the tick), and everything is marked as from the web. Claude is never called and no real site is
 * reached (FakeAssistant, Http::fake).
 */
class ListingHelperLinkTest extends ListingHelperLookupTest
{
    protected const PAGE = 'https://www.philips.test/gc1740';

    protected function page(): string
    {
        return '<html><head><title>GC1740 Steam iron</title>'
            .'<script type="application/ld+json">{"@type":"Product","name":"Philips Steam Iron GC1740","brand":{"name":"Philips"},"description":"A light steam iron.","image":["https://www.philips.test/img/a.png","https://www.philips.test/img/b.png"],"offers":{"price":"39.99","priceCurrency":"USD"}}</script>'
            .'<style>.x{color:red}</style><script>var secret = "do not read me";</script></head>'
            .'<body><nav>Home Irons Kettles</nav><h1>Philips Steam Iron GC1740</h1><table><tr><td>Power</td><td>2000 W</td></tr><tr><td>Water tank</td><td>200 ml</td></tr></table><p>Free delivery over $50</p></body></html>';
    }

    /** A picture of its own for each address: a pattern of dark squares drawn from the address. */
    protected function picture(string $from, int $side = 800): string
    {
        $image = imagecreatetruecolor($side, $side);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
        $dark = (int) imagecolorallocate($image, 20, 20, 20);
        $cell = intdiv($side, 8);
        foreach (str_split(md5($from)) as $n => $hex) {
            if (hexdec($hex) > 7) {
                imagefilledrectangle($image, ($n % 8) * $cell, intdiv($n, 8) * $cell * 2, ($n % 8 + 1) * $cell - 1, (intdiv($n, 8) * 2 + 2) * $cell - 1, $dark);
            }
        }
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    public function test_one_picture_listed_at_two_sizes_is_offered_once(): void
    {
        Http::fake([
            'www.philips.test/gc1740' => Http::response($this->page(), 200, ['Content-Type' => 'text/html']),
            'www.philips.test/img/a.png' => Http::response($this->picture('front', 1000), 200, ['Content-Type' => 'image/png']),
            'www.philips.test/img/b.png' => Http::response($this->picture('front', 500), 200, ['Content-Type' => 'image/png']),
        ]);
        $this->fake->answers = [$this->read(), $this->written()];

        $listing = $this->give();

        $this->assertCount(1, $listing->found['maker_photos']);
        $this->assertCount(1, array_filter(\Illuminate\Support\Facades\Storage::disk('public')->files('products'), fn ($file) => str_ends_with($file, '.png')), 'the smaller copy is deleted');
    }

    protected function fakeSite(): void
    {
        Http::fake([
            'www.philips.test/gc1740' => Http::response($this->page(), 200, ['Content-Type' => 'text/html']),
            'www.philips.test/img/*' => fn ($request) => Http::response($this->picture($request->url()), 200, ['Content-Type' => 'image/png']),
            '*' => Http::response('', 404),
        ]);
    }

    protected function written(): array
    {
        return [
            'description_en' => 'A light steam iron for everyday clothes.',
            'highlights' => ['2000 W for quick heating'],
            'specs' => [['label' => 'Power', 'value' => '2000 W', 'from' => 'label'], ['label' => 'Capacity', 'value' => '200 ml', 'from' => 'label']],
            'in_the_box' => [], 'tags' => ['steam iron'], 'name_dv' => 'ފިލިޕްސް އަޔަން', 'description_dv' => 'ސްޓީމް އަޔަނެއް.', 'highlights_dv' => [], 'differences' => [],
        ];
    }

    protected function give(array $form = []): AiListing
    {
        $this->actingAs($this->shop)->post(route('seller.products.from-photos.store'), $form + ['mode' => 'link', 'link' => self::PAGE])->assertSessionHasNoErrors()->assertRedirect();

        return AiListing::latest('id')->first();
    }

    public function test_a_link_makes_a_draft_from_the_page_marked_as_from_the_web(): void
    {
        $this->fakeSite();
        $this->fake->answers = [$this->read(['specifications' => 'Power 2000 W, water tank 200 ml', 'origin' => '']), $this->written()];
        // One page for photos, a link, or both; the old "from a web page" address goes there
        $this->actingAs($this->shop)->get(route('seller.products.index'))->assertOk()->assertSee('data-add-from-photos', false)->assertSee('Add from photos or a link')->assertDontSee('data-add-from-page', false);
        $this->get(route('seller.products.from-page'))->assertRedirect(route('seller.products.from-photos'));
        $this->get(route('seller.products.from-photos'))->assertOk()->assertSee('name="photos[]"', false)->assertSee('name="link"', false)->assertSee('data-how-it-reads', false);

        $listing = $this->give();

        $this->assertSame([AiListing::READY, self::PAGE, []], [$listing->status, $listing->source_url, $listing->photos]);
        $this->assertCount(0, $this->fake->searched, 'the page is the source: nothing more is searched');
        $this->assertSame(['read', 'write'], AiUsage::orderBy('id')->pluck('step')->all());

        // What the helper was sent: no pictures, the page's details and its words, not its scripts or styles
        $sent = $this->fake->sent[0];
        $this->assertCount(1, $sent['messages'][0]['content']);
        $text = $sent['messages'][0]['content'][0]['text'];
        $this->assertStringContainsString(self::PAGE, $text);
        $this->assertStringContainsString('2000 W', $text);
        $this->assertStringContainsString('"brand": "Philips"', $text);
        $this->assertStringNotContainsString('do not read me', $text);
        $this->assertStringNotContainsString('color:red', $text);
        $this->assertStringNotContainsString('39.99', json_encode($listing->draft), 'the page\'s price is never used');

        // Everything is from the web, each row pointing at the page; the page's photos are kept to offer
        $draft = $listing->draft;
        $this->assertSame('web', $draft['marks']['name_en']);
        $this->assertSame([['label' => 'Power', 'value' => '2000 W'], ['label' => 'Capacity', 'value' => '200 ml'], ['label' => 'Model number', 'value' => 'GC1740']], $draft['fields']['specs']);
        foreach ($draft['spec_sources'] as $source) {
            $this->assertSame(['from' => 'web', 'url' => self::PAGE], $source);
        }
        $this->assertArrayNotHasKey('name_dv', $draft['fields'], 'no Dhivehi is written by itself');
        $this->assertCount(2, $listing->found['maker_photos']);
        $this->assertSame(self::PAGE, $listing->found['maker_url']);

        $form = $this->actingAs($this->shop)->get(route('seller.products.create', ['ai_listing' => $listing->id]))->assertOk()
            ->assertSee('Filled in from the page you gave')->assertSee('data-ai-source-page', false)->assertSee('Photos from the page you gave')
            ->assertSee('name="ai_photos_allowed"', false)->assertSee('name="ai_web_photos[]" value="0" checked', false)->assertSee('name="ai_web_photos[]" value="1" checked', false)
            ->assertSee('data-spec-source="web"', false)->assertDontSee('data-spec-source="label"', false)
            ->assertDontSee('Your photos')->assertSee('value="Philips Steam Iron GC1740"', false);
        $html = $form->getContent();
        // The page's photos sit with "Main image", where a shop looks for the product's photo, once only
        $this->assertSame(1, substr_count($html, 'data-ai-web-photos'));
        $this->assertGreaterThan(strpos($html, 'id="description_en"'), strpos($html, 'data-ai-page-photos'));
        $this->assertLessThan(strpos($html, 'id="main_image"'), strpos($html, 'data-ai-page-photos'));
        $form->assertSee('data-ai-photos-pointer', false);
        $this->assertMatchesRegularExpression('/id="price"[^>]*value=""/', $html);
        $this->assertMatchesRegularExpression('/id="stock_quantity"[^>]*value=""/', $html);
    }

    public function test_the_pages_photos_are_used_only_with_the_tick_and_the_product_waits_for_an_admin(): void
    {
        $this->fakeSite();
        $this->shop->forceFill(['auto_approve_listings' => true])->save();
        $this->fake->answers = [$this->read(), $this->written(), $this->read(), $this->written()];
        $save = fn (AiListing $l, string $sku, array $extra) => $this->actingAs($this->shop)->post(route('seller.products.store'), [
            'ai_listing' => $l->id, 'name_en' => 'Steam iron', 'sku' => $sku, 'category_id' => $this->category->id,
            'price' => 300, 'stock_quantity' => 3, 'reorder_point' => 1, 'has_variants' => 0,
        ] + $extra)->assertSessionHasNoErrors();

        // Ticked photos without "I am allowed": the shop is told, and nothing is saved or deleted yet
        $first = $this->give();
        $this->actingAs($this->shop)->from(route('seller.products.create', ['ai_listing' => $first->id]))->post(route('seller.products.store'), [
            'ai_listing' => $first->id, 'name_en' => 'Steam iron', 'sku' => 'LINK-0', 'category_id' => $this->category->id,
            'price' => 300, 'stock_quantity' => 3, 'reorder_point' => 1, 'has_variants' => 0, 'ai_web_photos' => [0, 1],
        ])->assertSessionHasErrors('ai_photos_allowed');
        $this->assertSame(0, Product::where('sku', 'LINK-0')->count());
        foreach ($first->found['maker_photos'] as $path) {
            Storage::disk('public')->assertExists($path);
        }
        $this->get(route('seller.products.create', ['ai_listing' => $first->id]))->assertSee('data-ai-photos-error', false);

        // None ticked: none is used and they are deleted
        $save($first, 'LINK-1', []);
        $product = Product::where('sku', 'LINK-1')->sole();
        $this->assertSame(0, $product->images()->count());
        $this->assertFalse((bool) $product->is_active, 'a helper product waits for an admin even in a trusted shop');
        foreach ($first->found['maker_photos'] as $path) {
            Storage::disk('public')->assertMissing($path);
        }

        // With the tick, the first one chosen is the main image
        $second = $this->give();
        $save($second, 'LINK-2', ['ai_web_photos' => [0, 1], 'ai_photos_allowed' => 1]);
        $product = Product::where('sku', 'LINK-2')->sole();
        $this->assertNotNull($product->main_image);
        $this->assertSame($second->id, $product->ai_listing_id);
    }

    public function test_photos_the_page_only_shows_are_found_and_small_or_marked_ones_are_left_out(): void
    {
        // No photos in the page's published product data: only img tags, one loaded late, with a logo and a thumbnail
        $small = (string) \Illuminate\Http\UploadedFile::fake()->image('small.png', 120, 120)->get();
        $page = '<html><head><title>GC1740 Steam iron</title></head><body><img src="/assets/logo.png"><h1>Philips Steam Iron GC1740</h1>'
            .'<img src="/media/front.png"><img src="data:image/gif;base64,R0lGOD" data-src="/media/side.png"><img src="/media/thumb.png" width="80"><img src="/media/tiny.png">'
            .'<p>'.str_repeat('A light steam iron for everyday clothes. ', 10).'</p></body></html>';
        Http::fake([
            'www.philips.test/gc1740' => Http::response($page, 200, ['Content-Type' => 'text/html']),
            'www.philips.test/media/tiny.png' => Http::response($small, 200, ['Content-Type' => 'image/png']),
            'www.philips.test/media/*' => fn ($request) => Http::response($this->picture($request->url()), 200, ['Content-Type' => 'image/png']),
            '*' => Http::response('', 404),
        ]);
        $this->fake->answers = [$this->read(), $this->written()];

        $listing = $this->give();

        $this->assertCount(2, $listing->found['maker_photos'], 'front and side: not the logo, the thumbnail or the tiny one');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'logo.png') || str_contains($request->url(), 'thumb.png'));
        $this->assertNull($listing->found['no_photos']);
        $this->actingAs($this->shop)->get(route('seller.products.create', ['ai_listing' => $listing->id]))->assertOk()->assertSee('data-ai-web-photos', false)->assertDontSee('data-ai-no-photos', false);
    }

    public function test_a_page_that_cannot_be_read_or_is_not_a_product_fails_with_a_reason_and_no_fee(): void
    {
        Http::fake(['blocked.test/*' => Http::response('Robot check', 403, ['Content-Type' => 'text/html'])]);
        $blocked = $this->give(['link' => 'https://blocked.test/item']);
        $this->assertSame(AiListing::FAILED, $blocked->status);
        $this->assertStringContainsString('couldn\'t read that page', (string) $blocked->failure);
        $this->assertCount(0, $this->fake->sent, 'nothing is sent to the helper for a page that cannot be read');
        $this->assertNull($blocked->fee);
        // The page says what failed in words about a page, not about photos, and offers both ways on
        $this->actingAs($this->shop)->get(route('seller.products.from-photos.show', $blocked))->assertOk()->assertSee('data-failed-page', false)
            ->assertSee('This page could not be read')->assertDontSee('These photos could not be read')
            ->assertSee(route('seller.products.from-photos'), false)->assertSee('https://blocked.test/item');

        // The page opens but is not one product's page
        $this->fakeSite();
        $this->fake->answers = [$this->read(['is_product' => false, 'problem' => 'This page lists many products, not one.'])];
        $many = $this->give();
        $this->assertSame([AiListing::FAILED, 'This page lists many products, not one.'], [$many->status, $many->failure]);
        $this->assertSame([], Storage::disk('public')->allFiles('products'), 'photos taken before the reading are deleted when it fails');
        $this->actingAs($this->shop)->get(route('seller.products.from-photos.show', $many))->assertOk()->assertSee('This page lists many products, not one.');
    }

    public function test_a_page_the_site_refuses_is_read_through_the_assistants_web_search_without_photos(): void
    {
        Http::fake(['blocked.test/*' => Http::response('Robot check', 403, ['Content-Type' => 'text/html'])]);
        $this->fake->searches = [['text' => 'The page is for the Philips Steam Iron GC1740. It lists 2000 W of power and a 200 ml water tank. Made in Indonesia.', 'sources' => [['url' => 'https://blocked.test/item', 'title' => 'GC1740']]]];
        $this->fake->answers = [$this->read(['origin' => 'Indonesia']), $this->written()];

        $listing = $this->give(['link' => 'https://blocked.test/item']);

        $this->assertSame(AiListing::READY, $listing->status);
        $this->assertStringContainsString('https://blocked.test/item', $this->fake->searched[0]);
        $this->assertStringContainsString('200 ml water tank', $this->fake->sent[0]['messages'][0]['content'][0]['text']);
        $this->assertSame([], $listing->found['maker_photos'], 'no photos come this way');
        $this->assertSame('refused', $listing->found['no_photos']);
        $this->actingAs($this->shop)->get(route('seller.products.create', ['ai_listing' => $listing->id]))->assertOk()->assertSee('data-ai-no-photos', false)->assertSee('no photos could be taken');
        $this->assertSame('web', $listing->draft['marks']['name_en']);

        // The search opened other sites only: nothing is guessed from them
        $this->fake->searches = [['text' => 'I could not open that page. Another shop lists a Philips iron with 1800 W and a 180 ml tank.', 'sources' => [['url' => 'https://other-shop.test/iron', 'title' => 'Iron']]]];
        $other = $this->give(['link' => 'https://blocked.test/item']);
        $this->assertSame(AiListing::FAILED, $other->status);
        $this->assertStringContainsString('couldn\'t read that page', (string) $other->failure);
    }

    public function test_a_refused_pages_photos_are_taken_from_the_addresses_the_assistant_saw(): void
    {
        // The shop's site refuses this server, its picture host does not (as Cloudflare-fronted shops do)
        Http::fake([
            'blocked.test/*' => Http::response('Robot check', 403, ['Content-Type' => 'text/html']),
            'cdn.pictures.test/made-up.jpg' => Http::response('', 404),
            'cdn.pictures.test/*' => fn ($request) => Http::response($this->picture($request->url()), 200, ['Content-Type' => 'image/png']),
        ]);
        $notes = "The page is for the Philips Steam Iron GC1740. It lists 2000 W of power and a 200 ml water tank. Made in Indonesia.\n\n"
            ."PHOTO: https://cdn.pictures.test/front.png\nPHOTO: https://cdn.pictures.test/made-up.jpg\nPHOTO: https://cdn.pictures.test/front.png\nPHOTO: http://plain.test/x.png\nPHOTO: https://cdn.pictures.test/side.png";
        $this->fake->searches = [['text' => $notes, 'sources' => [['url' => 'https://blocked.test/item', 'title' => '']]]];
        $this->fake->answers = [$this->read(), $this->written()];

        $listing = $this->give(['link' => 'https://blocked.test/item']);

        $this->assertSame(AiListing::READY, $listing->status);
        $this->assertSame(['blocked.test'], $this->fake->opened, 'the assistant may open that one site itself');
        $this->assertCount(2, $listing->found['maker_photos'], 'front and side: the repeat, the made-up one and the plain http one are not kept');
        $this->assertNull($listing->found['no_photos']);
        $this->assertStringNotContainsString('PHOTO:', $this->fake->sent[0]['messages'][0]['content'][0]['text']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'plain.test'));
        $this->actingAs($this->shop)->get(route('seller.products.create', ['ai_listing' => $listing->id]))->assertOk()->assertSee('data-ai-web-photos', false)->assertDontSee('data-ai-no-photos', false);

        // Addresses were given but none could be taken: the form says how many
        Http::fake(['cdn.gone.test/*' => Http::response('', 404)]);
        $this->fake->searches = [['text' => str_replace('cdn.pictures.test', 'cdn.gone.test', $notes), 'sources' => [['url' => 'https://blocked.test/item', 'title' => '']]]];
        $this->fake->answers = [$this->read(), $this->written()];
        $none = $this->give(['link' => 'https://blocked.test/item']);
        $this->assertSame('refused', $none->found['no_photos']);
        $this->actingAs($this->shop)->get(route('seller.products.create', ['ai_listing' => $none->id]))->assertOk()->assertSee('data-ai-photo-log', false)->assertSee('The page showed 3 pictures');
    }

    public function test_a_link_must_be_a_web_address_and_never_an_inside_one(): void
    {
        $this->actingAs($this->shop)->post(route('seller.products.from-photos.store'), ['mode' => 'link', 'link' => 'not a link'])->assertSessionHasErrors('link');
        $this->post(route('seller.products.from-photos.store'), ['mode' => 'link', 'link' => 'ftp://files.test/x'])->assertSessionHasErrors('link');
        // Neither photos nor a link: both boxes say so
        $this->post(route('seller.products.from-photos.store'), [])->assertSessionHasErrors(['link', 'photos']);
        $this->assertSame(0, AiListing::count());

        // An address inside the server's own network is refused by the safe fetch: nothing is requested
        Http::fake();
        $inside = $this->give(['link' => 'http://intranet.test/admin']);
        $this->assertSame(AiListing::FAILED, $inside->status);
        Http::assertNothingSent();
        $this->assertCount(0, $this->fake->sent);
    }

    public function test_photos_and_a_link_together_are_read_together_and_all_of_a_pages_photos_are_offered(): void
    {
        // A page with ten photos: eight are offered (a product shows eight after its main image), not four
        $images = implode(',', array_map(fn ($n) => '"https://www.philips.test/img/p'.$n.'.png"', range(1, 10)));
        Http::fake([
            'www.philips.test/gc1740' => Http::response(str_replace('"https://www.philips.test/img/a.png","https://www.philips.test/img/b.png"', $images, $this->page()), 200, ['Content-Type' => 'text/html']),
            'www.philips.test/img/*' => fn ($request) => Http::response($this->picture($request->url()), 200, ['Content-Type' => 'image/png']),
            '*' => Http::response('', 404),
        ]);
        $this->fake->answers = [$this->read(['specifications' => 'Power 2000 W', 'origin' => '']), $this->written()];

        $this->actingAs($this->shop)->post(route('seller.products.from-photos.store'), ['link' => self::PAGE, 'photos' => [\Illuminate\Http\UploadedFile::fake()->image('front.jpg', 900, 600)]])
            ->assertSessionHasNoErrors()->assertRedirect();
        $listing = AiListing::latest('id')->first();
        $this->assertSame(AiListing::READY, $listing->status);
        $this->assertSame(self::PAGE, $listing->source_url);
        $this->assertCount(1, (array) $listing->photos);
        $this->assertCount(\App\Jobs\ReadListingLink::MAX_PAGE_PHOTOS, (array) $listing->found['maker_photos']);

        // One reading, sent the shop's photo and the page's words, told the photos win
        $sent = $this->fake->sent[0];
        $content = $sent['messages'][0]['content'];
        $this->assertGreaterThan(1, count($content), 'the photo goes with the page');
        $this->assertStringContainsString('the shop\'s photos of it and from its web page', (string) collect($content)->pluck('text')->filter()->implode(' '));
        $this->assertStringContainsString('the photos win', json_encode($sent));
        $this->assertCount(0, $this->fake->searched);

        // The form: the shop's own photos kept, the page's beside them unticked, and said to be from both
        $form = $this->get(route('seller.products.create', ['ai_listing' => $listing->id]))->assertOk()
            ->assertSee('Filled in from your photos and the page you gave')->assertSee('name="ai_photos[]"', false)
            ->assertSee('data-ai-web-photos', false)->assertDontSee('data-ai-page-photos', false);
        $this->assertSame(0, substr_count($form->getContent(), 'name="ai_web_photos[]" value="0" checked'));
        $this->assertSame(8, substr_count($form->getContent(), 'name="ai_web_photos[]"'));
    }

    public function test_with_photos_a_link_that_cannot_be_opened_falls_back_to_the_photos_alone(): void
    {
        $this->fakeSite();
        $this->fake->answers = [$this->read(['specifications' => '', 'origin' => '']), $this->written()];

        $this->actingAs($this->shop)->post(route('seller.products.from-photos.store'), ['link' => 'https://blocked.test/item', 'photos' => [\Illuminate\Http\UploadedFile::fake()->image('front.jpg', 900, 600)]])
            ->assertSessionHasNoErrors()->assertRedirect();
        $listing = AiListing::latest('id')->first();
        $this->assertNotSame(AiListing::FAILED, $listing->status);
        $this->assertNull($listing->source_url);
        $this->assertSame('https://blocked.test/item', $listing->read['unread_link']);
        $this->get(route('seller.products.create', ['ai_listing' => $listing->id]))->assertOk()->assertSee('data-ai-unread-link', false)->assertSee('filled in from your photos alone');
    }

    public function test_a_link_for_another_product_than_the_photos_is_not_used_and_the_form_says_so(): void
    {
        $this->fakeSite();
        $this->fake->answers = [$this->read(['name' => 'Borges Apple Cider Vinegar', 'brand' => 'Borges', 'specifications' => '', 'origin' => '', 'problem' => 'PAGE MISMATCH: The page is for a Philips steam iron; the photos show a bottle of vinegar.']), $this->written()];

        $this->actingAs($this->shop)->post(route('seller.products.from-photos.store'), ['link' => self::PAGE, 'photos' => [\Illuminate\Http\UploadedFile::fake()->image('front.jpg', 900, 600)]])
            ->assertSessionHasNoErrors()->assertRedirect();
        $listing = AiListing::latest('id')->first();
        $this->assertNotSame(AiListing::FAILED, $listing->status);
        $this->assertNull($listing->source_url, 'it goes on as a listing from photos');
        $this->assertSame(self::PAGE, $listing->read['mismatched_link']['url']);
        $this->assertSame([], array_values((array) ($listing->found['maker_photos'] ?? [])), 'none of the other product\'s photos are offered');
        $this->assertSame([], \Illuminate\Support\Facades\Storage::disk('public')->allFiles('products'), 'and none are kept');

        $this->get(route('seller.products.create', ['ai_listing' => $listing->id]))->assertOk()
            ->assertSee('data-ai-mismatched-link', false)->assertSee('The link is for a different product, so it was not used.')
            ->assertSee('The page is for a Philips steam iron; the photos show a bottle of vinegar.')->assertSee('Filled in from your photos');
    }
}
