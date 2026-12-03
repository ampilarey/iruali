<?php

namespace Tests\Feature;

use App\Services\BmlConnect;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * BmlConnect::keyRefused(): only a plain 401 or 403 from BML counts as the key being turned away.
 * The deploy's smoke test relies on it not to roll back a deploy for the bank's side (iruali:smoke).
 */
class BmlKeyRefusedTest extends TestCase
{
    /** @var int|null what BML answers; null = no answer at all */
    protected ?int $answer = 401;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.bml.api_key' => 'live-key', 'services.bml.environment' => 'production', 'services.bml.base_uri' => 'https://bml.test/public', 'services.bml.fake' => false]);
        Http::fake(['bml.test/*' => function () {
            if ($this->answer === null) {
                throw new ConnectionException('Connection timed out');
            }

            return Http::response(['message' => 'x'], $this->answer);
        }]);
    }

    public function test_only_401_and_403_mean_the_key_is_refused(): void
    {
        $bml = app(BmlConnect::class);
        foreach ([401 => true, 403 => true, 404 => false, 200 => false, 500 => false, 503 => false] as $status => $refused) {
            $this->answer = $status;
            $this->assertSame($refused, $bml->keyRefused(), "HTTP {$status}");
        }

        $this->answer = null; // BML not answering is not a refused key
        $this->assertFalse($bml->keyRefused());
    }

    public function test_it_asks_for_a_transaction_that_cannot_exist_and_nothing_else(): void
    {
        app(BmlConnect::class)->keyRefused();

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'GET' && preg_match('#/public/v2/transactions/[0-9a-f]{24}$#', $request->url()) === 1);
    }

    public function test_without_a_key_nothing_is_asked(): void
    {
        config(['services.bml.api_key' => null]);

        $this->assertFalse(app(BmlConnect::class)->keyRefused());
        Http::assertNothingSent();
    }
}
