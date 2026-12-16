<?php

namespace App\Http\Controllers\Api\Courier;

use App\Http\Controllers\Controller;
use App\Models\Claim;
use App\Models\ClaimEvent;
use App\Models\DeliveryRequest;
use App\Models\InboxNotification;
use App\Models\Refund;
use App\Models\SenderAddress;
use App\Models\SenderRecipient;
use App\Models\Shipment;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Support\DomainError;
use App\Support\Platform;
use App\Support\ShipmentChat;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/** Application Expéditeur, espace compte (C26–C29, C37–C38, C40–C42, C45, C47) : tout est limité au propriétaire dérivé du jeton. */
class SenderAccountController extends Controller
{
    private const PHONE = 'regex:/^\+225\s?\d{2}\s?\d{2}\s?\d{2}\s?\d{2}\s?\d{2}$/';

    private const PHONE_MSG = 'Format attendu : +225 suivi de 10 chiffres.';

    public const CLAIM_REASONS = ['damaged' => 'Colis endommagé', 'lost' => 'Colis perdu', 'late' => 'Retard', 'missing_item' => 'Article manquant', 'wrong_delivery' => 'Erreur de remise', 'other' => 'Autre'];

    private function owner(Request $r): array
    {
        return $r->attributes->get('sender_owner');
    }

    private static function phone(?string $p): ?string
    {
        return $p ? '+225'.preg_replace('/\D/', '', substr($p, 4)) : null;
    }

    private static function mask(?string $p): ?string
    {
        return $p ? substr($p, 0, 6).' •• •• '.substr($p, -2) : null;
    }

    // ---------- C26–C27 adresses ----------
    private function addr(SenderAddress $a): array
    {
        return ['id' => $a->public_id, 'label' => $a->label, 'commune' => $a->commune, 'address' => $a->address, 'landmark' => $a->landmark, 'contact_name' => $a->contact_name,
            'phone' => $a->phone, 'notes' => $a->notes, 'lat' => $a->lat !== null ? (float) $a->lat : null, 'lng' => $a->lng !== null ? (float) $a->lng : null, 'is_default' => $a->is_default];
    }

    public function addresses(Request $r)
    {
        [$t, $o] = $this->owner($r);

        return response()->json(['data' => SenderAddress::where(['owner_type' => $t, 'owner_id' => $o])->orderByDesc('is_default')->orderBy('label')->get()->map(fn ($a) => $this->addr($a))]);
    }

    public function saveAddress(Request $r, ?string $id = null)
    {
        [$t, $o] = $this->owner($r);
        $d = $r->validate(['label' => 'required|string|max:60', 'commune' => 'required|string|max:80', 'address' => 'required|string|max:255', 'landmark' => 'nullable|string|max:255',
            'contact_name' => 'nullable|string|max:120', 'phone' => ['nullable', self::PHONE], 'notes' => 'nullable|string|max:500',
            'lat' => 'nullable|numeric|between:4.2,10.8', 'lng' => 'nullable|numeric|between:-8.7,-2.4|required_with:lat', 'is_default' => 'boolean'],
            ['phone.regex' => self::PHONE_MSG, 'lat.between' => 'Position hors de Côte d\'Ivoire.', 'lng.between' => 'Position hors de Côte d\'Ivoire.']);
        $d['phone'] = self::phone($d['phone'] ?? null);
        $a = DB::transaction(function () use ($t, $o, $d, $id) {
            if ($id) {
                $a = SenderAddress::where(['owner_type' => $t, 'owner_id' => $o, 'public_id' => $id])->lockForUpdate()->firstOrFail();
                $a->update($d);
            } else {
                if (SenderAddress::where(['owner_type' => $t, 'owner_id' => $o])->count() >= 50) {
                    throw DomainError::rule('too_many', 'Maximum 50 adresses enregistrées.');
                }
                $a = SenderAddress::create($d + ['owner_type' => $t, 'owner_id' => $o]);
            }
            if ($a->is_default || ! SenderAddress::where(['owner_type' => $t, 'owner_id' => $o, 'is_default' => true])->exists()) {
                SenderAddress::where(['owner_type' => $t, 'owner_id' => $o])->where('id', '!=', $a->id)->update(['is_default' => false]);
                $a->update(['is_default' => true]);
            }

            return $a;
        });

        return response()->json(['data' => $this->addr($a->refresh())], $id ? 200 : 201);
    }

    public function deleteAddress(Request $r, string $id)
    {
        [$t, $o] = $this->owner($r);
        $a = SenderAddress::where(['owner_type' => $t, 'owner_id' => $o, 'public_id' => $id])->firstOrFail();
        $a->delete(); // les demandes gardent leur copie de l'adresse
        if ($a->is_default && ($n = SenderAddress::where(['owner_type' => $t, 'owner_id' => $o])->orderBy('id')->first())) {
            $n->update(['is_default' => true]);
        }

        return response()->json(['ok' => true]);
    }

    // ---------- C28–C29 destinataires ----------
    private function rcp(SenderRecipient $x): array
    {
        return ['id' => $x->public_id, 'first_name' => $x->first_name, 'last_name' => $x->last_name, 'name' => trim($x->first_name.' '.$x->last_name), 'phone' => $x->phone,
            'phone_masked' => self::mask($x->phone), 'commune' => $x->commune, 'address' => $x->address, 'landmark' => $x->landmark, 'notes' => $x->notes,
            'lat' => $x->lat !== null ? (float) $x->lat : null, 'lng' => $x->lng !== null ? (float) $x->lng : null];
    }

    public function recipients(Request $r)
    {
        [$t, $o] = $this->owner($r);
        $q = trim((string) $r->query('q'));

        return response()->json(['data' => SenderRecipient::where(['owner_type' => $t, 'owner_id' => $o])
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('first_name', 'like', "%$q%")->orWhere('last_name', 'like', "%$q%")->orWhere('phone', 'like', '%'.preg_replace('/\D/', '', $q).'%')))
            ->orderBy('first_name')->limit(200)->get()->map(fn ($x) => $this->rcp($x))]);
    }

    public function saveRecipient(Request $r, ?string $id = null)
    {
        [$t, $o] = $this->owner($r);
        $d = $r->validate(['first_name' => 'required|string|max:80', 'last_name' => 'nullable|string|max:80', 'phone' => ['required', self::PHONE], 'commune' => 'nullable|string|max:80',
            'address' => 'nullable|string|max:255', 'landmark' => 'nullable|string|max:255', 'notes' => 'nullable|string|max:500',
            'lat' => 'nullable|numeric|between:4.2,10.8', 'lng' => 'nullable|numeric|between:-8.7,-2.4|required_with:lat'], ['phone.regex' => self::PHONE_MSG, 'lat.between' => 'Position hors de Côte d\'Ivoire.', 'lng.between' => 'Position hors de Côte d\'Ivoire.']);
        $d['phone'] = self::phone($d['phone']);
        if ($id) {
            $x = SenderRecipient::where(['owner_type' => $t, 'owner_id' => $o, 'public_id' => $id])->firstOrFail();
            $x->update($d);
        } else {
            if (SenderRecipient::where(['owner_type' => $t, 'owner_id' => $o])->count() >= 200) {
                throw DomainError::rule('too_many', 'Maximum 200 destinataires enregistrés.');
            }
            $x = SenderRecipient::create($d + ['owner_type' => $t, 'owner_id' => $o]);
        }

        return response()->json(['data' => $this->rcp($x)], $id ? 200 : 201);
    }

    public function deleteRecipient(Request $r, string $id)
    {
        [$t, $o] = $this->owner($r);
        SenderRecipient::where(['owner_type' => $t, 'owner_id' => $o, 'public_id' => $id])->firstOrFail()->delete();

        return response()->json(['ok' => true]);
    }

    // ---------- C37–C38 réclamations ----------
    private function claimRow(Claim $c, bool $full = false): array
    {
        $s = $c->shipment;
        $row = ['id' => $c->public_id, 'reference' => $c->reference, 'status' => $c->status, 'reason' => $c->reason, 'reason_label' => self::CLAIM_REASONS[$c->reason] ?? $c->reason,
            'amount_requested_xof' => (int) $c->amount_requested_xof, 'amount_approved_xof' => $c->amount_approved_xof, 'shipment_reference' => $s?->reference,
            'request_id' => DeliveryRequest::where('shipment_id', $c->shipment_id)->value('public_id'), 'created_at' => $c->created_at];
        if ($full) {
            $refunds = Refund::where('claim_id', $c->id)->get(['reference', 'amount_xof', 'status']);
            $row += ['description' => $c->description, 'decision_reason' => $c->decision_reason, 'decided_at' => $c->decided_at,
                'attachments' => collect($c->attachments ?? [])->map(fn ($a, $i) => ['index' => $i, 'name' => $a['name'] ?? 'pièce']),
                'refunds' => $refunds, 'paid' => $refunds->where('status', 'paid')->isNotEmpty(),
                'events' => ClaimEvent::where(['claim_id' => $c->id, 'visible_to_owner' => true])->orderBy('id')->get()->map(fn ($e) => ['type' => $e->type, 'body' => $e->body, 'at' => $e->created_at]),
                'can_add' => in_array($c->status, ['open', 'awaiting_info'], true)];
        }

        return $row;
    }

    private function claimQuery(Request $r)
    {
        [$t, $o] = $this->owner($r);

        return Claim::where(['owner_type' => $t, 'owner_id' => $o])->with('shipment:id,reference');
    }

    public function claims(Request $r)
    {
        return response()->json(['data' => $this->claimQuery($r)->latest('id')->limit(100)->get()->map(fn ($c) => $this->claimRow($c)), 'reasons' => self::CLAIM_REASONS]);
    }

    public function claim(Request $r, string $id)
    {
        return response()->json(['data' => $this->claimRow($this->claimQuery($r)->where('public_id', $id)->firstOrFail(), true)]);
    }

    private function files(Request $r, string $dir): array
    {
        $out = [];
        foreach ($r->file('files', []) as $f) {
            $out[] = ['name' => mb_substr($f->getClientOriginalName(), 0, 150), 'path' => $f->storeAs($dir, Str::uuid().'.'.$f->extension(), 'local'), 'mime' => $f->getMimeType()];
        }

        return $out;
    }

    public function openClaim(Request $r)
    {
        $d = $r->validate(['request' => 'required|uuid', 'reason' => 'required|in:'.implode(',', array_keys(self::CLAIM_REASONS)), 'description' => 'required|string|min:10|max:4000',
            'amount_requested_xof' => 'required|integer|min:0|max:100000000', 'files' => 'array|max:5', 'files.*' => 'file|max:8192|mimes:jpg,jpeg,png,pdf']);
        [$t, $o] = $this->owner($r);
        $req = DeliveryRequest::where(['public_id' => $d['request'], 'owner_type' => $t, 'owner_id' => $o])->with('shipment')->firstOrFail();
        $s = $req->shipment;
        if (! $s || in_array($s->status, ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP', 'CANCELLED'], true)) {
            throw DomainError::rule('not_eligible', 'Réclamation possible une fois le colis collecté.');
        }
        $c = DB::transaction(function () use ($r, $d, $s, $t, $o) {
            if (Claim::where('shipment_id', $s->id)->lockForUpdate()->exists()) {
                throw DomainError::conflict('claim_exists', 'Une réclamation existe déjà pour ce colis.');
            }
            $c = Claim::create(['reference' => Platform::reference('REC', 'claims'), 'company_id' => $s->company_id, 'shipment_id' => $s->id, 'owner_type' => $t, 'owner_id' => $o,
                'reason' => $d['reason'], 'description' => $d['description'], 'amount_requested_xof' => $d['amount_requested_xof'], 'status' => 'open', 'due_at' => now()->addDays(7)]);
            $c->update(['attachments' => $this->files($r, 'private/claims/'.$c->public_id) ?: null]);
            ClaimEvent::create(['claim_id' => $c->id, 'type' => 'opened', 'body' => null, 'visible_to_owner' => true, 'actor_id' => $r->user()->id]);

            return $c;
        });
        Tenant::notify($s->company_id, 'claims.read', 'claim', 'Nouvelle réclamation '.$c->reference.' — colis '.$s->reference, '/pro/reclamations/'.$c->public_id, 'clm:'.$c->id);
        Platform::emit('claim.opened', 'claim', $c->public_id, $s->company_id);
        Platform::audit($r->user(), 'claim.opened', 'claim', $c->reference, companyId: $s->company_id, role: '—');

        return response()->json(['data' => $this->claimRow($c->load('shipment'), true)], 201);
    }

    public function addClaimInfo(Request $r, string $id)
    {
        $d = $r->validate(['body' => 'nullable|string|max:4000', 'files' => 'array|max:5', 'files.*' => 'file|max:8192|mimes:jpg,jpeg,png,pdf']);
        $c = $this->claimQuery($r)->where('public_id', $id)->firstOrFail();
        if (! in_array($c->status, ['open', 'awaiting_info'], true)) {
            throw DomainError::conflict('claim_closed', 'Réclamation déjà décidée : contactez l\'assistance.');
        }
        if (empty($d['body']) && ! $r->hasFile('files')) {
            throw ValidationException::withMessages(['body' => 'Ajoutez un message ou un justificatif.']);
        }
        $new = $this->files($r, 'private/claims/'.$c->public_id);
        $c->update(['attachments' => array_merge($c->attachments ?? [], $new) ?: null, 'status' => 'open']);
        ClaimEvent::create(['claim_id' => $c->id, 'type' => 'owner_info', 'body' => trim(($d['body'] ?? '').($new ? "\n".count($new).' pièce(s) ajoutée(s)' : '')), 'visible_to_owner' => true, 'actor_id' => $r->user()->id]);
        Tenant::notify($c->company_id, 'claims.read', 'claim', 'Complément reçu — réclamation '.$c->reference, '/pro/reclamations/'.$c->public_id, 'clm:'.$c->id.':'.now()->timestamp);

        return response()->json(['data' => $this->claimRow($c->refresh()->load('shipment'), true)]);
    }

    // ---------- C46–C47 assistance ----------
    private function ticketQuery(Request $r)
    {
        return Ticket::where(['requester_user_id' => $r->user()->id, 'requester_role' => 'customer']);
    }

    public function tickets(Request $r)
    {
        return response()->json(['data' => $this->ticketQuery($r)->latest('id')->limit(100)->get()->map(fn ($t) => ['id' => $t->public_id, 'reference' => $t->reference, 'subject' => $t->subject,
            'status' => $t->status, 'last_reply_at' => $t->last_reply_at ?? $t->created_at, 'unread' => $t->last_reply_at && (! $t->requester_read_at || $t->requester_read_at->lt($t->last_reply_at))])]);
    }

    public function ticket(Request $r, string $id)
    {
        $t = $this->ticketQuery($r)->where('public_id', $id)->firstOrFail();
        $t->update(['requester_read_at' => now()]);
        $agentIds = TicketMessage::where('ticket_id', $t->id)->where('author_side', 'agent')->pluck('author_id');

        return response()->json(['data' => ['id' => $t->public_id, 'reference' => $t->reference, 'subject' => $t->subject, 'status' => $t->status, 'assigned' => (bool) $t->assignee_id,
            'shipment' => $t->shipment_id ? Shipment::whereKey($t->shipment_id)->value('reference') : null,
            // index de pièce = position du message × 10 + rang de la pièce (3 pièces maximum par message)
            'messages' => TicketMessage::where(['ticket_id' => $t->id, 'internal' => false])->orderBy('id')->get()->values()->map(fn ($m, $pos) => ['side' => $m->author_side, 'body' => $m->body,
                'attachments' => collect($m->attachments ?? [])->map(fn ($a, $i) => ['index' => $pos * 10 + $i, 'name' => $a['name']]), 'at' => $m->created_at]),
            'agents_replied' => $agentIds->isNotEmpty()]]);
    }

    public function openTicket(Request $r)
    {
        $d = $r->validate(['subject' => 'required|string|min:3|max:160', 'body' => 'required|string|max:8000', 'request' => 'nullable|uuid', 'files' => 'array|max:3', 'files.*' => 'file|max:5120|mimes:pdf,jpg,jpeg,png']);
        [$ot, $oo] = $this->owner($r);
        $s = ! empty($d['request']) ? DeliveryRequest::where(['public_id' => $d['request'], 'owner_type' => $ot, 'owner_id' => $oo])->firstOrFail()->shipment : null;
        $key = $r->header('Idempotency-Key');
        if ($key && ($m = TicketMessage::where('idempotency_key', 'c:'.$r->user()->id.':'.$key)->first())) {
            $t = Ticket::find($m->ticket_id);

            return response()->json(['data' => ['id' => $t->public_id, 'reference' => $t->reference]], 201);
        }
        // Assistance de la plateforme (S08) ; l'entreprise du livreur est associée quand un colis est cité.
        $t = DB::transaction(function () use ($r, $d, $s, $key) {
            $t = Ticket::create(['reference' => Platform::reference('TCK', 'tickets'), 'subject' => $d['subject'], 'requester_role' => 'customer', 'requester_label' => $r->user()->name,
                'requester_user_id' => $r->user()->id, 'company_id' => $s?->company_id, 'shipment_id' => $s?->id, 'priority' => 'normal', 'status' => 'open', 'requester_read_at' => now(), 'last_reply_at' => now()]);
            TicketMessage::create(['ticket_id' => $t->id, 'author_id' => $r->user()->id, 'author_side' => 'requester', 'body' => $d['body'],
                'attachments' => $this->files($r, 'private/tickets/'.$t->public_id) ?: null, 'idempotency_key' => $key ? 'c:'.$r->user()->id.':'.$key : null]);

            return $t;
        });
        $s && Tenant::notify($s->company_id, 'tickets.reply', 'ticket', 'Nouveau ticket '.$t->reference.' : '.$t->subject, '/pro/assistance/'.$t->public_id, 'tck:'.$t->id);
        Platform::emit('ticket.message', 'ticket', $t->public_id, $s?->company_id);

        return response()->json(['data' => ['id' => $t->public_id, 'reference' => $t->reference]], 201);
    }

    public function replyTicket(Request $r, string $id)
    {
        $d = $r->validate(['body' => 'required|string|max:8000', 'files' => 'array|max:3', 'files.*' => 'file|max:5120|mimes:pdf,jpg,jpeg,png']);
        $t = $this->ticketQuery($r)->where('public_id', $id)->firstOrFail();
        $key = $r->header('Idempotency-Key');
        if (! ($key && TicketMessage::where('idempotency_key', 'c:'.$r->user()->id.':'.$key)->exists())) {
            TicketMessage::create(['ticket_id' => $t->id, 'author_id' => $r->user()->id, 'author_side' => 'requester', 'body' => $d['body'],
                'attachments' => $this->files($r, 'private/tickets/'.$t->public_id) ?: null, 'idempotency_key' => $key ? 'c:'.$r->user()->id.':'.$key : null]);
            $t->update(['status' => 'open', 'resolved_at' => null, 'requester_read_at' => now(), 'last_reply_at' => now()]);
            $t->company_id && Tenant::notify($t->company_id, 'tickets.reply', 'ticket', 'Réponse client — '.$t->reference, '/pro/assistance/'.$t->public_id, 'tck:'.$t->id.':'.now()->timestamp);
            Platform::emit('ticket.message', 'ticket', $t->public_id, $t->company_id);
        }

        return $this->ticket($r, $id);
    }

    public function closeTicket(Request $r, string $id)
    {
        $t = $this->ticketQuery($r)->where('public_id', $id)->firstOrFail();
        if ($t->status !== 'resolved') {
            TicketMessage::create(['ticket_id' => $t->id, 'author_side' => 'system', 'body' => 'Discussion terminée par le client.']);
            $t->update(['status' => 'resolved', 'resolved_at' => now()]);
        }

        return $this->ticket($r, $id);
    }

    public function attachment(Request $r, string $kind, string $id, int $index)
    {
        if ($kind === 'claim') {
            $a = ($this->claimQuery($r)->where('public_id', $id)->firstOrFail()->attachments ?? [])[$index] ?? abort(404);
        } else {
            $t = $this->ticketQuery($r)->where('public_id', $id)->firstOrFail();
            [$mi, $ai] = [intdiv($index, 10), $index % 10];
            $m = TicketMessage::where(['ticket_id' => $t->id, 'internal' => false])->orderBy('id')->skip($mi)->first();
            $a = ($m?->attachments ?? [])[$ai] ?? abort(404);
        }

        return Storage::disk('local')->download($a['path'], $a['name'], ['Cache-Control' => 'private, no-store']);
    }

    // ---------- C40 notifications ----------
    private function notifQuery(Request $r)
    {
        return InboxNotification::where('user_id', $r->user()->id)->where(fn ($w) => $w->where('link', 'like', 's:%')
            ->orWhere(fn ($x) => $x->whereNull('link')->whereIn('type', ['request', 'shipment', 'incident', 'claim', 'ticket'])));
    }

    public function notifications(Request $r)
    {
        $groups = ['deliveries' => ['request', 'shipment', 'incident', 'message'], 'payments' => ['payment'], 'promotions' => ['promotion']];
        $q = $this->notifQuery($r)->when($groups[$r->query('filter')] ?? null, fn ($w, $types) => $w->whereIn('type', $types));
        $rows = $q->latest('id')->paginate(30);

        return response()->json(['unread' => $this->notifQuery($r)->whereNull('read_at')->count(),
            'data' => collect($rows->items())->map(fn ($n) => ['id' => $n->id, 'type' => $n->type, 'title' => $n->title, 'body' => $n->body,
                'link' => $n->link ? substr($n->link, 2) : null, 'read_at' => $n->read_at, 'created_at' => $n->created_at]),
            'meta' => ['page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total()]]);
    }

    public function readNotifications(Request $r)
    {
        $d = $r->validate(['id' => 'nullable|integer']);
        $this->notifQuery($r)->whereNull('read_at')->when($d['id'] ?? null, fn ($q, $id) => $q->whereKey($id))->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function deleteNotification(Request $r, int $id)
    {
        $this->notifQuery($r)->whereKey($id)->firstOrFail()->delete();

        return response()->json(['ok' => true]);
    }

    // ---------- C41–C42, C45 compte ----------
    public function profile(Request $r)
    {
        $u = $r->user();

        return response()->json(['data' => ['first_name' => $u->first_name, 'last_name' => $u->last_name, 'name' => $u->name, 'email' => $u->email, 'phone' => $u->phone, 'city' => $u->city, 'cities' => \App\Http\Controllers\Api\CityController::cities(),
            'phone_masked' => self::mask($u->phone), 'email_verified' => (bool) $u->email_verified_at,
            'preferences' => ['email_updates' => (bool) (($u->preferences ?? [])['email_updates'] ?? true)],
            'counts' => ['addresses' => SenderAddress::where(['owner_type' => $this->owner($r)[0], 'owner_id' => $this->owner($r)[1]])->count(),
                'recipients' => SenderRecipient::where(['owner_type' => $this->owner($r)[0], 'owner_id' => $this->owner($r)[1]])->count()]]]);
    }

    public function updateProfile(Request $r)
    {
        $u = $r->user();
        $d = $r->validate(['first_name' => 'required|string|max:80', 'last_name' => 'required|string|max:80', 'phone' => ['required', self::PHONE], 'current_password' => 'nullable|string'], ['phone.regex' => self::PHONE_MSG]);
        $phone = self::phone($d['phone']);
        if ($phone !== $u->phone) {
            // Vérification par SMS non disponible (BLOQUÉ) : changement du numéro confirmé par le mot de passe.
            if (empty($d['current_password']) || ! Hash::check($d['current_password'], $u->password)) {
                throw ValidationException::withMessages(['current_password' => 'Confirmez le changement de numéro avec votre mot de passe.']);
            }
        }
        $u->update(['first_name' => $d['first_name'], 'last_name' => $d['last_name'], 'name' => trim($d['first_name'].' '.$d['last_name']), 'phone' => $phone]);
        Platform::audit($u, 'profile.updated', 'user', (string) $u->id, role: '—');

        return $this->profile($r);
    }

    public function updatePreferences(Request $r)
    {
        $d = $r->validate(['email_updates' => 'required|boolean']);
        $u = $r->user();
        $u->update(['preferences' => array_merge($u->preferences ?? [], ['email_updates' => $d['email_updates']])]);

        return $this->profile($r);
    }

    public function changePassword(Request $r)
    {
        $u = $r->user();
        $d = $r->validate(['current_password' => 'required|string', 'password' => ['required', 'confirmed', Password::min(10)->letters()->numbers()]]);
        if (! Hash::check($d['current_password'], $u->password)) {
            throw ValidationException::withMessages(['current_password' => 'Mot de passe actuel incorrect.']);
        }
        $u->update(['password' => Hash::make($d['password'])]);
        $u->tokens()->where('id', '!=', $u->currentAccessToken()->id)->delete(); // autres appareils déconnectés
        Platform::audit($u, 'password.changed', 'user', (string) $u->id, role: '—');

        return response()->json(['ok' => true]);
    }

    /** Demande de suppression : traitée par l'assistance (obligations de conservation des livraisons et paiements). */
    public function deleteAccount(Request $r)
    {
        $u = $r->user();
        $d = $r->validate(['current_password' => 'required|string', 'reason' => 'nullable|string|max:1000']);
        if (! Hash::check($d['current_password'], $u->password)) {
            throw ValidationException::withMessages(['current_password' => 'Mot de passe incorrect.']);
        }
        [$t, $o] = $this->owner($r);
        $active = DeliveryRequest::where(['owner_type' => $t, 'owner_id' => $o])->where(fn ($w) => $w->where('status', 'searching')
            ->orWhereHas('shipment', fn ($x) => $x->whereIn('status', ShipmentChat::OPEN)))->exists();
        if ($active) {
            throw DomainError::rule('active_deliveries', 'Des livraisons sont en cours : attendez leur fin ou annulez-les avant de demander la suppression.');
        }
        $existing = $this->ticketQuery($r)->where('subject', 'Demande de suppression de compte')->where('status', '!=', 'resolved')->first();
        $tk = $existing ?? DB::transaction(function () use ($u, $d) {
            $tk = Ticket::create(['reference' => Platform::reference('TCK', 'tickets'), 'subject' => 'Demande de suppression de compte', 'requester_role' => 'customer', 'requester_label' => $u->name,
                'requester_user_id' => $u->id, 'priority' => 'normal', 'status' => 'open', 'requester_read_at' => now(), 'last_reply_at' => now()]);
            TicketMessage::create(['ticket_id' => $tk->id, 'author_id' => $u->id, 'author_side' => 'requester',
                'body' => "Je demande la suppression de mon compte et de mes données personnelles.\n".($d['reason'] ?? '')]);

            return $tk;
        });
        Platform::audit($u, 'account.deletion_requested', 'user', (string) $u->id, role: '—');

        return response()->json(['data' => ['ticket' => $tk->reference]]);
    }
}
