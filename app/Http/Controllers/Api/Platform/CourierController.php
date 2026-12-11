<?php

namespace App\Http\Controllers\Api\Platform;

use App\Domain\Couriers;
use App\Http\Controllers\Controller;
use App\Models\CourierAffiliation;
use App\Models\CourierDecision;
use App\Models\CourierDocument;
use App\Models\CourierProfile;
use App\Models\User;
use App\Support\Platform;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** D43 — S15 fiche livreur : vérification des pièces, approbation, suspension (plateforme uniquement). */
class CourierController extends Controller
{
    public const VEHICLES = ['foot' => 'À pied', 'bike' => 'Vélo', 'moto' => 'Moto', 'car' => 'Voiture', 'van' => 'Camionnette'];

    public function show(Request $r, CourierProfile $courier)
    {
        $c = $courier->load(['user:id,name,email,phone,email_verified_at,created_at', 'company:id,public_id,trade_name,source']);
        $u = $r->user();
        $full = $u->hasPlatformPermission('couriers.verify');

        return response()->json(['data' => [
            'id' => $c->public_id, 'name' => $c->user?->name, 'email' => $full ? $c->user?->email : Platform::mask($c->user?->email), 'phone' => $full ? $c->user?->phone : Platform::mask($c->user?->phone),
            'email_verified' => (bool) $c->user?->email_verified_at, 'joined_at' => $c->created_at, 'approved_at' => $c->approved_at,
            'status' => $c->status, 'documents_status' => $c->documents_status, 'vehicle' => $c->vehicle, 'zone' => $c->zone,
            'company' => $c->independent ? null : $c->company?->trade_name, 'company_id' => $c->independent ? null : $c->company?->public_id,
            'marketplace' => (bool) $c->marketplace, 'marketplace_opt_in' => (bool) $c->marketplace_opt_in, 'available' => (bool) $c->available,
            'missions' => $c->missions_count, 'rating' => $c->rating_x100 ? round($c->rating_x100 / 100, 2) : null,
            'restricted' => (bool) $c->restricted_at, 'restriction_reason' => $c->restriction_reason, 'suspended_at' => $c->suspended_at, 'suspension_reason' => $c->suspension_reason,
            'vehicles' => self::VEHICLES, 'doc_types' => Couriers::DOC_TYPES, 'required_documents' => Couriers::requiredDocs($c->vehicle),
            'requirements' => collect(self::VEHICLES)->keys()->mapWithKeys(fn ($v) => [$v => Couriers::requiredDocs($v)]),
            'documents' => $full ? CourierDocument::where('courier_id', $c->id)->latest('id')->get()->map(fn ($x) => Couriers::docRow($x)) : [],
            'decisions' => CourierDecision::where('courier_id', $c->id)->latest('id')->limit(50)->get()->map(fn ($x) => ['decision' => $x->decision, 'reason' => $x->reason, 'actor' => User::whereKey($x->actor_id)->value('name'), 'at' => $x->created_at]),
            'invitations' => CourierAffiliation::where('courier_id', $c->id)->with('company:id,trade_name')->latest('id')->limit(10)->get()->map(fn ($a) => ['company' => $a->company?->trade_name, 'status' => $a->status, 'at' => $a->created_at, 'responded_at' => $a->responded_at]),
        ]]);
    }

    public function document(Request $r, CourierProfile $courier, string $doc)
    {
        $x = CourierDocument::where('courier_id', $courier->id)->where('public_id', $doc)->firstOrFail();
        Platform::audit($r->user(), 'courier.document_viewed', 'courier', $courier->public_id, after: ['document' => $x->public_id], companyId: $courier->company_id);

        return Storage::disk('local')->response($x->path, $x->original_name, ['Content-Type' => $x->mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function review(Request $r, CourierProfile $courier, string $doc)
    {
        $d = $r->validate(['decision' => 'required|in:approved,correction', 'note' => 'nullable|string|max:1000']);
        $x = CourierDocument::where('courier_id', $courier->id)->where('public_id', $doc)->firstOrFail();

        return response()->json(['data' => Couriers::docRow(Couriers::reviewDocument($courier, $x, $d['decision'], $d['note'] ?? null, $r->user()))]);
    }

    public function decide(Request $r, CourierProfile $courier)
    {
        $d = $r->validate(['decision' => 'required|in:approve,reject,hold', 'reason' => 'nullable|string|max:2000', 'vehicle' => 'nullable|in:'.implode(',', array_keys(self::VEHICLES)), 'zone' => 'nullable|string|max:80']);
        $c = Couriers::decide($courier, $d, $r->user());

        return response()->json(['data' => ['status' => $c->status, 'documents_status' => $c->documents_status]]);
    }

    public function suspend(Request $r, CourierProfile $courier)
    {
        $d = $r->validate(['action' => 'required|in:suspend,reactivate', 'reason' => 'required|string|min:10|max:2000']);
        $c = Couriers::suspend($courier, $d['action'], $d['reason'], $r->user());

        return response()->json(['data' => ['status' => $c->status]]);
    }
}
