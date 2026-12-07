<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin client for BML Connect v2 (Bank of Maldives payment gateway), redirect method.
 *
 * Amounts are integers in laari (MVR 1.00 = 100), or cents when BML's UAT is used in USD
 * (currency()). The payment result is never taken from
 * the redirect or webhook alone: callers re-fetch the transaction with getTransaction().
 */
class BmlConnect
{
    public function enabled(): bool
    {
        return $this->isFake() || filled(config('services.bml.api_key'));
    }

    /**
     * BML_FAKE=1 (never in production): no call leaves the server. "Creating" a transaction sends
     * the customer straight back to our return URL and the transaction stays unpaid, so the
     * checkout can be walked through end to end (browser tests, a laptop without BML access).
     */
    public function isFake(): bool
    {
        return (bool) config('services.bml.fake') && ! app()->isProduction();
    }

    public function isSandbox(): bool
    {
        return config('services.bml.environment') !== 'production';
    }

    /**
     * The currency transactions are sent in. Live payments are always MVR. BML's UAT (sandbox) only
     * takes USD, so the sandbox sends the same figure in USD unless BML_CURRENCY says otherwise:
     * nothing is really charged there.
     */
    public function currency(): string
    {
        if (! $this->isSandbox()) {
            return 'MVR';
        }

        $currency = strtoupper(trim((string) config('services.bml.currency')));

        return in_array($currency, ['MVR', 'USD'], true) ? $currency : 'USD';
    }

    /**
     * @return array{id: string, url: string, state: string}&array<string, mixed>
     */
    public function createTransaction(array $payload): array
    {
        if ($this->isFake()) {
            $id = 'FAKE'.($payload['localId'] ?? strtoupper(bin2hex(random_bytes(4))));

            return [
                'id' => $id,
                'url' => $payload['redirectUrl'].(str_contains($payload['redirectUrl'], '?') ? '&' : '?').'transactionId='.$id.'&fake=1',
                'state' => 'INITIATED',
                'fake' => true,
            ];
        }

        $response = $this->http()->post('/v2/transactions', $payload);

        if (! $response->successful() || ! $response->json('id') || ! ($response->json('url') ?? $response->json('shortUrl'))) {
            throw new RuntimeException('BML Connect could not create the transaction (HTTP '.$response->status().'): '.mb_substr($response->body(), 0, 300));
        }

        $data = $response->json();
        $data['url'] = $data['url'] ?? $data['shortUrl'];

        return $data;
    }

    public function getTransaction(string $id): array
    {
        if ($this->isFake()) {
            // Never confirmed: a fake payment can only be waited on, not received.
            return ['id' => $id, 'state' => 'CREATED', 'fake' => true];
        }

        // Reads are safe to retry; creating a transaction is not.
        $response = $this->http()->retry(2, 300, throw: false)->get('/v2/transactions/'.rawurlencode($id));

        if (! $response->successful() || ! $response->json('id')) {
            throw new RuntimeException('BML Connect could not load transaction '.$id.' (HTTP '.$response->status().')');
        }

        return $response->json();
    }

    /**
     * getTransaction() failed because BML would not let this API key read the transaction (HTTP 401 or 403), or
     * does not know it under this key (HTTP 404: live BML answers so for a transaction made on the UAT/sandbox).
     */
    public static function wasRefused(\Throwable $e): bool
    {
        return $e instanceof RuntimeException && (bool) preg_match('/^BML Connect could not load transaction .* \(HTTP 40[134]\)$/', $e->getMessage());
    }

    /**
     * Does BML accept the API key at all? Asked with a transaction that cannot exist: "not found" means the key
     * was accepted. Null when that cannot be told (BML refused, or did not answer).
     */
    public function keyAccepted(): ?bool
    {
        if ($this->isFake()) {
            return true;
        }
        try {
            $status = $this->http()->get('/v2/transactions/'.bin2hex(random_bytes(12)))->status();
        } catch (\Throwable) {
            return null;
        }

        return in_array($status, [200, 404], true) ? true : null;
    }

    /**
     * Does BML refuse this site's API key outright? Asked with a transaction that cannot exist: HTTP 401 or 403
     * means the key itself was turned away (switched off, regenerated, or meant for the other environment).
     * False for any other answer and when BML does not answer: a bank that is down is not this case.
     */
    public function keyRefused(): bool
    {
        if ($this->isFake() || ! $this->enabled()) {
            return false;
        }
        try {
            $status = $this->http()->get('/v2/transactions/'.bin2hex(random_bytes(12)))->status();
        } catch (\Throwable) {
            return false;
        }

        return in_array($status, [401, 403], true);
    }

    /**
     * Accept a webhook signed either way BML signs them:
     *  - X-BML-Signature: HMAC-SHA256 of the raw body with the portal webhook secret (BML_WEBHOOK_SECRET)
     *  - X-Signature: SHA-256 of nonce + timestamp + API key (BML Connect v2)
     */
    public function verifyWebhook(\Illuminate\Http\Request $request): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        $secret = config('services.bml.webhook_secret');
        $hmac = $request->header(config('services.bml.webhook_signature_header', 'X-BML-Signature'));
        if ($secret && $hmac && hash_equals(hash_hmac('sha256', $request->getContent(), $secret), strtolower($hmac))) {
            return true;
        }

        return $this->verifyWebhookSignature(
            $request->header('X-Signature-Nonce'),
            $request->header('X-Signature-Timestamp'),
            $request->header('X-Signature')
        );
    }

    public function verifyWebhookSignature(?string $nonce, ?string $timestamp, ?string $signature): bool
    {
        if (! $this->enabled() || ! $nonce || ! $timestamp || ! $signature) {
            return false;
        }

        $expected = hash('sha256', $nonce.$timestamp.config('services.bml.api_key'));

        return hash_equals($expected, strtolower($signature));
    }

    /**
     * BML only accepts letters and digits in localId (max 50).
     */
    public static function localId(string $value): string
    {
        return substr(preg_replace('/[^A-Za-z0-9]/', '', $value), 0, 50);
    }

    /**
     * paymentPortalExperience: the customer accepted our terms on iruali before paying.
     */
    public function portalExperience(): array
    {
        return [
            'externalWebsiteTermsAccepted' => true,
            'externalWebsiteTermsUrl' => config('services.bml.terms_url') ?: route('policies.terms'),
        ];
    }

    public static function toLaari(float|string $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    protected function authorizationHeader(): string
    {
        $key = trim((string) config('services.bml.api_key'));

        return match (config('services.bml.auth_mode', 'auto')) {
            'raw' => $key,
            'bearer_jwt' => 'Bearer '.$key,
            'bearer_basic' => 'Bearer '.base64_encode($key.':'.config('services.bml.app_id')),
            // auto: the key as it is. Both BML's UAT and live refuse "Bearer" with 401 (Bake & Grill found it on
            // the UAT; iruali's live JWT key was refused with "Bearer" and accepted as it is)
            default => $key,
        };
    }

    protected function http(): PendingRequest
    {
        if (! $this->enabled()) {
            throw new RuntimeException('BML Connect is not configured (BML_API_KEY is empty).');
        }

        return Http::baseUrl(rtrim(config('services.bml.base_uri'), '/'))
            ->withHeaders(['Authorization' => $this->authorizationHeader()])
            ->acceptJson()
            ->asJson()
            ->timeout(20);
    }
}
