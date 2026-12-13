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
<h1>{{ $receipt ? 'Reçu de règlement' : 'Facture' }} {{ $i->number }}</h1>
<div class="muted">Période du {{ $i->period_start->format('d/m/Y') }} au {{ $i->period_end->format('d/m/Y') }} · Échéance {{ $i->due_on->format('d/m/Y') }}</div>
@if($receipt)<p><span class="badge">Réglée le {{ $i->paid_at->format('d/m/Y') }} — référence {{ $i->payment_reference }}</span></p>@endif
<table class="box"><tr>
<td><strong>Émetteur</strong><br>{{ $i->issuer['name'] }}@if(!empty($i->issuer['trade_name'])) ({{ $i->issuer['trade_name'] }})@endif<br>
@if(!empty($i->issuer['registration_number']))RCCM {{ $i->issuer['registration_number'] }}<br>@endif
@if(!empty($i->issuer['tax_id']))Identifiant fiscal {{ $i->issuer['tax_id'] }}<br>@endif
{{ $i->issuer['city'] ?? '' }}<br>{{ $i->issuer['email'] ?? '' }}</td>
<td><strong>Client</strong><br>{{ $i->billing['name'] }}<br>{{ $i->billing['address'] }}<br>
@if(!empty($i->billing['tax_id']))Identifiant fiscal {{ $i->billing['tax_id'] }}<br>@endif
{{ $i->billing['contact'] }} · {{ $i->billing['email'] }}</td>
</tr></table>
<table><thead><tr><th>Désignation</th><th class="right">Colis</th><th class="right">Montant F CFA</th></tr></thead><tbody>
@foreach($i->lines as $l)<tr><td>{{ $l['label'] }}</td><td class="right">{{ $l['count'] }}</td><td class="right">{{ number_format($l['amount_xof'], 0, ',', ' ') }}</td></tr>@endforeach
<tr><td colspan="2" class="right">Taxe</td><td class="right">Aucune taxe configurée</td></tr>
<tr><td colspan="2" class="right total">Total</td><td class="right total">{{ number_format($i->amount_xof, 0, ',', ' ') }} F CFA</td></tr>
</tbody></table>
<p class="muted">Frais de livraison uniquement. Les montants encaissés pour votre compte (COD) font l'objet de reversements distincts.</p>
</body></html>
