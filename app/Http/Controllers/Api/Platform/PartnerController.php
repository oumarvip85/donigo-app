<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Models\CompanyDocument;
use App\Models\DeliveryCompany;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\PayoutBatch;
use App\Models\PlanVersion;
use App\Models\Role;
use App\Models\Shipment;
use App\Models\Subscription;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Ledger;
use App\Support\Platform;
use App\Support\Rbac;
use App\Support\Settings;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** S03, S04, S14, S24, S26 — partenaires logistiques (tenants). */
class PartnerController extends Controller
{
    public const STATUSES = ['draft', 'pending', 'needs_info', 'approved', 'rejected', 'suspended'];

    public function index(Request $r)
    {
        $q = DeliveryCompany::query()->with('planVersion')
            ->withCount(['couriers', 'shipments'])
            ->when($r->q, fn ($q, $s) => $q->where(fn ($w) => $w->where('trade_name', 'like', "%$s%")->orWhere('legal_name', 'like', "%$s%")->orWhere('registration_number', 'like', "%$s%")))
            ->when($r->status, fn ($q, $s) => $q->whereIn('status', (array) $s))
            ->when($r->zone, fn ($q, $z) => $q->where('city', $z))
            ->when($r->plan, fn ($q, $p) => $q->whereHas('planVersion.plan', fn ($w) => $w->where('public_id', $p)));
        if ($r->query('format') === 'csv') {
            abort_unless($r->user()->hasPlatformPermission('exports.create'), 403);
            Platform::audit($r->user(), 'partners.export', 'delivery_company', null, after: $r->query());

            return Platform::csv('partenaires.csv', ['Société', 'Raison sociale', 'Ville', 'Livreurs', 'Livraisons', 'Offre', 'Commission (%)', 'État'],
                $q->orderBy('trade_name')->cursor()->map(fn ($c) => [$c->trade_name, $c->legal_name, $c->city, $c->couriers_count, $c->shipments_count, $c->planVersion?->name, $c->planVersion ? $c->planVersion->commission_bps / 100 : '', $c->status]));
        }
        $page = $q->orderByDesc('updated_at')->paginate(Platform::perPage($r));
        $counts = DeliveryCompany::select('status', DB::raw('count(*) n'))->groupBy('status')->pluck('n', 'status');

        return response()->json([
            'kpis' => ['approved' => (int) ($counts['approved'] ?? 0), 'pending' => (int) (($counts['pending'] ?? 0) + ($counts['needs_info'] ?? 0)), 'suspended' => (int) ($counts['suspended'] ?? 0), 'draft' => (int) ($counts['draft'] ?? 0)],
            'cities' => DeliveryCompany::distinct()->orderBy('city')->pluck('city'),
            'data' => collect($page->items())->map(fn ($c) => $this->row($c)),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    public function store(Request $r)
    {
        $data = $this->validated($r);
        $c = DB::transaction(function () use ($data, $r) {
            $c = DeliveryCompany::create($data + ['status' => 'draft', 'created_by' => $r->user()->id, 'source' => 'admin']);
            Platform::audit($r->user(), 'partner.created', 'delivery_company', $c->public_id, after: $c->toArray(), companyId: $c->id);

            return $c;
        });

        return response()->json(['data' => $this->detail($c->fresh(), $r)], 201);
    }

    public function show(Request $r, DeliveryCompany $company)
    {
        return response()->json(['data' => $this->detail($company, $r)]);
    }

    public function update(Request $r, DeliveryCompany $company)
    {
        $r->validate(['version' => 'required|integer']);
        $data = $this->validated($r, $company);
        if (in_array($company->status, ['rejected'], true)) {
            throw DomainError::rule('not_editable', 'Un dossier refusé ne peut plus être modifié.');
        }
        DB::transaction(function () use ($company, $data, $r) {
            $fresh = DeliveryCompany::lockForUpdate()->find($company->id);
            if ($fresh->version !== (int) $r->version) {
                throw DomainError::conflict('version_conflict', 'Le dossier a été modifié entre-temps. Rechargez avant d\'enregistrer.');
            }
            $before = $fresh->only(array_keys($data));
            $fresh->fill($data);
            $fresh->version++;
            $fresh->save();
            Platform::audit($r->user(), 'partner.updated', 'delivery_company', $fresh->public_id, $before, $fresh->only(array_keys($data)), companyId: $fresh->id);
            Platform::emit('company.updated', 'delivery_company', $fresh->public_id, $fresh->id);
        });

        return response()->json(['data' => $this->detail($company->fresh(), $r)]);
    }

    public function uploadDocument(Request $r, DeliveryCompany $company)
    {
        if (! in_array($company->status, ['draft', 'needs_info', 'pending'], true)) {
            throw DomainError::rule('not_editable', 'Les pièces ne peuvent être ajoutées qu\'à un dossier en cours.');
        }
        $doc = self::storeDocument($company, $r, $r->user());
        Platform::audit($r->user(), 'partner.document_added', 'company_document', $doc->public_id, after: ['type' => $doc->type, 'name' => $doc->original_name], companyId: $company->id);

        return response()->json(['data' => $this->doc($doc)], 201);
    }

    public function deleteDocument(Request $r, DeliveryCompany $company, CompanyDocument $document)
    {
        abort_unless($document->company_id === $company->id, 404);
        if (! in_array($company->status, ['draft', 'needs_info'], true)) {
            throw DomainError::rule('not_editable', 'Seules les pièces d\'un brouillon ou d\'un dossier à compléter peuvent être retirées.');
        }
        Storage::disk('local')->delete($document->path);
        Platform::audit($r->user(), 'partner.document_removed', 'company_document', $document->public_id, ['type' => $document->type, 'name' => $document->original_name], companyId: $company->id);
        $document->delete();

        return response()->json(['ok' => true]);
    }

    public function downloadDocument(Request $r, DeliveryCompany $company, CompanyDocument $document)
    {
        abort_unless($document->company_id === $company->id, 404);
        Platform::audit($r->user(), 'partner.document_viewed', 'company_document', $document->public_id, companyId: $company->id);

        return Storage::disk('local')->response($document->path, $document->original_name, [
            'Content-Type' => $document->mime, 'Cache-Control' => 'private, no-store', 'Content-Disposition' => 'inline; filename="'.addslashes($document->original_name).'"',
        ]);
    }

    public function submit(Request $r, DeliveryCompany $company)
    {
        if (! in_array($company->status, ['draft', 'needs_info'], true)) {
            throw DomainError::rule('invalid_state', 'Ce dossier ne peut pas être soumis dans son état actuel.');
        }
        $missing = self::missing($company);
        if ($missing) {
            throw new DomainError('incomplete', 'Dossier incomplet : '.implode(', ', $missing).'.', 422);
        }
        $this->transition($r, $company, 'pending', 'submitted', null, ['submitted_at' => now()]);

        return response()->json(['data' => $this->detail($company->fresh(), $r)]);
    }

    /** S04 — décision : approve | needs_info | reject, motif obligatoire sauf approbation. */
    public function decide(Request $r, DeliveryCompany $company)
    {
        $data = $r->validate([
            'decision' => 'required|in:approve,needs_info,reject',
            'reason' => 'required_unless:decision,approve|nullable|string|max:2000',
            'checklist' => 'array',
            'checklist.*' => 'boolean',
            'version' => 'required|integer',
        ]);
        if ($company->status !== 'pending') {
            throw DomainError::conflict('invalid_state', 'Seul un dossier en attente peut recevoir une décision.');
        }
        if ($company->version !== (int) $data['version']) {
            throw DomainError::conflict('version_conflict', 'Le dossier a changé. Rechargez-le.');
        }
        $items = Settings::get('partners')['checklist'];
        $checklist = collect($items)->mapWithKeys(fn ($label, $k) => [$k => (bool) ($data['checklist'][$k] ?? false)])->all();
        if ($data['decision'] === 'approve') {
            if (in_array(false, $checklist, true)) {
                throw DomainError::rule('checklist_incomplete', 'Tous les contrôles doivent être cochés avant approbation.');
            }
            if ($missing = self::missing($company)) {
                throw DomainError::rule('incomplete', 'Dossier incomplet : '.implode(', ', $missing).'.');
            }
            if (! $company->plan_version_id) {
                throw DomainError::rule('plan_required', 'Choisissez une offre avant d\'approuver.');
            }
        }
        $map = ['approve' => ['approved', 'approved'], 'needs_info' => ['needs_info', 'needs_info'], 'reject' => ['rejected', 'rejected']];
        [$to, $kind] = $map[$data['decision']];
        DB::transaction(function () use ($r, $company, $to, $kind, $data, $checklist) {
            $extra = ['checklist' => $checklist];
            if ($to === 'approved') {
                $extra['approved_at'] = now();
                Rbac::syncTenant($company->id);
                Subscription::create(['company_id' => $company->id, 'plan_version_id' => $company->plan_version_id, 'status' => 'active', 'starts_at' => now()]);
                Ledger::companyPayable($company->id);
            }
            $this->transition($r, $company, $to, $kind, $data['reason'] ?? null, $extra, $checklist);
            if ($to === 'approved' && $company->source === 'self' && $company->created_by) {
                // candidature en ligne : le demandeur devient administrateur de son espace, sans invitation
                $role = Role::where(['scope' => 'tenant', 'scope_id' => $company->id, 'key' => 'tenant_admin'])->firstOrFail();
                Membership::updateOrCreate(['user_id' => $company->created_by, 'scope' => 'tenant', 'scope_id' => $company->id],
                    ['role_id' => $role->id, 'status' => 'active', 'granted_by' => $r->user()->id, 'revoked_at' => null]);
            }
        });
        if ($company->source === 'self') {
            $space = url('/pro/connexion');
            [$subject, $body] = match ($to) {
                'approved' => ['Candidature acceptée', "Votre candidature pour {$company->trade_name} est acceptée.\nConnectez-vous à votre espace de gestion avec votre adresse et votre mot de passe :\n{$space}"],
                'needs_info' => ['Candidature à compléter', "Votre candidature pour {$company->trade_name} doit être complétée.\nMotif : {$data['reason']}\nConnectez-vous pour la mettre à jour : {$space}"],
                default => ['Candidature refusée', "Votre candidature pour {$company->trade_name} n'a pas été retenue.\nMotif : {$data['reason']}"],
            };
            $this->notifyContact($company->fresh(), $subject.' — '.config('donigo.brand_name'), "Bonjour,\n\n{$body}\n");
        }

        return response()->json(['data' => $this->detail($company->fresh(), $r)]);
    }

    /** Invitation du responsable après approbation ; lien à usage unique, expirant ; aucun mot de passe envoyé. */
    public function invite(Request $r, DeliveryCompany $company)
    {
        $r->validate(['email' => 'nullable|email|max:190']);
        if ($company->status !== 'approved') {
            throw DomainError::rule('not_approved', 'L\'invitation n\'est possible qu\'après approbation.');
        }
        $email = mb_strtolower($r->input('email') ?: $company->contact_email);
        $role = Role::where(['scope' => 'tenant', 'scope_id' => $company->id, 'key' => 'tenant_admin'])->firstOrFail();
        $token = Str::random(48);
        $inv = DB::transaction(function () use ($company, $email, $role, $token, $r) {
            Invitation::where(['scope' => 'tenant', 'scope_id' => $company->id, 'email' => $email])->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);

            return Invitation::create([
                'email' => $email, 'name' => $company->contact_name, 'scope' => 'tenant', 'scope_id' => $company->id, 'role_id' => $role->id,
                'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHours(config('donigo.invitation_ttl_hours')), 'invited_by' => $r->user()->id,
            ]);
        });
        $link = url('/invitation/'.$token);
        $mailed = $this->sendInvitationMail($email, $company->trade_name, $link);
        Platform::audit($r->user(), 'partner.invited', 'invitation', $inv->public_id, after: ['email' => $email, 'mailed' => $mailed], companyId: $company->id);
        Platform::emit('invitation.created', 'invitation', $inv->public_id, $company->id);

        return response()->json(['data' => ['expires_at' => $inv->expires_at, 'mailed' => $mailed, 'link' => $link]], 201);
    }

    /** S24 — suspension motivée, immédiate ou planifiée ; missions actives en continuité. */
    public function suspend(Request $r, DeliveryCompany $company)
    {
        $data = $r->validate([
            'reason' => 'required|string|min:10|max:2000',
            'effective_at' => 'required|date|after_or_equal:'.now()->subMinutes(5)->toIso8601String(),
            'duration_days' => 'nullable|integer|min:1|max:3650',
            'continuity_plan' => 'required|string|min:10|max:2000',
            'notify' => 'boolean',
            'confirm' => 'accepted',
            'version' => 'required|integer',
        ]);
        if ($company->status !== 'approved') {
            throw DomainError::conflict('invalid_state', 'Seul un partenaire actif peut être suspendu.');
        }
        if ($company->version !== (int) $data['version']) {
            throw DomainError::conflict('version_conflict', 'Le dossier a changé. Rechargez-le.');
        }
        $effective = Carbon::parse($data['effective_at']);
        $suspension = ['reason' => $data['reason'], 'effective_at' => $effective->toIso8601String(), 'duration_days' => $data['duration_days'] ?? null,
            'continuity_plan' => $data['continuity_plan'], 'notify' => (bool) ($data['notify'] ?? false), 'by' => $r->user()->public_id,
            'until' => isset($data['duration_days']) ? $effective->copy()->addDays($data['duration_days'])->toIso8601String() : null];
        DB::transaction(function () use ($r, $company, $effective, $suspension) {
            if ($effective->isFuture()) {
                $before = $company->only(['status', 'suspension']);
                $company->suspension = $suspension + ['scheduled' => true];
                $company->version++;
                $company->save();
                $company->decisions()->create(['decision' => 'suspension_scheduled', 'reason' => $suspension['reason'], 'actor_id' => $r->user()->id]);
                Platform::audit($r->user(), 'partner.suspension_scheduled', 'delivery_company', $company->public_id, $before, $company->only(['status', 'suspension']), $suspension['reason'], $company->id);
            } else {
                $this->transition($r, $company, 'suspended', 'suspended', $suspension['reason'], ['suspended_at' => now(), 'suspension' => $suspension]);
            }
        });
        if ($suspension['notify']) {
            $this->notifyContact($company, 'Suspension de votre compte partenaire', "Motif : {$suspension['reason']}\nDate d'effet : {$effective->timezone('Africa/Abidjan')->format('d/m/Y H:i')}\nLes livraisons en cours restent suivies selon le plan de continuité.");
        }

        return response()->json(['data' => $this->detail($company->fresh(), $r)]);
    }

    public function reactivate(Request $r, DeliveryCompany $company)
    {
        $data = $r->validate(['reason' => 'required|string|min:5|max:2000', 'version' => 'required|integer']);
        $scheduled = $company->status === 'approved' && ($company->suspension['scheduled'] ?? false);
        if ($company->status !== 'suspended' && ! $scheduled) {
            throw DomainError::conflict('invalid_state', 'Ce partenaire n\'est pas suspendu.');
        }
        if ($company->version !== (int) $data['version']) {
            throw DomainError::conflict('version_conflict', 'Le dossier a changé. Rechargez-le.');
        }
        $this->transition($r, $company, 'approved', $scheduled ? 'suspension_cancelled' : 'reactivated', $data['reason'], ['suspended_at' => null, 'suspension' => null]);

        return response()->json(['data' => $this->detail($company->fresh(), $r)]);
    }

    // ------------------------------------------------------------------

    private function transition(Request $r, DeliveryCompany $company, string $to, string $kind, ?string $reason, array $extra = [], ?array $checklist = null): void
    {
        DB::transaction(function () use ($r, $company, $to, $kind, $reason, $extra, $checklist) {
            $c = DeliveryCompany::lockForUpdate()->find($company->id);
            $before = $c->only(['status']);
            $c->fill(['status' => $to] + $extra);
            $c->version++;
            $c->save();
            $c->decisions()->create(['decision' => $kind, 'reason' => $reason, 'checklist' => $checklist, 'actor_id' => $r->user()->id]);
            Platform::audit($r->user(), 'partner.'.$kind, 'delivery_company', $c->public_id, $before, ['status' => $to], $reason, $c->id);
            Platform::emit(match ($to) {
                'approved' => $kind === 'approved' ? 'company.approved' : 'company.reactivated', 'suspended' => 'company.suspended', default => 'company.'.$to
            }, 'delivery_company', $c->public_id, $c->id, ['status' => $to]);
        });
    }

    public static function missing(DeliveryCompany $c): array
    {
        $m = [];
        foreach (['legal_name' => 'raison sociale', 'trade_name' => 'nom commercial', 'contact_name' => 'responsable', 'contact_email' => 'e-mail', 'contact_phone' => 'téléphone', 'city' => 'ville'] as $f => $l) {
            if (! $c->$f) {
                $m[] = $l;
            }
        }
        if (empty($c->zones)) {
            $m[] = 'zones prévisionnelles';
        }
        $types = Settings::get('partners')['document_types'];
        $have = $c->documents()->pluck('type')->all();
        foreach ($types as $k => $t) {
            if (($t['required'] ?? false) && ! in_array($k, $have, true)) {
                $m[] = 'pièce « '.$t['label'].' »';
            }
        }

        return $m;
    }

    public const MESSAGES = ['contact_phone.regex' => 'Format attendu : +225 suivi de 10 chiffres.', 'trade_name.unique' => 'Ce nom commercial est déjà utilisé.',
        'registration_number.unique' => 'Ce numéro RCCM est déjà enregistré.', 'tax_id.unique' => 'Ce numéro fiscal est déjà enregistré.'];

    /** Règles communes au dossier (administration et candidature en ligne). */
    public static function companyRules(?DeliveryCompany $c = null): array
    {
        $id = $c?->id;

        return [
            'legal_name' => 'required|string|max:160',
            'trade_name' => ['required', 'string', 'max:120', Rule::unique('delivery_companies', 'trade_name')->ignore($id)],
            'registration_number' => ['nullable', 'string', 'max:80', Rule::unique('delivery_companies', 'registration_number')->ignore($id)],
            'tax_id' => ['nullable', 'string', 'max:80', Rule::unique('delivery_companies', 'tax_id')->ignore($id)],
            'city' => 'required|string|max:80',
            'zones' => 'nullable|array|max:50',
            'zones.*' => 'nullable|string|max:80',
            'contact_phone' => ['required', 'string', 'regex:/^\+225\s?\d{2}\s?\d{2}\s?\d{2}\s?\d{2}\s?\d{2}$/'],
        ];
    }

    public static function normalize(array $data): array
    {
        $data['contact_phone'] = '+225'.preg_replace('/\D/', '', substr($data['contact_phone'], 4));
        if (isset($data['contact_email'])) {
            $data['contact_email'] = mb_strtolower($data['contact_email']);
        }
        if (isset($data['zones'])) {
            $data['zones'] = array_values(array_unique(array_filter(array_map(fn ($z) => trim((string) $z), $data['zones']))));
        }

        return $data;
    }

    /** Pièce justificative : contrôle du type réel, stockage privé, empreinte. */
    public static function storeDocument(DeliveryCompany $company, Request $r, User $by): CompanyDocument
    {
        $r->validate([
            'type' => ['required', Rule::in(array_keys(Settings::get('partners')['document_types']))],
            'file' => 'required|file|max:'.config('donigo.documents_max_kb').'|mimes:'.implode(',', config('donigo.documents_mimes')),
        ]);
        $file = $r->file('file');
        $mime = $file->getMimeType();
        if (! in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
            throw DomainError::rule('invalid_file', 'Type de fichier refusé.');
        }
        $path = $file->storeAs('private/companies/'.$company->public_id, Str::uuid().'.'.$file->extension(), 'local');

        return $company->documents()->create([
            'type' => $r->type, 'original_name' => mb_substr($file->getClientOriginalName(), 0, 180), 'path' => $path,
            'mime' => $mime, 'size' => $file->getSize(), 'sha256' => hash_file('sha256', $file->getRealPath()), 'uploaded_by' => $by->id,
        ]);
    }

    private function validated(Request $r, ?DeliveryCompany $c = null): array
    {
        $data = $r->validate(self::companyRules($c) + [
            'contact_name' => 'required|string|max:120',
            'contact_email' => 'required|email|max:190',
            'billing_mode' => 'required|in:subscription,commission,mixed',
            'plan_version_id' => 'nullable|string',
        ], self::MESSAGES);
        $data = self::normalize($data);
        if (! empty($data['plan_version_id'])) {
            $pv = PlanVersion::whereHas('plan', fn ($q) => $q->where('public_id', $data['plan_version_id'])->whereNull('archived_at'))->orderByDesc('version')->first();
            if (! $pv) {
                throw ValidationHelper::fail('plan_version_id', 'Offre indisponible.');
            }
            $data['plan_version_id'] = $pv->id;
        } else {
            $data['plan_version_id'] = null;
        }

        return $data;
    }

    private function row(DeliveryCompany $c): array
    {
        return [
            'id' => $c->public_id, 'trade_name' => $c->trade_name, 'legal_name' => $c->legal_name, 'city' => $c->city, 'zones' => $c->zones ?? [],
            'couriers' => (int) $c->couriers_count, 'volume' => (int) $c->shipments_count,
            'commission_pct' => $c->planVersion ? $c->planVersion->commission_bps / 100 : null, 'plan' => $c->planVersion?->name,
            'source' => $c->source, 'status' => $c->status, 'scheduled_suspension' => (bool) ($c->suspension['scheduled'] ?? false), 'updated_at' => $c->updated_at,
        ];
    }

    private function detail(DeliveryCompany $c, Request $r): array
    {
        $c->loadCount(['couriers', 'shipments'])->load('planVersion.plan');
        $u = $r->user();
        $since = now()->subDays(30);
        $delivered = Shipment::where('company_id', $c->id)->where('status', 'DELIVERED')->where('updated_at', '>=', $since)->count();
        $done = Shipment::where('company_id', $c->id)->whereIn('status', ['DELIVERED', 'FAILED_ATTEMPT', 'RETURNED', 'CANCELLED'])->where('updated_at', '>=', $since)->count();
        $docs = $u->hasPlatformPermission('partners.documents') ? $c->documents()->get()->map(fn ($d) => $this->doc($d)) : null;
        $finance = null;
        if ($u->hasPlatformPermission('payouts.read')) {
            $finance = [
                'available_xof' => Ledger::companyAvailable($c->id),
                'reserved_xof' => Ledger::companyReservedAmount($c->id),
                'batches' => $c->id ? PayoutBatch::where('company_id', $c->id)->latest()->limit(10)->get(['public_id', 'reference', 'net_xof', 'status', 'created_at']) : [],
            ];
        }

        return $this->row($c) + [
            'registration_number' => $c->registration_number, 'tax_id' => $c->tax_id,
            'contact_name' => $c->contact_name, 'contact_email' => $c->contact_email, 'contact_phone' => $c->contact_phone,
            'billing_mode' => $c->billing_mode, 'plan_id' => $c->planVersion?->plan?->public_id, 'plan_version' => $c->planVersion ? ['name' => $c->planVersion->name, 'version' => $c->planVersion->version, 'price_xof' => $c->planVersion->price_xof, 'period' => $c->planVersion->period] : null,
            'checklist' => $c->checklist ?? [], 'checklist_items' => Settings::get('partners')['checklist'],
            'document_types' => Settings::get('partners')['document_types'],
            'missing' => in_array($c->status, ['draft', 'needs_info', 'pending'], true) ? self::missing($c) : [],
            'suspension' => $c->suspension, 'submitted_at' => $c->submitted_at, 'approved_at' => $c->approved_at, 'suspended_at' => $c->suspended_at,
            'version' => $c->version, 'source' => $c->source,
            'kpis' => ['volume_30d' => Shipment::where('company_id', $c->id)->where('created_at', '>=', $since)->count(), 'couriers' => (int) $c->couriers_count,
                'on_time_rate' => $done ? round($delivered / $done * 100, 1) : null, 'revenue_30d_xof' => (int) Shipment::where('company_id', $c->id)->where('status', 'DELIVERED')->where('updated_at', '>=', $since)->sum('price_xof')],
            'documents' => $docs,
            'decisions' => $c->decisions()->with('actor:id,name')->limit(50)->get()->map(fn ($d) => ['decision' => $d->decision, 'reason' => $d->reason, 'actor' => $d->actor?->name, 'at' => $d->created_at]),
            'recent_shipments' => Shipment::where('company_id', $c->id)->latest()->limit(10)->get(['public_id', 'reference', 'status', 'price_xof', 'created_at']),
            'invitations' => Invitation::where(['scope' => 'tenant', 'scope_id' => $c->id])->latest()->limit(5)->get()->map(fn ($i) => ['email' => Platform::mask($i->email), 'expires_at' => $i->expires_at, 'accepted_at' => $i->accepted_at, 'revoked_at' => $i->revoked_at]),
            'finance' => $finance,
        ];
    }

    private function doc(CompanyDocument $d): array
    {
        return ['id' => $d->public_id, 'type' => $d->type, 'name' => $d->original_name, 'size' => $d->size, 'mime' => $d->mime, 'status' => $d->status, 'at' => $d->created_at];
    }

    private function sendInvitationMail(string $email, string $company, string $link): bool
    {
        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            return false;
        }
        try {
            Mail::raw("Bonjour,\n\nVous êtes invité(e) à administrer l'espace de {$company} sur ".config('donigo.brand_name').".\nCe lien personnel expire dans ".config('donigo.invitation_ttl_hours')." heures et ne peut servir qu'une fois :\n{$link}\n\nSi vous n'attendiez pas ce message, ignorez-le.", fn ($m) => $m->to($email)->subject('Invitation — '.config('donigo.brand_name')));

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    private function notifyContact(DeliveryCompany $c, string $subject, string $body): void
    {
        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            return;
        }
        try {
            Mail::raw($body, fn ($m) => $m->to($c->contact_email)->subject($subject));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
