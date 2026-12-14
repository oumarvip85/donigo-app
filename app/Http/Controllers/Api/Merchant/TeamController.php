<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Api\Tenant\TeamController as TenantTeam;
use App\Http\Controllers\Controller;
use App\Models\DeliveryCompany;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\MerchantRelation;
use App\Models\Role;
use App\Models\Shipment;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Merchant;
use App\Support\Platform;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** B12 équipe (rôles système propriétaire / employé expédition / comptable) et B24 assistance. */
class TeamController extends Controller
{
    public function team(Request $r)
    {
        $mid = Merchant::id($r);
        $members = Membership::where(['scope' => 'merchant', 'scope_id' => $mid])->whereIn('status', ['active', 'revoked'])->with(['user:id,public_id,name,email', 'role:id,key,name'])->orderBy('status')->get();

        return response()->json([
            'members' => $members->map(fn ($m) => ['id' => $m->user->public_id, 'name' => $m->user->name, 'email' => Platform::mask($m->user->email), 'role' => $m->role?->name, 'role_key' => $m->role?->key,
                'status' => $m->status, 'me' => $m->user_id === $r->user()->id]),
            'invitations' => Invitation::where(['scope' => 'merchant', 'scope_id' => $mid])->whereNull('accepted_at')->whereNull('revoked_at')->with('role:id,name')->latest('id')->get()
                ->map(fn ($i) => ['id' => $i->public_id, 'email' => Platform::mask($i->email), 'role' => $i->role?->name, 'expires_at' => $i->expires_at, 'expired' => $i->expires_at->isPast()]),
            'roles' => Role::where(['scope' => 'merchant', 'scope_id' => $mid])->orderByDesc('rank')->get(['key', 'name']),
        ]);
    }

    public function invite(Request $r)
    {
        $d = $r->validate(['email' => 'required|email|max:190', 'name' => 'nullable|string|max:120', 'role' => 'required|in:merchant_owner,merchant_shipper,merchant_accountant']);
        $mid = Merchant::id($r);
        $email = mb_strtolower($d['email']);
        $u = User::where('email', $email)->first();
        if ($u && Membership::where(['user_id' => $u->id, 'scope' => 'merchant', 'scope_id' => $mid, 'status' => 'active'])->exists()) {
            throw DomainError::conflict('already_member', 'Cette personne est déjà membre.');
        }
        $role = Role::where(['scope' => 'merchant', 'scope_id' => $mid, 'key' => $d['role']])->firstOrFail();
        $token = Str::random(48);
        Invitation::where(['scope' => 'merchant', 'scope_id' => $mid, 'email' => $email])->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $inv = Invitation::create(['email' => $email, 'name' => $d['name'] ?? null, 'scope' => 'merchant', 'scope_id' => $mid, 'role_id' => $role->id, 'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addHours(config('donigo.invitation_ttl_hours')), 'invited_by' => $r->user()->id]);
        $link = url('/invitation/'.$token);
        $mailed = TenantTeam::sendInvite($email, Merchant::org($r)->name, $link, 'professionnel');
        Merchant::audit($r, 'team.invited', 'invitation', $inv->public_id, after: ['role' => $role->key, 'mailed' => $mailed]);

        return response()->json(['data' => ['mailed' => $mailed, 'link' => $link, 'expires_at' => $inv->expires_at]], 201);
    }

    public function revokeInvitation(Request $r, string $id)
    {
        $i = Invitation::where(['scope' => 'merchant', 'scope_id' => Merchant::id($r), 'public_id' => $id])->whereNull('accepted_at')->firstOrFail();
        $i->update(['revoked_at' => now()]);
        Merchant::audit($r, 'team.invitation_revoked', 'invitation', $i->public_id);

        return response()->json(['ok' => true]);
    }

    private function membership(Request $r, string $userId): Membership
    {
        $u = User::where('public_id', $userId)->firstOrFail();

        return Membership::where(['user_id' => $u->id, 'scope' => 'merchant', 'scope_id' => Merchant::id($r)])->with('role')->firstOrFail();
    }

    private function guardLastOwner(int $mid, Membership $m): void
    {
        if ($m->role?->key === 'merchant_owner' && Membership::where(['scope' => 'merchant', 'scope_id' => $mid, 'status' => 'active'])->whereHas('role', fn ($q) => $q->where('key', 'merchant_owner'))->count() <= 1) {
            throw DomainError::conflict('last_owner', 'L\'organisation doit conserver au moins un propriétaire.');
        }
    }

    public function updateMember(Request $r, string $id)
    {
        $d = $r->validate(['role' => 'required|in:merchant_owner,merchant_shipper,merchant_accountant']);
        $mid = Merchant::id($r);
        DB::transaction(function () use ($r, $id, $d, $mid) {
            $m = $this->membership($r, $id);
            if ($m->status !== 'active') {
                throw DomainError::conflict('member_inactive', 'Membre révoqué.');
            }
            if ($m->role?->key !== $d['role']) {
                $this->guardLastOwner($mid, $m);
            }
            $before = $m->role?->key;
            $m->update(['role_id' => Role::where(['scope' => 'merchant', 'scope_id' => $mid, 'key' => $d['role']])->value('id')]);
            Merchant::audit($r, 'team.role_changed', 'user', $id, ['role' => $before], ['role' => $d['role']]);
        });

        return $this->team($r);
    }

    public function revokeMember(Request $r, string $id)
    {
        $mid = Merchant::id($r);
        DB::transaction(function () use ($r, $id, $mid) {
            $m = $this->membership($r, $id);
            if ($m->user_id === $r->user()->id) {
                throw DomainError::conflict('self_revoke', 'Vous ne pouvez pas révoquer votre propre accès.');
            }
            $this->guardLastOwner($mid, $m);
            $m->update(['status' => 'revoked', 'revoked_at' => now()]);
            $m->user->tokens()->where('abilities', 'like', '%merchant:'.$mid.'"%')->delete();
            Merchant::audit($r, 'team.revoked', 'user', $id);
        });

        return $this->team($r);
    }

    // ---------- B24 assistance ----------
    private function tickets(Request $r)
    {
        return Ticket::where('merchant_id', Merchant::id($r));
    }

    public function supportIndex(Request $r)
    {
        $p = $this->tickets($r)->when($r->query('status'), fn ($q, $s) => $q->where('status', $s))->latest('updated_at')->paginate(Platform::perPage($r));

        return response()->json(['data' => collect($p->items())->map(fn ($t) => ['id' => $t->public_id, 'reference' => $t->reference, 'subject' => $t->subject, 'category' => $t->category, 'status' => $t->status,
            'unread' => $t->last_reply_at && (! $t->requester_read_at || $t->requester_read_at->lt($t->last_reply_at)), 'updated_at' => $t->updated_at]),
            'meta' => ['page' => $p->currentPage(), 'last_page' => $p->lastPage(), 'total' => $p->total()],
            'faq' => [
                ['q' => 'Quand mon colis sera-t-il collecté ?', 'a' => 'Au créneau choisi lors de la confirmation du lot ou de l\'envoi. Le suivi indique l\'heure réelle de collecte.'],
                ['q' => 'Comment obtenir mes fonds encaissés ?', 'a' => 'Les montants deviennent disponibles après rapprochement par le transporteur. Demandez ensuite un reversement depuis « Fonds et reversements ».'],
                ['q' => 'Comment régler une facture ?', 'a' => 'Selon les modalités de votre contrat. Aucun moyen de paiement en ligne n\'est configuré : le transporteur enregistre votre règlement et le reçu apparaît dans la facture.'],
                ['q' => 'Un colis est en échec de livraison', 'a' => 'Ouvrez le colis puis « Contacter le support ». Le transporteur peut programmer une relivraison ou un retour.'],
            ]]);
    }

    public function supportCreate(Request $r)
    {
        $d = $r->validate(['category' => 'required|in:shipment,billing,cod,account,other', 'carrier' => 'nullable|uuid', 'shipment' => 'nullable|uuid', 'subject' => 'required|string|max:160',
            'body' => 'required|string|max:8000', 'files' => 'array|max:3', 'files.*' => 'file|max:5120|mimes:pdf,jpg,jpeg,png']);
        $mid = Merchant::id($r);
        $s = ! empty($d['shipment']) ? Shipment::where(['owner_type' => 'merchant', 'owner_id' => $mid, 'public_id' => $d['shipment']])->firstOrFail() : null;
        $cid = $s?->company_id ?? (! empty($d['carrier']) ? MerchantRelation::where('merchant_id', $mid)->whereHas('company', fn ($q) => $q->where('public_id', $d['carrier']))->value('company_id') : null);
        if (! $cid) {
            throw ValidationException::withMessages(['carrier' => 'Choisissez le transporteur concerné ou un colis.']);
        }
        $t = DB::transaction(function () use ($r, $d, $mid, $s, $cid) {
            $t = Ticket::create(['reference' => Platform::reference('TCK', 'tickets'), 'subject' => $d['subject'], 'requester_role' => 'merchant', 'requester_label' => Merchant::org($r)->name.' — '.$r->user()->name,
                'requester_user_id' => $r->user()->id, 'company_id' => $cid, 'shipment_id' => $s?->id, 'merchant_id' => $mid, 'category' => $d['category'], 'priority' => 'normal', 'status' => 'open',
                'requester_read_at' => now()]);
            TicketMessage::create(['ticket_id' => $t->id, 'author_id' => $r->user()->id, 'author_side' => 'requester', 'body' => $d['body'], 'attachments' => $this->files($r, $t) ?: null, 'idempotency_key' => $r->header('Idempotency-Key')]);

            return $t;
        });
        Tenant::notify($cid, 'tickets.reply', 'ticket', 'Nouveau ticket '.$t->reference.' : '.$t->subject, '/pro/assistance/'.$t->public_id, 'tck:'.$t->id);
        Platform::emit('ticket.message', 'ticket', $t->public_id, $cid);
        Merchant::audit($r, 'ticket.created', 'ticket', $t->reference, companyId: $cid);

        return response()->json(['data' => ['id' => $t->public_id, 'reference' => $t->reference]], 201);
    }

    private function files(Request $r, Ticket $t): array
    {
        $atts = [];
        foreach ($r->file('files', []) as $f) {
            $atts[] = ['name' => mb_substr($f->getClientOriginalName(), 0, 150), 'path' => $f->storeAs('private/tickets/'.$t->public_id, Str::uuid().'.'.$f->extension(), 'local'), 'mime' => $f->getMimeType()];
        }

        return $atts;
    }

    public function supportShow(Request $r, string $id)
    {
        $t = $this->tickets($r)->where('public_id', $id)->firstOrFail();
        $t->update(['requester_read_at' => now()]);
        $msgs = TicketMessage::where(['ticket_id' => $t->id, 'internal' => false])->orderBy('id')->get();
        $s = $t->shipment_id ? Shipment::find($t->shipment_id) : null;

        return response()->json(['data' => ['id' => $t->public_id, 'reference' => $t->reference, 'subject' => $t->subject, 'category' => $t->category, 'status' => $t->status,
            'carrier' => DeliveryCompany::whereKey($t->company_id)->value('trade_name'), 'shipment' => $s ? ['id' => $s->public_id, 'reference' => $s->reference] : null,
            'messages' => $msgs->map(fn ($m) => ['id' => $m->id, 'side' => $m->author_side === 'requester' ? 'me' : ($m->author_side === 'system' ? 'system' : 'support'), 'body' => $m->body,
                'author' => $m->author_side === 'requester' ? (User::whereKey($m->author_id)->value('name') ?? 'Vous') : ($m->author_side === 'system' ? 'Système' : 'Support transporteur'),
                'attachments' => collect($m->attachments ?? [])->map(fn ($a, $i) => ['index' => $i, 'name' => $a['name']]), 'at' => $m->created_at])]]);
    }

    public function supportReply(Request $r, string $id)
    {
        $d = $r->validate(['body' => 'required|string|max:8000', 'files' => 'array|max:3', 'files.*' => 'file|max:5120|mimes:pdf,jpg,jpeg,png']);
        $t = $this->tickets($r)->where('public_id', $id)->firstOrFail();
        if ($t->status === 'resolved') {
            throw DomainError::conflict('closed', 'Ticket fermé : ouvrez un nouveau ticket.');
        }
        TicketMessage::create(['ticket_id' => $t->id, 'author_id' => $r->user()->id, 'author_side' => 'requester', 'body' => $d['body'], 'attachments' => $this->files($r, $t) ?: null, 'idempotency_key' => $r->header('Idempotency-Key')]);
        $t->update(['status' => 'open', 'last_reply_at' => now(), 'requester_read_at' => now()]);
        Tenant::notify($t->company_id, 'tickets.reply', 'ticket', 'Réponse commerçant sur '.$t->reference, '/pro/assistance/'.$t->public_id, 'tck-r:'.$t->id.':'.now()->timestamp);
        Platform::emit('ticket.message', 'ticket', $t->public_id, $t->company_id);

        return $this->supportShow($r, $id);
    }

    public function supportClose(Request $r, string $id)
    {
        $r->validate(['confirm' => 'accepted']);
        $t = $this->tickets($r)->where('public_id', $id)->firstOrFail();
        if ($t->status !== 'resolved') {
            TicketMessage::create(['ticket_id' => $t->id, 'author_side' => 'system', 'body' => 'Ticket fermé par le commerçant.']);
            $t->update(['status' => 'resolved', 'resolved_at' => now()]);
            Merchant::audit($r, 'ticket.closed', 'ticket', $t->reference, companyId: $t->company_id);
        }

        return $this->supportShow($r, $id);
    }

    public function supportAttachment(Request $r, string $id, int $message, int $index)
    {
        $t = $this->tickets($r)->where('public_id', $id)->firstOrFail();
        $m = TicketMessage::where(['ticket_id' => $t->id, 'internal' => false])->whereKey($message)->firstOrFail();
        $a = ($m->attachments ?? [])[$index] ?? abort(404);

        return Storage::disk('local')->download($a['path'], $a['name'], ['Cache-Control' => 'private, no-store']);
    }
}
