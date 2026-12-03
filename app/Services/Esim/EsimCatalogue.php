<?php

namespace App\Services\Esim;

use App\Models\EsimLocation;
use App\Models\EsimPackage;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The plans and destinations eSIM Access offers, copied into esim_packages and esim_locations
 * (esim:sync every few hours, and "Refresh" in Admin → eSIM). A plan or destination that is no
 * longer offered is kept but marked unavailable, so old orders still show what was bought.
 */
class EsimCatalogue
{
    public function __construct(protected EsimAccessClient $client) {}

    /**
     * @return array{packages: int, locations: int}
     */
    public function sync(): array
    {
        $lock = Cache::lock('esim.sync', 300);
        if (! $lock->get()) {
            throw new EsimAccessException('The plan list is being refreshed already. Try again in a minute.');
        }

        try {
            $locations = $this->client->locations();
            $packages = $this->client->packages();
            if ($packages === []) {
                // An empty answer is a fault, not "eSIM Access sells nothing": keep what we have
                throw new EsimAccessException('eSIM Access sent an empty plan list. Nothing was changed.');
            }
            $now = now();

            DB::transaction(function () use ($locations, $packages, $now) {
                $seen = [];
                foreach ($locations as $row) {
                    $code = strtoupper(trim((string) ($row['code'] ?? '')));
                    if ($code === '') {
                        continue;
                    }
                    $location = EsimLocation::where('code', $code)->first() ?? new EsimLocation;
                    $location->forceFill([
                        'code' => $code, 'name' => mb_substr((string) ($row['name'] ?? $code), 0, 190), 'type' => (int) ($row['type'] ?? 1) === 2 ? 2 : 1,
                        'countries' => collect((array) ($row['subLocationList'] ?? []))->filter(fn ($s) => is_array($s))
                            ->map(fn (array $s) => ['code' => (string) ($s['code'] ?? ''), 'name' => (string) ($s['name'] ?? '')])->values()->all() ?: null,
                        'available' => true,
                    ])->save();
                    $seen[] = $code;
                }
                if ($seen !== []) {
                    EsimLocation::whereNotIn('code', $seen)->update(['available' => false]);
                }

                $codes = [];
                foreach ($packages as $row) {
                    $code = trim((string) ($row['packageCode'] ?? ''));
                    if ($code === '' || (int) ($row['price'] ?? 0) <= 0 || (string) ($row['currencyCode'] ?? 'USD') !== 'USD') {
                        continue;
                    }
                    $package = EsimPackage::where('package_code', $code)->first() ?? new EsimPackage;
                    $package->forceFill([
                        'package_code' => $code,
                        'slug' => filled($row['slug'] ?? null) ? mb_substr((string) $row['slug'], 0, 80) : null,
                        'name' => mb_substr((string) ($row['name'] ?? $code), 0, 190),
                        'location_code' => self::locationCode($row),
                        'location' => (string) ($row['location'] ?? ''),
                        'price' => (int) $row['price'],
                        'retail_price' => isset($row['retailPrice']) ? (int) $row['retailPrice'] : null,
                        'volume' => (int) ($row['volume'] ?? 0),
                        'duration' => max(1, (int) ($row['duration'] ?? 1)),
                        'duration_unit' => mb_substr((string) ($row['durationUnit'] ?? 'DAY'), 0, 10),
                        'unused_valid_time' => isset($row['unusedValidTime']) ? (int) $row['unusedValidTime'] : null,
                        'data_type' => (int) ($row['dataType'] ?? 1) ?: 1,
                        'active_type' => (int) ($row['activeType'] ?? 2) ?: 2,
                        'sms_status' => (int) ($row['smsStatus'] ?? 0),
                        'support_topup_type' => (int) ($row['supportTopUpType'] ?? 1) ?: 1,
                        'speed' => filled($row['speed'] ?? null) ? mb_substr((string) $row['speed'], 0, 40) : null,
                        'ip_export' => filled($row['ipExport'] ?? null) ? mb_substr((string) $row['ipExport'], 0, 10) : null,
                        'fup_policy' => filled($row['fupPolicy'] ?? null) ? mb_substr((string) $row['fupPolicy'], 0, 60) : null,
                        'networks' => collect((array) ($row['locationNetworkList'] ?? []))->filter(fn ($n) => is_array($n))->map(fn (array $n) => [
                            'country' => (string) ($n['locationName'] ?? ''),
                            'operators' => collect((array) ($n['operatorList'] ?? []))->filter(fn ($o) => is_array($o))
                                ->map(fn (array $o) => ['name' => (string) ($o['operatorName'] ?? ''), 'type' => (string) ($o['networkType'] ?? '')])->values()->all(),
                        ])->values()->all(),
                        'available' => true,
                        'synced_at' => $now,
                    ])->save();
                    $codes[] = $code;
                }
                EsimPackage::whereNotIn('package_code', $codes)->update(['available' => false]);
            });

            Setting::set(['esim_synced_at' => $now->toIso8601String()]);

            return ['packages' => EsimPackage::where('available', true)->count(), 'locations' => EsimLocation::where('available', true)->count()];
        } finally {
            $lock->release();
        }
    }

    /**
     * The destination a plan belongs to: its own locationCode, else the one country it covers, else
     * the front of its slug ("NA-3_1_7" → "NA-3").
     *
     * @param  array<string, mixed>  $row
     */
    public static function locationCode(array $row): string
    {
        $code = trim((string) ($row['locationCode'] ?? ''));
        if ($code === '') {
            $location = trim((string) ($row['location'] ?? ''));
            $code = $location !== '' && ! str_contains($location, ',') ? $location : (string) strtok((string) ($row['slug'] ?? ''), '_');
        }

        return mb_substr(strtoupper($code !== '' ? $code : 'OTHER'), 0, 30);
    }

    /**
     * The destinations shown first on /esim, in the owner's order.
     *
     * @return list<string>
     */
    public static function featured(): array
    {
        $saved = array_values(array_filter(array_map(fn ($c) => strtoupper(trim($c)), explode(',', (string) Setting::get('esim_featured')))));

        return $saved !== [] ? $saved : (array) config('esim.featured');
    }

    /**
     * The countries "All destinations" on /esim starts with, in order (Admin → Travel eSIMs, "Countries listed
     * first"); empty means the list in config/esim.php. The featured ones are left out there: they are cards above.
     *
     * @return list<string>
     */
    public static function common(): array
    {
        $saved = array_values(array_filter(array_map(fn ($c) => strtoupper(trim($c)), explode(',', (string) Setting::get('esim_common')))));

        return $saved !== [] ? $saved : array_values((array) config('esim.common'));
    }
}
