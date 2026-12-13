<!doctype html>
<html lang="fr"><head><meta charset="utf-8">
<style>
body{font-family:DejaVu Sans,sans-serif;font-size:11px;color:#2b1d2b}
h1{font-size:18px;color:#4A1640;margin:0 0 4px}
.muted{color:#6b5b6b}
table{width:100%;border-collapse:collapse;margin-top:10px}
th,td{border-bottom:1px solid #e6dbe3;padding:6px;text-align:left;vertical-align:top}
th{background:#F1EBF0}
.right{text-align:right}
.box td{border:none;width:50%}
.total{font-size:15px;font-weight:bold}
.badge{display:inline-block;padding:2px 8px;border-radius:8px;background:#e8f6ee;color:#14623a}
</style></head><body>
@include('pdf._logo')
@php($modes = ['cash_pickup' => 'Espèces remises au livreur à la collecte', 'cash_delivery' => 'Espèces remises au livreur à la livraison', 'prepaid' => 'Paiement avant expédition'])
<h1>Reçu de course {{ $s->reference }}</h1>
<div class="muted">Demande {{ $q->reference }} · émis le {{ now()->timezone('Africa/Abidjan')->format('d/m/Y H:i') }} (heure d'Abidjan)</div>
<p><span class="badge">Réglé{{ $s->snapshot['payment_mode'] ?? null ? ' — '.($modes[$s->snapshot['payment_mode']] ?? '') : '' }}</span></p>
<table class="box"><tr>
<td><strong>Prestataire</strong><br>{{ $c?->user?->name ?? 'Livreur' }}<br>
@if($c?->company && $c->company->source !== 'platform'){{ $c->company->legal_name ?: $c->company->trade_name }}<br>@else Livreur indépendant du réseau Donigo<br>@endif
Mise en relation : Donigo</td>
<td><strong>Payeur</strong><br>{{ $payer->name }}<br>{{ $payer->email }}</td>
</tr></table>
<table><thead><tr><th>Désignation</th><th class="right">Montant F CFA</th></tr></thead><tbody>
<tr><td>Course {{ $s->origin_commune }} – {{ $s->destination_commune }}<br><span class="muted">Collecte : {{ $s->origin_label }} · Remise : {{ $s->destination_label }}@if($s->delivered_at) · livré le {{ $s->delivered_at->timezone('Africa/Abidjan')->format('d/m/Y H:i') }}@endif</span></td><td class="right">{{ number_format($s->price_xof, 0, ',', ' ') }}</td></tr>
<tr><td class="right">Taxe</td><td class="right">Aucune taxe configurée</td></tr>
<tr><td class="right total">Total réglé</td><td class="right total">{{ number_format($s->paid_xof ?? $s->price_xof, 0, ',', ' ') }} F CFA</td></tr>
</tbody></table>
<p class="muted">Prix convenu entre l'expéditeur et le livreur sur la place de marché Donigo. Document récapitulatif de la course ; il ne remplace pas une facture fiscale.</p>
</body></html>
