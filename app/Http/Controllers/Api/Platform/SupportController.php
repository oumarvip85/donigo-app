<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Broadcast;
use App\Models\DeliveryCompany;
use App\Models\Dispute;
use App\Models\InboxNotification;
use App\Models\IntegrationConfig;
use App\Models\Membership;
use App\Models\Shipment;
use App\Models\Ticket;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Platform;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** S07, S08, S09, S18, S19 — litiges, tickets, diffusion. */
class SupportController extends Controller
{
    // ---------------- S07 / S18 : litiges ----------------

    public function disputes(Request $r)
    {
        $q = Dispute::with(['company:id,public_id,trade_name', 'shipment:id,public_id,reference', 'assignee:id,name'])
            ->when($r->q, fn ($q, $s) => $q->where(fn ($w) => $w->where('reference', 'like', "%$s%")->orWhereHas('shipment', fn ($x) => $x->where('reference', 'like', "%$s%"))))
            ->when($r->status, fn ($q, $s) => $q->whereIn('status', (array) $s))
            ->when($r->priority, fn ($q, $s) => $q->where('priority', $s))
            ->when($r->reason, fn ($q, $s) => $q->where('reason', $s))
            ->when($r->actor, fn ($q, $s) => $q->where('opened_by_role', $s))
            ->when($r->from, fn ($q, $f) => $q->where('created_at', '>=', $f));
        if ($r->query('format') === 'csv') {
            abort_unless($r->user()->hasPlatformPermission('exports.create'), 403);

            return Platform::csv('litiges.csv', ['ID', 'Partenaire', 'Livraison', 'Ouvert par', 'Motif', 'Montant', 'Priorité', 'Statut', 'Responsable', 'Ouvert le'],
                $q->orderByDesc('id')->cursor()->map(fn ($d) => [$d->reference, $d->company?->trade_name, $d->shipment?->reference, $d->opened_by_role, $d->reason, $d->amount_xof, $d->priority, $d->status, $d->assignee?->name, $d->created_at->toIso8601String()]));
        }
        $p = $q->orderByRaw("case priority when 'urgent' then 0 when 'high' then 1 else 2 end")->orderBy('created_at')->paginate(Platform::perPage($r));

        return response()->json([
            'kpis' => ['open' => Dispute::whereIn('status', ['open', 'awaiting_info'])->count(), 'priority' => Dispute::whereIn('status', ['open', 'awaiting_info'])->whereIn('priority', ['high', 'urgent'])->count(), 'resolved' => Dispute::whereIn('status', ['resolved', 'rejected'])->count()],
            'reasons' => Dispute::distinct()->pluck('reason'),
            'data' => collect($p->items())->map(fn ($d) => $this->dispute($d)),
            'meta' => ['total' => $p->total(), 'page' => $p->currentPage(), 'last_page' => $p->lastPage()],
        ]);
    }

    public function showDispute(Dispute $dispute)
    {
        $dispute->load(['company', 'shipment', 'assignee', 'events.actor:id,name']);

        return response()->json(['data' => $this->dispute($dispute) + [
            'parties' => $dispute->parties, 'decision_reason' => $dispute->decision_reason, 'decided_at' => $dispute->decided_at,
            'shipment' => $dispute->shipment ? ['id' => $dispute->shipment->public_id, 'reference' => $dispute->shipment->reference, 'status' => $dispute->shipment->status, 'price_xof' => $dispute->shipment->price_xof] : null,
            'timeline' => $dispute->events->map(fn ($e) => ['type' => $e->type, 'body' => $e->body, 'internal' => $e->internal, 'actor' => $e->actor?->name, 'at' => $e->created_at]),
            'agents' => $this->agents('disputes.read'),
        ]]);
    }

    public function disputeAction(Request $r, Dispute $dispute)
    {
        $d = $r->validate(['action' => 'required|in:note,request_info,assign,approve,reject', 'body' => 'nullable|string|max:4000', 'assignee_id' => 'nullable|string']);
        $perm = in_array($d['action'], ['approve', 'reject'], true) ? 'disputes.decide' : 'disputes.assign';
        abort_unless($r->user()->hasPlatformPermission($perm), 403);
        if (in_array($dispute->status, ['resolved', 'rejected'], true) && $d['action'] !== 'note') {
            throw DomainError::conflict('closed', 'Ce litige est clos.');
        }
        if (in_array($d['action'], ['note', 'request_info', 'approve', 'reject'], true) && empty($d['body'])) {
            throw ValidationHelper::fail('body', 'Motif ou contenu obligatoire.');
        }
        DB::transaction(function () use ($r, $dispute, $d) {
            $x = Dispute::lockForUpdate()->find($dispute->id);
            $before = $x->only(['status', 'assignee_id']);
            switch ($d['action']) {
                case 'assign':
                    $agent = User::where('public_id', $d['assignee_id'])->firstOrFail();
                    abort_unless($agent->hasPlatformPermission('disputes.read'), 422, 'Agent non habilité.');
                    $x->assignee_id = $agent->id;
                    $body = 'Assigné à '.$agent->name;
                    $this->notify($agent, 'dispute.assigned', 'Litige '.$x->reference.' assigné', null, '/admin/litiges/'.$x->public_id, 'dispute-assign-'.$x->id.'-'.$agent->id.'-'.now()->timestamp);
                    break;
                case 'request_info':
                    $x->status = 'awaiting_info';
                    $body = $d['body'];
                    break;
                case 'approve':
                case 'reject':
                    $x->status = $d['action'] === 'approve' ? 'resolved' : 'rejected';
                    $x->decision_reason = $d['body'];
                    $x->decided_by = $r->user()->id;
                    $x->decided_at = now();
                    $body = $d['body'];
                    break;
                default:
                    $body = $d['body'];
            }
            $x->save();
            $x->events()->create(['type' => ['note' => 'note', 'request_info' => 'info_requested', 'assign' => 'assigned', 'approve' => 'approved', 'reject' => 'rejected'][$d['action']],
                'body' => $body, 'internal' => in_array($d['action'], ['note', 'assign'], true), 'actor_id' => $r->user()->id]);
            Platform::audit($r->user(), 'dispute.'.$d['action'], 'dispute', $x->public_id, $before, $x->only(['status', 'assignee_id']), $d['body'] ?? null, $x->company_id);
            if (in_array($d['action'], ['approve', 'reject', 'request_info'], true)) {
                Platform::emit('claim.updated', 'dispute', $x->public_id, $x->company_id, ['status' => $x->status]);
            }
        });

        return $this->showDispute($dispute->fresh());
    }

    // ---------------- S08 / S19 : tickets ----------------

    public function tickets(Request $r)
    {
        $q = Ticket::with(['company:id,public_id,trade_name', 'assignee:id,name'])
            ->when($r->q, fn ($q, $s) => $q->where(fn ($w) => $w->where('reference', 'like', "%$s%")->orWhere('subject', 'like', "%$s%")))
            ->when($r->status, fn ($q, $s) => $q->whereIn('status', (array) $s))
            ->when($r->priority, fn ($q, $s) => $q->where('priority', $s))
            ->when($r->role, fn ($q, $s) => $q->where('requester_role', $s))
            ->when($r->company, fn ($q, $c) => $q->whereHas('company', fn ($w) => $w->where('public_id', $c)))
            ->when($r->boolean('mine'), fn ($q) => $q->where('assignee_id', $r->user()->id));
        $p = $q->orderByRaw("case status when 'open' then 0 when 'pending' then 1 else 2 end")->orderByDesc('last_reply_at')->paginate(Platform::perPage($r));

        return response()->json([
            'kpis' => ['open' => Ticket::where('status', 'open')->count(), 'pending' => Ticket::where('status', 'pending')->count(), 'unread' => $this->unreadQuery()->count(), 'mine' => Ticket::where('assignee_id', $r->user()->id)->where('status', '!=', 'resolved')->count()],
            'agents' => $this->agents('tickets.read'),
            'data' => collect($p->items())->map(fn ($t) => $this->ticket($t)),
            'meta' => ['total' => $p->total(), 'page' => $p->currentPage(), 'last_page' => $p->lastPage()],
        ]);
    }

    public function createTicket(Request $r)
    {
        $d = $r->validate([
            'subject' => 'required|string|max:160', 'body' => 'required|string|max:8000', 'priority' => 'required|in:low,normal,high,urgent',
            'requester_role' => 'required|in:platform,partner,merchant,courier,customer', 'requester_label' => 'required|string|max:120',
            'company_id' => 'nullable|string', 'shipment_reference' => 'nullable|string|max:20',
        ]);
        $t = DB::transaction(function () use ($r, $d) {
            $company = ! empty($d['company_id']) ? DeliveryCompany::where('public_id', $d['company_id'])->firstOrFail() : null;
            $shipment = ! empty($d['shipment_reference']) ? Shipment::where('reference', $d['shipment_reference'])->first() : null;
            if (! empty($d['shipment_reference']) && ! $shipment) {
                throw ValidationHelper::fail('shipment_reference', 'Référence de livraison inconnue.');
            }
            $t = Ticket::create(['reference' => Platform::reference('TK', 'tickets'), 'subject' => $d['subject'], 'requester_role' => $d['requester_role'], 'requester_label' => $d['requester_label'],
                'company_id' => $company?->id, 'shipment_id' => $shipment?->id, 'priority' => $d['priority'], 'status' => 'open', 'last_reply_at' => now(), 'agent_read_at' => now()]);
            $t->messages()->create(['author_id' => $r->user()->id, 'author_side' => 'agent', 'internal' => false, 'body' => $d['body']]);
            Platform::audit($r->user(), 'ticket.created', 'ticket', $t->public_id, companyId: $company?->id);

            return $t;
        });

        return response()->json(['data' => $this->ticket($t->load('company', 'assignee'))], 201);
    }

    public function showTicket(Request $r, Ticket $ticket)
    {
        $ticket->update(['agent_read_at' => now()]);
        $ticket->load(['company', 'assignee', 'messages.author:id,name']);

        return response()->json(['data' => $this->ticket($ticket) + [
            'shipment' => $ticket->shipment_id ? Shipment::find($ticket->shipment_id)?->only(['public_id', 'reference', 'status']) : null,
            'messages' => $ticket->messages->map(fn ($m) => ['id' => $m->id, 'side' => $m->author_side, 'internal' => $m->internal, 'body' => $m->body, 'author' => $m->author?->name, 'attachments' => collect($m->attachments ?? [])->map(fn ($a, $i) => ['name' => $a['name'], 'index' => $i])->values(), 'at' => $m->created_at]),
            'journal' => AuditLog::where('object_type', 'ticket')->where('object_id', $ticket->public_id)->orderBy('id')->get(['action', 'actor_label', 'created_at']),
            'agents' => $this->agents('tickets.read'),
        ]]);
    }

    public function ticketMessage(Request $r, Ticket $ticket)
    {
        $d = $r->validate(['body' => 'required|string|max:8000', 'internal' => 'boolean', 'files' => 'array|max:3', 'files.*' => 'file|max:5120|mimes:pdf,jpg,jpeg,png']);
        abort_unless($r->user()->hasPlatformPermission('tickets.reply'), 403);
        if ($ticket->status === 'resolved' && ! ($d['internal'] ?? false)) {
            throw DomainError::conflict('closed', 'Ticket résolu : rouvrez-le avant de répondre.');
        }
        $atts = [];
        foreach ($r->file('files', []) as $f) {
            $atts[] = ['name' => mb_substr($f->getClientOriginalName(), 0, 150), 'path' => $f->storeAs('private/tickets/'.$ticket->public_id, Str::uuid().'.'.$f->extension(), 'local'), 'mime' => $f->getMimeType()];
        }
        DB::transaction(function () use ($r, $ticket, $d, $atts) {
            $internal = (bool) ($d['internal'] ?? false);
            $ticket->messages()->create(['author_id' => $r->user()->id, 'author_side' => 'agent', 'internal' => $internal, 'body' => $d['body'], 'attachments' => $atts ?: null,
                'idempotency_key' => $r->header('Idempotency-Key')]);
            if (! $internal) {
                $ticket->update(['status' => 'pending', 'last_reply_at' => now(), 'agent_read_at' => now()]);
                Platform::emit('ticket.message', 'ticket', $ticket->public_id, $ticket->company_id);
                if ($ticket->requester_role === 'customer' && ($u = User::find($ticket->requester_user_id))) {
                    Tenant::notifyUser($u, 'ticket', 'Nouvelle réponse à '.$ticket->reference, 's:/aide/discussions/'.$ticket->public_id);
                }
            }
            Platform::audit($r->user(), $internal ? 'ticket.internal_note' : 'ticket.replied', 'ticket', $ticket->public_id, companyId: $ticket->company_id);
        });

        return $this->showTicket($r, $ticket->fresh());
    }

    public function ticketAttachment(Request $r, Ticket $ticket, int $message, int $index)
    {
        $m = $ticket->messages()->whereKey($message)->firstOrFail();
        $a = ($m->attachments ?? [])[$index] ?? abort(404);
        Platform::audit($r->user(), 'ticket.attachment_viewed', 'ticket', $ticket->public_id);

        return Storage::disk('local')->download($a['path'], $a['name'], ['Cache-Control' => 'private, no-store']);
    }

    public function ticketAction(Request $r, Ticket $ticket)
    {
        $d = $r->validate(['action' => 'required|in:assign,resolve,reopen', 'assignee_id' => 'nullable|string']);
        abort_unless($r->user()->hasPlatformPermission($d['action'] === 'assign' ? 'tickets.assign' : 'tickets.reply'), 403);
        DB::transaction(function () use ($r, $ticket, $d) {
            $before = $ticket->only(['status', 'assignee_id']);
            if ($d['action'] === 'assign') {
                $agent = User::where('public_id', $d['assignee_id'] ?? '')->firstOrFail();
                if (! $agent->hasPlatformPermission('tickets.read')) {
                    throw ValidationHelper::fail('assignee_id', 'Agent non habilité.');
                }
                $ticket->assignee_id = $agent->id;
                $this->notify($agent, 'ticket.assigned', 'Ticket '.$ticket->reference.' attribué', $ticket->subject, '/admin/tickets/'.$ticket->public_id, 'ticket-assign-'.$ticket->id.'-'.$agent->id.'-'.now()->timestamp);
            } elseif ($d['action'] === 'resolve') {
                $ticket->status = 'resolved';
                $ticket->resolved_at = now();
            } else {
                $ticket->status = 'open';
                $ticket->resolved_at = null;
            }
            $ticket->save();
            Platform::audit($r->user(), 'ticket.'.$d['action'], 'ticket', $ticket->public_id, $before, $ticket->only(['status', 'assignee_id']), companyId: $ticket->company_id);
        });

        return $this->showTicket($r, $ticket->fresh());
    }

    // ---------------- S09 : diffusion ----------------

    public const AUDIENCES = ['customers' => 'Clients particuliers', 'couriers' => 'Livreurs', 'merchants' => 'Entreprises expéditrices', 'partners' => 'Partenaires logistiques'];

    public function broadcasts(Request $r)
    {
        $p = Broadcast::orderByDesc('id')->paginate(Platform::perPage($r));

        return response()->json(['audiences' => self::AUDIENCES, 'channels' => $this->channels(), 'data' => collect($p->items())->map(fn ($b) => $this->broadcast($b)),
            'meta' => ['total' => $p->total(), 'page' => $p->currentPage(), 'last_page' => $p->lastPage()]]);
    }

    public function estimate(Request $r)
    {
        $d = $r->validate(['audiences' => 'required|array|min:1', 'audiences.*' => 'in:'.implode(',', array_keys(self::AUDIENCES)), 'zone' => 'nullable|string|max:80']);

        return response()->json(['estimated_count' => $this->audienceQuery($d['audiences'], $d['zone'] ?? null)->count()]);
    }

    public function saveBroadcast(Request $r, ?Broadcast $broadcast = null)
    {
        $d = $this->validateBroadcast($r);
        if ($broadcast && $broadcast->status !== 'draft') {
            throw DomainError::conflict('not_draft', 'Seul un brouillon peut être modifié.');
        }
        $data = $d + ['estimated_count' => $this->audienceQuery($d['audiences'], $d['zone'] ?? null)->count(), 'status' => 'draft'];
        $b = $broadcast ? tap($broadcast)->update($data) : Broadcast::create($data + ['created_by' => $r->user()->id]);
        Platform::audit($r->user(), 'broadcast.draft_saved', 'broadcast', $b->public_id);

        return response()->json(['data' => $this->broadcast($b)], $broadcast ? 200 : 201);
    }

    /** Envoi immédiat ou programmé, après confirmation explicite du nombre exact de destinataires. */
    public function sendBroadcast(Request $r, Broadcast $broadcast)
    {
        $d = $r->validate(['confirm_count' => 'required|integer|min:0', 'scheduled_at' => 'nullable|date|after:now']);
        if ($broadcast->status !== 'draft') {
            throw DomainError::conflict('not_draft', 'Cette diffusion a déjà été programmée ou envoyée.');
        }
        $count = $this->audienceQuery($broadcast->audiences, $broadcast->zone)->count();
        if ($count !== (int) $d['confirm_count']) {
            throw DomainError::conflict('audience_changed', 'L\'audience a changé ('.$count.' destinataires). Vérifiez avant de confirmer.');
        }
        if ($count === 0) {
            throw DomainError::rule('empty_audience', 'Aucun destinataire pour cette audience.');
        }
        if (! ($this->channels()[$broadcast->channel]['available'] ?? false)) {
            throw DomainError::rule('channel_unavailable', 'Canal non configuré.');
        }
        $broadcast->update(['status' => 'scheduled', 'scheduled_at' => $d['scheduled_at'] ?? now(), 'estimated_count' => $count, 'confirmed_by' => $r->user()->id]);
        Platform::audit($r->user(), 'broadcast.scheduled', 'broadcast', $broadcast->public_id, after: ['count' => $count, 'at' => (string) $broadcast->scheduled_at]);

        return response()->json(['data' => $this->broadcast($broadcast)]);
    }

    public function cancelBroadcast(Request $r, Broadcast $broadcast)
    {
        if ($broadcast->status !== 'scheduled') {
            throw DomainError::conflict('invalid_state', 'Seule une diffusion programmée non envoyée peut être annulée.');
        }
        $broadcast->update(['status' => 'cancelled']);
        Platform::audit($r->user(), 'broadcast.cancelled', 'broadcast', $broadcast->public_id);

        return response()->json(['data' => $this->broadcast($broadcast)]);
    }

    /** Exécutée par le planificateur : notifications in-app dédupliquées (clé unique par diffusion et destinataire). */
    public static function dispatchDue(): int
    {
        $n = 0;
        Broadcast::where('status', 'scheduled')->where('scheduled_at', '<=', now())->orderBy('id')->each(function (Broadcast $b) use (&$n) {
            $claimed = Broadcast::whereKey($b->id)->where('status', 'scheduled')->update(['status' => 'sending']);
            if (! $claimed) {
                return;
            }
            $self = new self;
            $sent = 0;
            $self->audienceQuery($b->audiences, $b->zone)->select('users.id')->chunkById(500, function ($users) use ($b, &$sent) {
                $rows = $users->map(fn ($u) => ['user_id' => $u->id, 'type' => 'broadcast', 'title' => $b->title, 'body' => $b->body, 'dedupe_key' => 'bc-'.$b->id.'-'.$u->id, 'created_at' => now(), 'updated_at' => now()])->all();
                $sent += DB::table('notifications_inbox')->insertOrIgnore($rows);
            }, 'users.id', 'id');
            $total = DB::table('notifications_inbox')->where('dedupe_key', 'like', 'bc-'.$b->id.'-%')->count();
            $b->update(['status' => 'sent', 'sent_count' => $total, 'sent_at' => now()]);
            Platform::audit(null, 'broadcast.sent', 'broadcast', $b->public_id, after: ['sent' => $total]);
            $n++;
        });

        return $n;
    }

    // ------------------------------------------------------------------

    public function audienceQuery(array $audiences, ?string $zone)
    {
        return User::query()->where('users.status', 'active')->where(function ($q) use ($audiences, $zone) {
            if (in_array('customers', $audiences, true)) {
                $q->orWhereIn('users.id', DB::table('customer_profiles')->where('status', 'active')->select('user_id'));
            }
            if (in_array('couriers', $audiences, true)) {
                $q->orWhereIn('users.id', DB::table('courier_profiles')->where('status', 'approved')->whereNull('restricted_at')->when($zone, fn ($w) => $w->where('zone', $zone))->select('user_id'));
            }
            if (in_array('merchants', $audiences, true)) {
                $q->orWhereIn('users.id', DB::table('memberships')->where('scope', 'merchant')->where('status', 'active')->select('user_id'));
            }
            if (in_array('partners', $audiences, true)) {
                $q->orWhereIn('users.id', DB::table('memberships')->where('scope', 'tenant')->where('status', 'active')
                    ->whereIn('scope_id', DB::table('delivery_companies')->where('status', 'approved')->when($zone, fn ($w) => $w->where('city', $zone))->select('id'))->select('user_id'));
            }
        });
    }

    private function channels(): array
    {
        $cfg = IntegrationConfig::pluck('status', 'key');

        return [
            'in_app' => ['label' => 'Notification dans l\'application', 'available' => true],
            'push' => ['label' => 'Push mobile', 'available' => ($cfg['push'] ?? null) === 'active'],
            'sms' => ['label' => 'SMS', 'available' => ($cfg['sms'] ?? null) === 'active'],
            'email' => ['label' => 'E-mail', 'available' => ($cfg['mail'] ?? null) === 'active'],
        ];
    }

    private function validateBroadcast(Request $r): array
    {
        return $r->validate(['title' => 'required|string|max:80', 'body' => 'required|string|max:1000', 'audiences' => 'required|array|min:1',
            'audiences.*' => 'in:'.implode(',', array_keys(self::AUDIENCES)), 'zone' => 'nullable|string|max:80', 'channel' => 'required|in:in_app,push,sms,email']);
    }

    private function unreadQuery()
    {
        return Ticket::where('status', '!=', 'resolved')->where(fn ($q) => $q->whereNull('agent_read_at')->orWhereColumn('last_reply_at', '>', 'agent_read_at'));
    }

    private function agents(string $perm): array
    {
        return Membership::where('scope', 'platform')->where('status', 'active')->with('user', 'role.permissions')->get()
            ->filter(fn ($m) => $m->role->permissions->contains('key', $perm) && $m->user->status === 'active')
            ->map(fn ($m) => ['id' => $m->user->public_id, 'name' => $m->user->name])->values()->all();
    }

    private function notify(User $u, string $type, string $title, ?string $body, ?string $link, string $dedupe): void
    {
        InboxNotification::firstOrCreate(['dedupe_key' => $dedupe], ['user_id' => $u->id, 'type' => $type, 'title' => $title, 'body' => $body, 'link' => $link]);
    }

    private function dispute(Dispute $d): array
    {
        return ['id' => $d->public_id, 'reference' => $d->reference, 'company' => $d->company?->trade_name, 'company_id' => $d->company?->public_id, 'shipment_reference' => $d->shipment?->reference,
            'parties' => $d->parties, 'opened_by' => $d->opened_by_role, 'reason' => $d->reason, 'amount_xof' => $d->amount_xof, 'priority' => $d->priority, 'status' => $d->status,
            'assignee' => $d->assignee?->name, 'age_hours' => (int) $d->created_at->diffInHours(now()), 'created_at' => $d->created_at];
    }

    private function ticket(Ticket $t): array
    {
        return ['id' => $t->public_id, 'reference' => $t->reference, 'subject' => $t->subject, 'requester' => $t->requester_label, 'requester_role' => $t->requester_role,
            'company' => $t->company?->trade_name, 'priority' => $t->priority, 'status' => $t->status, 'assignee' => $t->assignee?->name, 'assignee_id' => $t->assignee?->public_id,
            'last_reply_at' => $t->last_reply_at, 'unread' => $t->status !== 'resolved' && (! $t->agent_read_at || ($t->last_reply_at && $t->last_reply_at->gt($t->agent_read_at)))];
    }

    private function broadcast(Broadcast $b): array
    {
        return ['id' => $b->public_id, 'title' => $b->title, 'body' => $b->body, 'audiences' => $b->audiences, 'zone' => $b->zone, 'channel' => $b->channel, 'status' => $b->status,
            'scheduled_at' => $b->scheduled_at, 'estimated_count' => $b->estimated_count, 'sent_count' => $b->sent_count, 'sent_at' => $b->sent_at, 'created_at' => $b->created_at];
    }
}
