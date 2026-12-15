<?php

namespace App\Http\Controllers\Api\Webhooks;

use App\Http\Controllers\Controller;
use App\Support\Sms;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Accusés de réception (DR) Orange SMS. URL secrète non devinable ; seul le statut est conservé. */
class OrangeSmsController extends Controller
{
    public const STATUSES = ['DeliveredToNetwork', 'DeliveryUncertain', 'DeliveryImpossible', 'MessageWaiting', 'DeliveredToTerminal'];

    public function dr(Request $r, string $token)
    {
        abort_unless(hash_equals(Sms::drToken(), $token), 404);
        $n = (array) $r->input('deliveryInfoNotification', []);
        $id = mb_substr((string) ($n['callbackData'] ?? ''), 0, 120);
        $status = (string) ($n['deliveryInfo']['deliveryStatus'] ?? '');
        if ($id !== '' && in_array($status, self::STATUSES, true)) {
            DB::table('sms_messages')->where('provider_id', $id)->update(['delivery_status' => $status, 'delivery_at' => now(), 'updated_at' => now()]);
        }

        return response()->json(['ok' => true]);
    }
}
