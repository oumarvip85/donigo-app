<!doctype html>
<html lang="fr"><head><meta charset="utf-8">
<style>body{font-family:DejaVu Sans,sans-serif;font-size:11px;color:#2b1d2b}h1{font-size:18px;color:#4A1640}table{width:100%;border-collapse:collapse}td{border-bottom:1px solid #e6dbe3;padding:6px}.right{text-align:right}</style>
</head><body>
@include('pdf._logo')
<h1>Reçu de reversement {{ $p->reference }}</h1>
<table>
<tr><td>Transporteur</td><td class="right">{{ $carrier->legal_name }} ({{ $carrier->trade_name }})</td></tr>
<tr><td>Bénéficiaire</td><td class="right">{{ $org->name }} — {{ $l->beneficiary_masked }}</td></tr>
<tr><td>Encaissements inclus</td><td class="right">{{ $l->items }}</td></tr>
<tr><td>Montant brut</td><td class="right">{{ number_format($l->gross_xof, 0, ',', ' ') }} F CFA</td></tr>
<tr><td>Frais COD</td><td class="right">{{ number_format($l->fees_xof, 0, ',', ' ') }} F CFA</td></tr>
<tr><td><strong>Net versé</strong></td><td class="right"><strong>{{ number_format($l->net_xof, 0, ',', ' ') }} F CFA</strong></td></tr>
<tr><td>Date de versement</td><td class="right">{{ $p->paid_at->format('d/m/Y H:i') }} GMT</td></tr>
<tr><td>Référence de paiement</td><td class="right">{{ $p->proof_reference }}</td></tr>
</table>
</body></html>
