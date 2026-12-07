<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Models\Role;
use App\Models\ShopStaff;
use App\Models\TelegramLink;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Services\MessagingService;
use App\Services\Telegram\TelegramInbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Answering from Telegram (TelegramReplies): a reply to the bot's message about a conversation or a product
 * question is sent as the answer, by iruali's team as support or by the shop as the shop.
 */
class TelegramRepliesTest extends TestCase
{
    use RefreshDatabase;

    protected int $update = 1;

    protected int $messageId = 100;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sms.driver' => 'log', 'services.telegram.bot_token' => '123:abc']);
        Http::fake(fn ($request) => Http::response(['ok' => true, 'result' => ['message_id' => $this->messageId++]]));
    }

    protected function link(User $user, string $scope, string $chat, ?User $shop = null, string $type = 'private'): void
    {
        $link = new TelegramLink;
        $link->forceFill(['user_id' => $user->id, 'shop_id' => $shop?->id, 'scope' => $scope, 'chat_id' => $chat, 'chat_type' => $type, 'active' => true])->save();
    }

    protected function reply(string $chat, string $from, int $to, string $text, string $type = 'private'): void
    {
        app(TelegramInbox::class)->receive(['update_id' => $this->update++, 'message' => ['text' => $text, 'chat' => ['id' => (int) $chat, 'type' => $type], 'from' => ['id' => (int) $from], 'reply_to_message' => ['message_id' => $to]]]);
    }

    protected function told(string $chat, string $needle): bool
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && (string) $r['chat_id'] === $chat && str_contains((string) $r['text'], $needle))->isNotEmpty();
    }

    public function test_the_team_answers_a_customer_as_iruali_support_by_replying_to_the_alert(): void
    {
        $admin = User::factory()->create(['two_factor_enabled' => true, 'name' => 'Admin Person']);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $this->link($admin, TelegramLink::TEAM, '900');
        $customer = User::factory()->create(['name' => 'Aishath Ali']);
        $messaging = app(MessagingService::class);
        $conversation = $messaging->supportConversation($customer);
        $messaging->send($conversation, $customer, 'customer', 'Where is my refund?');

        $alert = TelegramMessage::where('chat_id', '900')->where('card', 'conv:'.$conversation->id)->sole();
        $this->assertStringContainsString('Where is my refund?', $alert->text);
        $this->assertStringContainsString('Reply to this message to answer', $alert->text);

        $this->reply('900', '900', (int) $alert->message_id, 'It was sent today, you will see it tomorrow.');
        $sent = $conversation->messages()->reorder('id', 'desc')->first();
        $this->assertSame(['admin', $admin->id, 'It was sent today, you will see it tomorrow.'], [$sent->sender_role, (int) $sent->sender_id, $sent->body]);
        $this->assertTrue($this->told('900', 'Sent as iruali support (by Admin Person) to Aishath Ali.'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'message.replied', 'user_id' => $admin->id, 'user_agent' => 'Telegram']);

        // A reply to any other message of the bot, or plain text, is not an answer to anyone
        $count = $conversation->messages()->count();
        $this->reply('900', '900', 99999, 'Hello?');
        $this->assertSame($count, $conversation->messages()->count());

        // Someone else replying in that chat (not connected staff) sends nothing
        $this->reply('900', '4242', (int) $alert->message_id, 'I am not staff');
        $this->assertSame($count, $conversation->messages()->count());
    }

    public function test_a_shop_answers_a_customers_message_and_a_product_question_by_replying(): void
    {
        $shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Reef Goods', 'name' => 'Owner Person']);
        $this->link($shop, TelegramLink::SHOP_OWNER, '500', $shop);
        $this->link($shop, TelegramLink::SHOP_GROUP, '-800', $shop, 'group');
        $packer = User::factory()->create();
        (new ShopStaff)->forceFill(['shop_id' => $shop->id, 'user_id' => $packer->id, 'role' => 'packer', 'invited_by' => $shop->id])->save();
        $this->link($packer, TelegramLink::SHOP_STAFF, '601', $shop);
        $customer = User::factory()->create(['name' => 'Aishath Ali']);
        $product = Product::factory()->create(['seller_id' => $shop->id, 'is_active' => true, 'name' => ['en' => 'Blue Mug']]);

        // A customer's message about the product
        $messaging = app(MessagingService::class);
        $conversation = $messaging->productConversation($customer, $product);
        $messaging->send($conversation, $customer, 'customer', 'Is it dishwasher safe?');
        $inGroup = TelegramMessage::where('chat_id', '-800')->where('card', 'conv:'.$conversation->id)->sole();
        $this->assertStringContainsString('Is it dishwasher safe?', $inGroup->text);

        // The packer (no Messages in their role) cannot answer; the owner can, from the group
        $this->reply('-800', '601', (int) $inGroup->message_id, 'Yes it is', 'group');
        $this->assertSame(1, $conversation->messages()->count());
        $this->reply('-800', '500', (int) $inGroup->message_id, 'Yes it is. Call me on 7771234.', 'group');
        $answer = $conversation->messages()->reorder('id', 'desc')->first();
        $this->assertSame(['seller', $shop->id], [$answer->sender_role, (int) $answer->sender_id]);
        $this->assertStringNotContainsString('7771234', $answer->body, 'phone numbers are hidden, as on the website');
        $this->assertTrue($this->told('-800', 'Sent (by Owner Person). Phone numbers, emails and links were hidden'));

        // A question on the product's page
        $this->actingAs($customer)->post(route('questions.store', $product), ['question' => 'Does it come with a lid or not?'])->assertRedirect();
        $question = ProductQuestion::sole();
        $card = TelegramMessage::where('chat_id', '500')->where('card', 'q:'.$question->id)->sole();
        $this->assertStringContainsString('Question about Blue Mug', $card->text);
        $this->reply('500', '500', (int) $card->message_id, 'Yes, a bamboo lid.');
        $this->assertSame(['Yes, a bamboo lid.', $shop->id, true], [$question->fresh()->answer, (int) $question->fresh()->answered_by, (bool) $question->fresh()->answered_as_shop]);
        $this->assertTrue($this->told('500', 'Answer published on the product\'s page (by Owner Person).'));
        $this->reply('500', '500', (int) $card->message_id, 'No lid');
        $this->assertSame('Yes, a bamboo lid.', $question->fresh()->answer);
        $this->assertTrue($this->told('500', 'This question was already answered'));

        // A closed conversation takes no more answers
        $conversation->update(['status' => 'closed']);
        $this->reply('500', '500', (int) TelegramMessage::where('chat_id', '500')->where('card', 'conv:'.$conversation->id)->sole()->message_id, 'One more thing');
        $this->assertTrue($this->told('500', 'This conversation is closed.'));
    }
}
