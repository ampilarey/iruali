<?php

namespace App\Console\Commands;

use App\Services\Esim\EsimAccessClient;
use App\Services\Esim\EsimAccessException;
use App\Services\Esim\EsimCatalogue;
use Illuminate\Console\Command;

/**
 * Reads the plans and destinations eSIM Access offers into the database (EsimCatalogue).
 */
class EsimSync extends Command
{
    protected $signature = 'esim:sync';

    protected $description = 'Refresh the travel eSIM plans and prices from eSIM Access';

    public function handle(EsimCatalogue $catalogue): int
    {
        if (! EsimAccessClient::configured()) {
            $this->info('eSIM Access is not set up (Admin → eSIM).');

            return self::SUCCESS;
        }
        app(\App\Services\Esim\EsimCare::class)->watchBalance(); // a few times a day, whether or not anything sold (and whether or not the plans can be read)
        try {
            $result = $catalogue->sync();
        } catch (EsimAccessException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info($result['packages'].' plans in '.$result['locations'].' destinations.');

        return self::SUCCESS;
    }
}
