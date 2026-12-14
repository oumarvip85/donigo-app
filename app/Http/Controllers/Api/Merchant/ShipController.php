<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Domain\MerchantShipping as MS;
use App\Domain\Pricing;
use App\Http\Controllers\Api\Platform\NetworkController;
use App\Http\Controllers\Controller;
use App\Models\BatchLine;
use App\Models\CodCollection;
use App\Models\CourierPosition;
use App\Models\CourierProfile;
use App\Models\DeliveryCompany;
use App\Models\Incident;
use App\Models\ParcelTemplate;
use App\Models\Proof;
use App\Models\Quote;
use App\Models\ServiceArea;
use App\Models\ServiceLevel;
use App\Models\Shipment;
use App\Models\ShipmentBatch;
use App\Models\ShipmentDraft;
use App\Models\ShipmentEvent;
use App\Models\Ticket;
use App\Support\DomainError;
use App\Support\Merchant;
use App\Support\PdfDoc;
use App\Support\Platform;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** B02–B11, B20, B21 : tableau de bord, lots, colis, étiquettes, envoi unitaire. Données de l'organisation uniquement. */
class ShipController extends Controller
{
    private const IN_TRANSIT = ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP', 'COLLECTED', 'EN_ROUTE_DROPOFF', 'ARRIVED_DROPOFF', 'RESCHEDULED', 'RETURN_PENDING', 'RETURNING'];

    private function mine(Request $r)
    {
        return Shipment::where(['owner_type' => 'merchant', 'owner_id' => Merchant::id($r)]);
    }

    private function batch(Request $r, string $id): ShipmentBatch
    {
        return ShipmentBatch::where(['merchant_id' => Merchant::id($r), 'public_id' => $id])->firstOrFail();
    }

    private function relationFor(Request $r, int $companyId): array
    {
        return Merchant::relation(Merchant::id($r), DeliveryCompany::whereKey($companyId)->value('public_id'));
    }

    // ---------- B02 ----------
    public function dashboard(Request $r)
    {
        $mid = Merchant::id($r);
        $today = now()->startOfDay();
        $q = fn () => $this->mine($r);
        $exceptions = $q()->where(fn ($w) => $w->where('incident_open', true)->orWhereIn('status', ['FAILED_ATTEMPT', 'RETURN_PENDING', 'RETURNING']))->latest('id')->limit(10)->get();

        return response()->json([
            'kpis' => [
                'today' => $q()->where('created_at', '>=', $today)->count(),
                'in_transit' => $q()->whereIn('status', self::IN_TRANSIT)->count(),
                'delivered_today' => $q()->where('status', 'DELIVERED')->where('delivered_at', '>=', $today)->count(),
                'spend_month_xof' => (int) $q()->where('created_at', '>=', now()->startOfMonth())->whereNotIn('status', ['CANCELLED', 'AWAITING_PAYMENT'])->sum('price_xof'),
                'cod_expected_xof' => (int) CodCollection::where('merchant_id', $mid)->where('status', 'expected')->sum('expected_xof'),
            ],
            'batches' => ShipmentBatch::where('merchant_id', $mid)->whereIn('status', ['draft', 'quoted', 'confirmed'])->where(fn ($w) => $w->where('status', '!=', 'confirmed')->orWhere('confirmed_at', '>=', now()->subDays(7)))
                ->latest('id')->limit(5)->get()->map(fn ($b) => $this->batchRow($b)),
            'exceptions' => $exceptions->map(fn ($s) => $this->row($s)),
            'carriers' => AuthController::relations(Merchant::org($r)),
        ]);
    }

    // ---------- Référentiels ----------
    public function options(Request $r)
    {
        $out = [];
        foreach (AuthController::relations(Merchant::org($r)) as $c) {
            if (! $c['usable']) {
                continue;
            }
            $cid = DeliveryCompany::where('public_id', $c['id'])->value('id');
            $c['services'] = ServiceLevel::where(['company_id' => $cid, 'active' => true])->get(['code', 'name', 'delay_minutes', 'max_weight_g'])
                ->filter(fn ($s) => ! $c['terms']['services'] || in_array($s->code, $c['terms']['services'], true))->values();
            $c['communes'] = ServiceArea::where(['company_id' => $cid, 'active' => true])->orderBy('commune')->pluck('commune')->unique()->values();
            $out[] = $c;
        }

        return response()->json(['carriers' => $out, 'templates' => ParcelTemplate::where('active', true)->orderBy('sort')->get(['code', 'name', 'max_weight_g', 'max_length_cm', 'max_width_cm', 'max_height_cm', 'surcharge_xof']),
            'online_payment' => MS::onlinePaymentAvailable(), 'csv_header' => MS::CSV_HEADER, 'max_lines' => MS::MAX_LINES]);
    }

    public function csvTemplate()
    {
        $rows = [MS::CSV_HEADER];

        return response()->streamDownload(function () use ($rows) {
            $h = fopen('php://output', 'w');
            fwrite($h, "\xEF\xBB\xBF");
            foreach ($rows as $row) {
                fputcsv($h, $row, ';', '"', '');
            }
            fclose($h);
        }, 'modele-lot.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // ---------- Lots B03–B09 ----------
    private function batchRow(ShipmentBatch $b): array
    {
        $counts = $b->status === 'confirmed' ? Shipment::where('batch_id', $b->id)->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status') : collect();
        $lines = BatchLine::where('batch_id', $b->id);

        return ['id' => $b->public_id, 'reference' => $b->reference, 'name' => $b->name, 'status' => $b->status, 'carrier' => DeliveryCompany::whereKey($b->company_id)->value('trade_name'),
            'carrier_id' => DeliveryCompany::whereKey($b->company_id)->value('public_id'),
            'pickup_label' => $b->pickup_label, 'pickup_commune' => $b->pickup_commune, 'pickup_instructions' => $b->pickup_instructions,
            'lines' => (clone $lines)->count(), 'invalid' => (clone $lines)->where('status', 'invalid')->count(), 'total_xof' => $b->quote_total_xof,
            'slot' => $b->slot_date ? ['date' => $b->slot_date->toDateString(), 'start' => $b->slot_start, 'end' => $b->slot_end] : null,
            'progress' => $b->status === 'confirmed' ? [
                'total' => (int) $counts->sum(), 'delivered' => (int) ($counts['DELIVERED'] ?? 0), 'in_transit' => (int) collect(self::IN_TRANSIT)->sum(fn ($s) => $counts[$s] ?? 0),
                'waiting' => (int) collect(['CONFIRMED', 'SEARCHING', 'AWAITING_PAYMENT'])->sum(fn ($s) => $counts[$s] ?? 0),
                'incidents' => Shipment::where('batch_id', $b->id)->where(fn ($w) => $w->where('incident_open', true)->orWhere('status', 'FAILED_ATTEMPT'))->count(),
                'cancelled' => (int) (($counts['CANCELLED'] ?? 0) + ($counts['RETURNED'] ?? 0))] : null,
            'confirmed_at' => $b->confirmed_at, 'created_at' => $b->created_at, 'version' => $b->version];
    }

    public function batches(Request $r)
    {
        $q = ShipmentBatch::where('merchant_id', Merchant::id($r))
            ->when($r->query('status'), fn ($w, $s) => $w->where('status', $s), fn ($w) => $w->where('status', '!=', 'cancelled'))
            ->when($r->query('q'), fn ($w, $t) => $w->where(fn ($x) => $x->where('reference', 'like', "%$t%")->orWhere('name', 'like', "%$t%")))->latest('id');
        $p = $q->paginate(Platform::perPage($r));

        return response()->json(['data' => collect($p->items())->map(fn ($b) => $this->batchRow($b)), 'meta' => ['page' => $p->currentPage(), 'last_page' => $p->lastPage(), 'total' => $p->total()]]);
    }

    public function createBatch(Request $r)
    {
        $d = $r->validate(['carrier' => 'required|uuid', 'name' => 'required|string|max:120', 'pickup_label' => 'required|string|max:255', 'pickup_commune' => 'required|string|max:80', 'pickup_instructions' => 'nullable|string|max:500']);
        [$rel] = Merchant::relation(Merchant::id($r), $d['carrier']);
        if (! Pricing::areaFor($rel->company_id, $d['pickup_commune'])) {
            throw new DomainError('validation_failed', 'Certains champs sont invalides.', 422);
        }
        $b = ShipmentBatch::create(['reference' => Platform::reference('LOT', 'shipment_batches'), 'merchant_id' => Merchant::id($r), 'company_id' => $rel->company_id, 'name' => $d['name'],
            'pickup_label' => $d['pickup_label'], 'pickup_commune' => $d['pickup_commune'], 'pickup_instructions' => $d['pickup_instructions'] ?? null, 'created_by' => $r->user()->id]);
        Merchant::audit($r, 'batch.created', 'batch', $b->reference);

        return response()->json(['data' => $this->batchRow($b)], 201);
    }

    public function showBatch(Request $r, string $id)
    {
        $b = $this->batch($r, $id);
        $lines = BatchLine::where('batch_id', $b->id)->orderBy('line_no')->get()->map(fn ($l) => ['no' => $l->line_no, 'data' => $l->data, 'status' => $l->status,
            'errors' => (object) ($l->errors['fields'] ?? []), 'warnings' => (object) ($l->errors['warnings'] ?? []), 'price_xof' => $l->price_xof,
            'shipment' => $l->shipment_id ? $this->row(Shipment::find($l->shipment_id)) : null]);

        return response()->json(['data' => $this->batchRow($b) + ['quote' => $b->quote, 'quote_version' => $b->quote_version, 'quote_expires_at' => $b->quote_expires_at, 'billing_mode' => $b->billing_mode, 'items' => $lines]]);
    }

    public function updateBatch(Request $r, string $id)
    {
        $d = $r->validate(['name' => 'required|string|max:120', 'pickup_label' => 'required|string|max:255', 'pickup_commune' => 'required|string|max:80', 'pickup_instructions' => 'nullable|string|max:500']);
        $b = $this->batch($r, $id);
        if (! Pricing::areaFor($b->company_id, $d['pickup_commune'])) {
            throw DomainError::rule('out_of_coverage', 'Commune de collecte hors couverture.');
        }
        DB::transaction(function () use ($b, $d) {
            MS::touch($b);
            $b->update($d);
        });

        return response()->json(['data' => $this->batchRow($b->fresh())]);
    }

    public function cancelBatch(Request $r, string $id)
    {
        $b = $this->batch($r, $id);
        DB::transaction(function () use ($b) {
            MS::touch($b);
            $b->update(['status' => 'cancelled']);
        });
        Merchant::audit($r, 'batch.cancelled', 'batch', $b->reference);

        return response()->json(['ok' => true]);
    }

    private function lineRules(): array
    {
        return ['external_ref' => 'nullable|string|max:60', 'recipient_name' => 'nullable|string|max:120', 'recipient_phone' => 'nullable|string|max:30', 'destination_label' => 'nullable|string|max:255',
            'destination_commune' => 'nullable|string|max:80', 'template' => 'nullable|string|max:30', 'weight_g' => 'nullable', 'content' => 'nullable|string|max:160',
            'declared_value_xof' => 'nullable', 'cod_amount_xof' => 'nullable'];
    }

    public function addLines(Request $r, string $id)
    {
        $d = $r->validate(['lines' => 'required|array|min:1|max:'.MS::MAX_LINES] + collect($this->lineRules())->mapWithKeys(fn ($v, $k) => ["lines.*.$k" => $v])->all());

        return $this->storeLines($r, $this->batch($r, $id), $d['lines']);
    }

    public function import(Request $r, string $id)
    {
        $r->validate(['file' => 'required|file|max:1024|mimes:csv,txt']);
        $rows = MS::parseCsv(file_get_contents($r->file('file')->getRealPath()));

        return $this->storeLines($r, $this->batch($r, $id), $rows, true);
    }

    private function storeLines(Request $r, ShipmentBatch $b, array $rows, bool $import = false)
    {
        [, $terms] = $this->relationFor($r, $b->company_id);
        DB::transaction(function () use ($b, $rows, $terms) {
            $b = ShipmentBatch::whereKey($b->id)->lockForUpdate()->first();
            MS::touch($b);
            $next = (int) BatchLine::where('batch_id', $b->id)->max('line_no');
            if ($next + count($rows) > MS::MAX_LINES) {
                throw DomainError::rule('too_many_lines', 'Maximum '.MS::MAX_LINES.' lignes par lot.');
            }
            foreach ($rows as $row) {
                BatchLine::create(['batch_id' => $b->id, 'line_no' => ++$next, 'data' => MS::clean($row)]);
            }
            MS::revalidate($b, $terms);
        });
        if ($import) {
            Merchant::audit($r, 'batch.imported', 'batch', $b->reference, after: ['lines' => count($rows)]);
        }

        return $this->showBatch($r, $b->public_id)->setStatusCode(201);
    }

    public function updateLine(Request $r, string $id, int $no)
    {
        $d = $r->validate($this->lineRules());
        $b = $this->batch($r, $id);
        [, $terms] = $this->relationFor($r, $b->company_id);
        DB::transaction(function () use ($b, $no, $d, $terms) {
            $b = ShipmentBatch::whereKey($b->id)->lockForUpdate()->first();
            MS::touch($b);
            BatchLine::where(['batch_id' => $b->id, 'line_no' => $no])->firstOrFail()->update(['data' => MS::clean($d)]);
            MS::revalidate($b, $terms);
        });

        return $this->showBatch($r, $id);
    }

    public function deleteLine(Request $r, string $id, int $no)
    {
        $b = $this->batch($r, $id);
        [, $terms] = $this->relationFor($r, $b->company_id);
        DB::transaction(function () use ($b, $no, $terms) {
            $b = ShipmentBatch::whereKey($b->id)->lockForUpdate()->first();
            MS::touch($b);
            BatchLine::where(['batch_id' => $b->id, 'line_no' => $no])->firstOrFail()->delete();
            MS::revalidate($b, $terms);
        });

        return $this->showBatch($r, $id);
    }

    public function quoteBatch(Request $r, string $id)
    {
        $d = $r->validate(['service' => 'required|string|max:20']);
        $b = $this->batch($r, $id);
        [, $terms] = $this->relationFor($r, $b->company_id);
        MS::quoteBatch($b, $terms, $d['service']);

        return $this->showBatch($r, $id);
    }

    public function slots(Request $r)
    {
        $d = $r->validate(['carrier' => 'required|uuid', 'date' => 'required|date_format:Y-m-d']);
        [$rel] = Merchant::relation(Merchant::id($r), $d['carrier']);
        $days = [];
        for ($i = 0; $i < 14; $i++) {
            $day = now()->startOfDay()->addDays($i);
            $days[] = ['date' => $day->toDateString(), 'available' => collect(MS::slots($rel->company_id, $day))->contains('available', true)];
        }

        return response()->json(['date' => $d['date'], 'slots' => MS::slots($rel->company_id, Carbon::parse($d['date'])), 'days' => $days]);
    }

    public function confirmBatch(Request $r, string $id)
    {
        $d = $r->validate(['quote_version' => 'required|integer', 'slot_date' => 'required|date_format:Y-m-d', 'slot_start' => 'required|date_format:H:i']);
        $b = MS::confirmBatch($this->batch($r, $id), $r->user(), $d['quote_version'], $d['slot_date'], $d['slot_start']);
        Merchant::audit($r, 'batch.confirmed', 'batch', $b->reference, after: ['total_xof' => $b->quote_total_xof, 'slot' => $d['slot_date'].' '.$d['slot_start']]);

        return $this->showBatch($r, $id);
    }

    // ---------- Colis B09–B10 ----------
    public function row(Shipment $s): array
    {
        return ['id' => $s->public_id, 'reference' => $s->reference, 'status' => $s->status, 'status_label' => NetworkController::STATUS_LABELS[$s->status] ?? $s->status,
            'recipient' => $s->recipient_name, 'destination' => $s->destination_label, 'commune' => $s->destination_commune, 'price_xof' => (int) $s->price_xof,
            'cod_xof' => (int) $s->cod_amount_xof, 'incident' => (bool) $s->incident_open, 'batch' => $s->batch_id ? ShipmentBatch::whereKey($s->batch_id)->value('reference') : null,
            'service' => $s->service, 'due_at' => $s->due_at, 'delivered_at' => $s->delivered_at, 'created_at' => $s->created_at, 'label' => (bool) $s->label_code];
    }

    public function shipments(Request $r)
    {
        $q = $this->mine($r)
            ->when($r->query('batch'), fn ($w, $b) => $w->where('batch_id', ShipmentBatch::where(['merchant_id' => Merchant::id($r), 'public_id' => $b])->value('id') ?? 0))
            ->when($r->query('status'), function ($w, $s) {
                return match ($s) {
                    'in_transit' => $w->whereIn('status', self::IN_TRANSIT), 'delivered' => $w->where('status', 'DELIVERED'),
                    'incident' => $w->where(fn ($x) => $x->where('incident_open', true)->orWhere('status', 'FAILED_ATTEMPT')),
                    'waiting' => $w->whereIn('status', ['CONFIRMED', 'SEARCHING', 'AWAITING_PAYMENT']), 'cancelled' => $w->whereIn('status', ['CANCELLED', 'RETURNED']),
                    default => $w->where('status', $s),
                };
            })
            ->when($r->query('q'), fn ($w, $t) => $w->where(fn ($x) => $x->where('reference', 'like', "%$t%")->orWhere('recipient_name', 'like', "%$t%")))->latest('id');
        $p = $q->paginate(Platform::perPage($r));

        return response()->json(['data' => collect($p->items())->map(fn ($s) => $this->row($s)), 'meta' => ['page' => $p->currentPage(), 'last_page' => $p->lastPage(), 'total' => $p->total()]]);
    }

    public function show(Request $r, string $id)
    {
        $s = $this->mine($r)->where('public_id', $id)->firstOrFail();
        $courier = $s->courier_id ? CourierProfile::with('user:id,name')->find($s->courier_id) : null;
        $pos = $courier && in_array($s->status, self::IN_TRANSIT, true) ? CourierPosition::where('courier_id', $courier->id)->latest('recorded_at')->first() : null;
        $cod = CodCollection::where('shipment_id', $s->id)->first();

        return response()->json(['data' => $this->row($s) + [
            'origin' => $s->origin_label, 'recipient_phone' => Platform::mask($s->recipient_phone), 'weight_g' => $s->weight_g, 'content' => $s->content_label, 'declared_value_xof' => $s->declared_value_xof,
            'billing_mode' => $s->billing_mode, 'payment_status' => $s->payment_status, 'breakdown' => $s->snapshot['quote'] ?? null, 'attempts' => (int) $s->attempts,
            'courier' => $courier ? ['first_name' => explode(' ', (string) $courier->user?->name)[0], 'vehicle' => $courier->vehicle] : null,
            'position' => $pos ? ['recorded_at' => $pos->recorded_at] : null, 'maps_available' => Pricing::mapsAvailable(),
            'cod' => $cod ? ['status' => $cod->status, 'expected_xof' => (int) $cod->expected_xof, 'collected_xof' => $cod->collected_xof] : null,
            'timeline' => ShipmentEvent::where('shipment_id', $s->id)->orderBy('occurred_at')->get()->map(fn ($e) => ['label' => NetworkController::STATUS_LABELS[$e->to_status] ?? $e->type, 'type' => $e->type, 'at' => $e->occurred_at,
                'note' => in_array($e->type, ['cancelled', 'failed_attempt', 'rescheduled', 'incident'], true) ? $e->note : null]),
            'proofs' => Proof::where('shipment_id', $s->id)->whereNotNull('path')->get()->map(fn ($p) => ['id' => $p->public_id, 'stage' => $p->stage, 'type' => $p->type, 'at' => $p->created_at]),
            'incidents' => Incident::where('shipment_id', $s->id)->latest('id')->get()->map(fn ($i) => ['type' => $i->type, 'status' => $i->status, 'at' => $i->created_at]),
            'ticket' => Ticket::where(['shipment_id' => $s->id, 'merchant_id' => Merchant::id($r)])->latest('id')->value('public_id'),
        ]]);
    }

    public function proof(Request $r, string $id, string $proof)
    {
        $s = $this->mine($r)->where('public_id', $id)->firstOrFail();
        $p = Proof::where('shipment_id', $s->id)->where('public_id', $proof)->whereNotNull('path')->firstOrFail();
        Merchant::audit($r, 'proof.viewed', 'shipment', $s->reference);

        return Storage::disk('local')->download($p->path, $s->reference.'-'.$p->stage.'.'.pathinfo($p->path, PATHINFO_EXTENSION));
    }

    // ---------- B11 étiquettes ----------
    public function labels(Request $r)
    {
        $d = $r->validate(['shipments' => 'required|array|min:1|max:200', 'shipments.*' => 'uuid']);
        $rows = $this->mine($r)->whereIn('public_id', $d['shipments'])->whereNotNull('label_code')->orderBy('id')->get();
        if ($rows->count() !== count(array_unique($d['shipments']))) {
            throw new DomainError('not_found', 'Ressource introuvable.', 404);
        }
        $org = Merchant::org($r);
        $labels = $rows->map(fn ($s) => ['s' => $s, 'qr' => self::qrMatrix($s->label_code), 'carrier' => DeliveryCompany::whereKey($s->company_id)->value('trade_name'),
            'template' => $s->parcel_template_id ? ParcelTemplate::whereKey($s->parcel_template_id)->value('name') : null]);
        Merchant::audit($r, 'labels.generated', 'shipment', null, after: ['count' => $rows->count()]);

        return PdfDoc::download('pdf.labels', ['labels' => $labels, 'org' => $org], 'etiquettes-'.now()->format('Ymd-His').'.pdf', [0, 0, 288, 432]);
    }

    /** Matrice QR du code opaque (aucune donnée personnelle encodée). */
    public static function qrMatrix(string $code): array
    {
        $m = Encoder::encode($code, ErrorCorrectionLevel::M(), 'ISO-8859-1')->getMatrix();
        $out = [];
        for ($y = 0; $y < $m->getHeight(); $y++) {
            $row = [];
            for ($x = 0; $x < $m->getWidth(); $x++) {
                $row[] = $m->get($x, $y) === 1;
            }
            $out[] = $row;
        }

        return $out;
    }

    // ---------- B20 envoi unitaire ----------
    private function singleRules(): array
    {
        return ['carrier' => 'required|uuid', 'service' => 'required|string|max:20', 'pickup_label' => 'required|string|max:255', 'pickup_commune' => 'required|string|max:80',
            'recipient_name' => 'required|string|max:120', 'recipient_phone' => 'required|string|max:30', 'destination_label' => 'required|string|max:255', 'destination_commune' => 'required|string|max:80',
            'template' => 'nullable|string|max:30', 'weight_g' => 'required|integer|min:1|max:100000', 'content' => 'nullable|string|max:160', 'declared_value_xof' => 'nullable|integer|min:0|max:1000000000',
            'cod_amount_xof' => 'nullable|integer|min:0|max:1000000000'];
    }

    private function checkSingle(Request $r, array $d): array
    {
        [$rel, $terms] = Merchant::relation(Merchant::id($r), $d['carrier']);
        $d['recipient_phone'] = MS::normalizePhone($d['recipient_phone']);
        [$e] = MS::validateLine(MS::clean($d), $rel->company_id, $terms);
        if (! Pricing::areaFor($rel->company_id, $d['pickup_commune'])) {
            $e['pickup_commune'] = 'Commune de collecte hors couverture.';
        }
        if ($e) {
            throw ValidationException::withMessages($e);
        }

        return [$rel, $terms, $d];
    }

    public function quoteSingle(Request $r)
    {
        [$rel, $terms, $d] = $this->checkSingle($r, $r->validate($this->singleRules()));
        $level = MS::service($rel->company_id, $d['service'], $terms);
        $q = Pricing::quote($rel->company_id, $level, ['origin_commune' => $d['pickup_commune'], 'destination_commune' => $d['destination_commune'], 'weight_g' => $d['weight_g'],
            'template_code' => $d['template'] ?? null, 'owner' => 'merchant:'.Merchant::id($r)]);
        $billing = null;
        $billingError = null;
        try {
            $billing = MS::assertBilling($terms, $rel->company_id, Merchant::id($r), (int) $q->total_xof);
        } catch (DomainError $e) {
            $billingError = ['code' => $e->errorCode, 'message' => $e->getMessage()];
        }
        $cod = (int) ($d['cod_amount_xof'] ?? 0);

        return response()->json(['data' => ['quote_id' => $q->public_id, 'breakdown' => $q->breakdown, 'total_xof' => (int) $q->total_xof, 'expires_at' => $q->expires_at, 'billing_mode' => $billing, 'billing_error' => $billingError,
            'cod' => $cod ? ['amount_xof' => $cod, 'fee_xof' => intdiv($cod * (int) $terms->cod_fee_bps, 10000), 'net_xof' => $cod - intdiv($cod * (int) $terms->cod_fee_bps, 10000)] : null]]);
    }

    public function createSingle(Request $r)
    {
        $d = $r->validate($this->singleRules() + ['quote_id' => 'required|uuid', 'slot_date' => 'nullable|date_format:Y-m-d', 'slot_start' => 'nullable|required_with:slot_date|date_format:H:i', 'draft' => 'nullable|uuid']);
        [$rel, $terms, $d] = $this->checkSingle($r, $d);
        $quote = Quote::where('public_id', $d['quote_id'])->firstOrFail();
        $s = MS::confirmSingle(Merchant::id($r), $rel, $terms, $quote, $d, $r->user());
        if (! empty($d['draft'])) {
            ShipmentDraft::where(['merchant_id' => Merchant::id($r), 'public_id' => $d['draft']])->delete();
        }
        Merchant::audit($r, 'shipment.created', 'shipment', $s->reference, after: ['price_xof' => $s->price_xof, 'cod_xof' => $s->cod_amount_xof]);

        return response()->json(['data' => $this->row($s)], 201);
    }

    // ---------- Brouillons B20 ----------
    public function drafts(Request $r)
    {
        return response()->json(['data' => ShipmentDraft::where('merchant_id', Merchant::id($r))->latest('id')->limit(20)->get()->map(fn ($x) => ['id' => $x->public_id, 'data' => $x->data, 'updated_at' => $x->updated_at])]);
    }

    public function saveDraft(Request $r, ?string $id = null)
    {
        $d = $r->validate(['data' => 'required|array']);
        $data = collect($d['data'])->only(array_keys($this->singleRules()))->map(fn ($v) => is_scalar($v) || $v === null ? (is_string($v) ? mb_substr($v, 0, 255) : $v) : null)->all();
        $x = $id ? ShipmentDraft::where(['merchant_id' => Merchant::id($r), 'public_id' => $id])->firstOrFail() : new ShipmentDraft(['merchant_id' => Merchant::id($r), 'user_id' => $r->user()->id]);
        $x->data = $data;
        $x->save();

        return response()->json(['data' => ['id' => $x->public_id, 'data' => $x->data]], $id ? 200 : 201);
    }

    public function deleteDraft(Request $r, string $id)
    {
        ShipmentDraft::where(['merchant_id' => Merchant::id($r), 'public_id' => $id])->firstOrFail()->delete();

        return response()->json(['ok' => true]);
    }
}
