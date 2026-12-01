<?php

namespace App\Http\Controllers;

use App\Models\EsimOrder;
use App\Models\Setting;
use App\Services\Esim\EsimCare;
use App\Services\Esim\EsimProvisioner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * eSIM Access calls this when an eSIM is ready, changes state, is nearly out of data or has a day
 * left. Its calls carry no signature, so the address itself holds a long random key (Admin → Travel
 * eSIMs sets it at eSIM Access) and a call is only ever a hint: iruali asks eSIM Access for the
 * truth before anything is changed or anyone is told. Always answers 200 quickly.
 */
class EsimWebhookController extends Controller
{
    public function handle(Request $request, string $key, EsimProvisioner $provisioner, EsimCare $care)
    {
        $saved = (string) Setting::get('esim_webhook_key');
        abort_unless($saved !== '' && hash_equals($saved, $key), 404);

        $type = (string) $request->input('notifyType');
        $id = (string) $request->input('notifyId');
        $content = (array) $request->input('content', []);
        // The same notice sent twice is handled once
        if ($id !== '' && ! Cache::add('esim.notice.'.$id, true, now()->addDay())) {
            return response()->json(['ok' => true]);
        }

        try {
            if ($type === 'ORDER_STATUS') {
                $esim = EsimOrder::where('transaction_id', (string) ($content['transactionId'] ?? ''))->orWhere(fn ($q) => $q->whereNotNull('provider_order_no')->where('provider_order_no', (string) ($content['orderNo'] ?? '-')))->first();
                if ($esim && $esim->status === EsimOrder::ORDERING) {
                    $provisioner->advance($esim);
                }
            } elseif (in_array($type, ['ESIM_STATUS', 'DATA_USAGE', 'VALIDITY_USAGE'], true)) {
                $tran = (string) ($content['esimTranNo'] ?? '');
                $esim = $tran !== '' ? EsimOrder::where('kind', 'new')->where('esim_tran_no', $tran)->first() : null;
                if ($esim) {
                    $care->refresh($esim, 0);
                }
            }
        } catch (Throwable $e) {
            report($e);
        }

        return response()->json(['ok' => true]);
    }
}
