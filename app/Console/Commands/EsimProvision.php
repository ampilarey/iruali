<?php

namespace App\Console\Commands;

use App\Models\EsimOrder;
use App\Services\Esim\EsimProvisioner;
use Illuminate\Console\Command;

/**
 * The safety net for paid eSIMs not issued yet (the job and the order page normally do it within
 * seconds): tries each again, and gives up and refunds after EsimProvisioner::GIVE_UP_MINUTES.
 */
class EsimProvision extends Command
{
    protected $signature = 'esim:provision';

    protected $description = 'Issue paid travel eSIMs that are still waiting';

    public function handle(EsimProvisioner $provisioner): int
    {
        $open = EsimOrder::where('status', EsimOrder::ORDERING)->where('updated_at', '<', now()->subSeconds(45))->orderBy('id')->limit(50)->get();
        foreach ($open as $esim) {
            $provisioner->advance($esim);
        }
        $this->info($open->count().' eSIMs looked at.');

        return self::SUCCESS;
    }
}
