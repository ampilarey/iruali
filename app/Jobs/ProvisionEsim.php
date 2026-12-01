<?php

namespace App\Jobs;

use App\Models\EsimOrder;
use App\Services\Esim\EsimProvisioner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Buys and fetches a paid eSIM (EsimProvisioner), looking again every few seconds while eSIM Access
 * prepares it. Whatever is still open after that is picked up by esim:provision each minute.
 */
class ProvisionEsim implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 8;

    public function __construct(public int $esimOrderId) {}

    public function handle(EsimProvisioner $provisioner): void
    {
        $esim = EsimOrder::find($this->esimOrderId);
        if (! $esim || $esim->status !== EsimOrder::ORDERING) {
            return;
        }
        if ($provisioner->advance($esim)->status === EsimOrder::ORDERING && $this->attempts() < $this->tries) {
            $this->release(6);
        }
    }
}
