<?php

namespace App\Services\Esim;

use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * The eSIM Access reseller API (https://docs.esimaccess.com). Every call is a POST with the access
 * code in a header, signed with the secret key (HMAC-SHA256 of timestamp + request id + access code
 * + body). There is no test environment: an eSIM bought for a test is cancelled unused, which
 * returns its cost to the balance.
 */
class EsimAccessClient
{
    /** The keys saved in Admin → eSIM (encrypted), or else the ones in .env. */
    public static function accessCode(): ?string
    {
        return self::saved('esim_access_code') ?? (filled(config('esim.access_code')) ? (string) config('esim.access_code') : null);
    }

    public static function secretKey(): ?string
    {
        return self::saved('esim_secret_key') ?? (filled(config('esim.secret_key')) ? (string) config('esim.secret_key') : null);
    }

    public static function configured(): bool
    {
        return self::accessCode() !== null;
    }

    protected static function saved(string $key): ?string
    {
        $value = (string) Setting::get($key);
        if ($value === '') {
            return null;
        }
        try {
            return Crypt::decryptString($value);
        } catch (Throwable) {
            return null; // saved under another APP_KEY
        }
    }

    /** The prepaid balance, in US dollars. */
    public function balance(?string $accessCode = null, ?string $secretKey = null): float
    {
        $obj = $this->post('/api/v1/open/balance/query', null, $accessCode, $secretKey);

        return round(((int) ($obj['balance'] ?? 0)) / 10000, 2);
    }

    /**
     * Plans. $filter: locationCode ("IN", "!RG" regional, "!GL" global), type (BASE or TOPUP),
     * slug, packageCode, iccid (the top-ups an eSIM can take).
     *
     * @param  array<string, string>  $filter
     * @return list<array<string, mixed>>
     */
    public function packages(array $filter = []): array
    {
        $obj = $this->post('/api/v1/open/package/list', $filter + ['locationCode' => '', 'type' => 'BASE']);

        return array_values(array_filter((array) ($obj['packageList'] ?? []), 'is_array'));
    }

    /**
     * Buy one eSIM of a plan. $transactionId is ours: sent again, eSIM Access treats it as the same
     * order, so a retry never buys twice. $price (1/10,000 USD) is checked by eSIM Access: a plan
     * whose price changed is refused (EsimAccessException::PRICE_CHANGED). Returns its order number;
     * the eSIM itself is prepared in the background (profiles()).
     */
    public function order(string $transactionId, string $packageCode, int $price, ?int $days = null): string
    {
        // A day-pass plan: $price is one day's, periodNum the days, and the amount their product. eSIM Access
        // checks the amount too, so a total it would not charge is refused, never charged differently
        $line = ['packageCode' => $packageCode, 'count' => 1, 'price' => $price] + ($days !== null ? ['periodNum' => $days] : []);
        $obj = $this->post('/api/v1/open/esim/order', [
            'transactionId' => $transactionId, 'amount' => $price * max(1, (int) $days),
            'packageInfoList' => [$line],
        ]);
        $orderNo = (string) ($obj['orderNo'] ?? '');
        if ($orderNo === '') {
            throw new EsimAccessException('eSIM Access did not return an order number.');
        }

        return $orderNo;
    }

    /**
     * The eSIMs of an order. While they are still being prepared eSIM Access answers with
     * EsimAccessException::NOT_READY.
     *
     * @return list<array<string, mixed>>
     */
    public function profiles(string $orderNo): array
    {
        $obj = $this->post('/api/v1/open/esim/query', ['orderNo' => $orderNo, 'iccid' => '', 'pager' => ['pageNum' => 1, 'pageSize' => 20]]);

        return array_values(array_filter((array) ($obj['esimList'] ?? []), 'is_array'));
    }

    /**
     * One eSIM as it is now at eSIM Access (status, data used, when it ends), by its esimTranNo.
     *
     * @return array<string, mixed>|null
     */
    public function profile(string $esimTranNo): ?array
    {
        $obj = $this->post('/api/v1/open/esim/query', ['esimTranNo' => $esimTranNo, 'pager' => ['pageNum' => 1, 'pageSize' => 5]]);

        return collect((array) ($obj['esimList'] ?? []))->first(fn ($p) => is_array($p) && (string) ($p['esimTranNo'] ?? '') === $esimTranNo);
    }

    /** Cancel an eSIM that was never installed: its cost returns to the balance. */
    public function cancel(string $esimTranNo): void
    {
        $this->post('/api/v1/open/esim/cancel', ['esimTranNo' => $esimTranNo]);
    }

    /**
     * The top-up plans this eSIM can take.
     *
     * @return list<array<string, mixed>>
     */
    public function topUpPackages(string $iccid): array
    {
        return $this->packages(['type' => 'TOPUP', 'iccid' => $iccid]);
    }

    /**
     * Add a top-up plan to an eSIM. $transactionId is ours (sent again: the same top-up). $price is
     * checked by eSIM Access. Returns the eSIM's new totals: expiredTime, totalVolume, totalDuration, orderUsage.
     *
     * @return array<string, mixed>
     */
    public function topUp(string $esimTranNo, string $packageCode, string $transactionId, int $price): array
    {
        return $this->post('/api/v1/open/esim/topup', ['esimTranNo' => $esimTranNo, 'packageCode' => $packageCode, 'transactionId' => $transactionId, 'amount' => (string) $price]);
    }

    /** Tell eSIM Access where to send its notifications (it tests the address first and refuses one that does not answer). */
    public function saveWebhook(string $url): void
    {
        $this->post('/api/v1/open/webhook/save', ['webhook' => $url]);
    }

    /** @return list<array<string, mixed>> */
    public function locations(): array
    {
        $obj = $this->post('/api/v1/open/location/list', []);

        return array_values(array_filter((array) ($obj['locationList'] ?? []), 'is_array'));
    }

    /**
     * @param  array<string, mixed>|null  $body  null: an empty body
     * @return array<string, mixed> the response's "obj"
     */
    public function post(string $path, ?array $body, ?string $accessCode = null, ?string $secretKey = null): array
    {
        $accessCode ??= self::accessCode();
        $secretKey ??= self::secretKey();
        if ($accessCode === null) {
            throw new EsimAccessException('eSIM Access is not set up (Admin → eSIM).');
        }

        $json = $body === null ? '' : (string) json_encode((object) $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers = ['RT-AccessCode' => $accessCode];
        if ($secretKey !== null) {
            $timestamp = (string) (int) round(microtime(true) * 1000);
            $requestId = (string) Str::uuid();
            $headers += [
                'RT-Timestamp' => $timestamp, 'RT-RequestID' => $requestId,
                'RT-Signature' => strtolower(hash_hmac('sha256', $timestamp.$requestId.$accessCode.$json, $secretKey)),
            ];
        }

        try {
            $response = Http::timeout((int) config('esim.timeout', 20))->withHeaders($headers)
                ->withBody($json, 'application/json')->post(rtrim((string) config('esim.base_url'), '/').$path);
        } catch (Throwable $e) {
            throw new EsimAccessException('eSIM Access could not be reached. Try again in a moment.');
        }

        $data = $response->json();
        if (! is_array($data) || ! filter_var($data['success'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $code = is_array($data) && isset($data['errorCode']) ? (string) $data['errorCode'] : null;
            $message = is_array($data) ? (string) ($data['errorMsg'] ?? $data['errorMessage'] ?? '') : '';

            throw new EsimAccessException($message !== '' ? $message : 'eSIM Access answered with an error (HTTP '.$response->status().').', $code);
        }

        return is_array($data['obj'] ?? null) ? $data['obj'] : [];
    }
}
