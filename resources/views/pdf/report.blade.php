<!doctype html>
<html lang="fr"><head><meta charset="utf-8">
<style>
body{font-family:DejaVu Sans,sans-serif;font-size:11px;color:#2b1d2b}
h1{font-size:18px;color:#4A1640;margin:0 0 4px}
.muted{color:#6b5b6b}
table{width:100%;border-collapse:collapse;margin-top:10px}
th,td{border-bottom:1px solid #e6dbe3;padding:5px;text-align:left}
th{background:#F1EBF0}
.right{text-align:right}
.kpi td{border:none;padding:6px 10px 6px 0}
.kpi strong{font-size:15px}
</style></head><body>
<h1>Rapport d'activité — {{ $company }}</h1>
<div class="muted">Période du {{ \Carbon\Carbon::parse($d['period']['from'])->format('d/m/Y') }} au {{ \Carbon\Carbon::parse($d['period']['to'])->format('d/m/Y') }}
@if($d['period']['zone']) · Zone {{ $d['period']['zone'] }} @endif @if($d['period']['service']) · Service {{ $d['period']['service'] }} @endif
· Généré le {{ $generated->format('d/m/Y H:i') }} GMT</div>
<table class="kpi"><tr>
<td>Commandes<br><strong>{{ number_format($d['kpis']['orders'], 0, ',', ' ') }}</strong></td>
<td>Revenus (transport)<br><strong>{{ number_format($d['kpis']['revenue_xof'], 0, ',', ' ') }} F CFA</strong></td>
<td>Ponctualité<br><strong>{{ $d['kpis']['punctuality'] === null ? '—' : str_replace('.', ',', $d['kpis']['punctuality']).' %' }}</strong></td>
<td>Taux d'échec<br><strong>{{ $d['kpis']['failure_rate'] === null ? '—' : str_replace('.', ',', $d['kpis']['failure_rate']).' %' }}</strong></td>
</tr></table>
<h3>Définitions</h3>
<ul>@foreach($d['definitions'] as $k => $v)<li>{{ $v }}</li>@endforeach</ul>
<h3>Détail quotidien</h3>
@if(empty($d['daily']))<p class="muted">Aucune donnée sur la période.</p>@else
<table><thead><tr><th>Jour</th><th class="right">Commandes</th><th class="right">Livrées</th><th class="right">Revenus F CFA</th></tr></thead><tbody>
@foreach($d['daily'] as $row)<tr><td>{{ \Carbon\Carbon::parse($row['day'])->format('d/m/Y') }}</td><td class="right">{{ $row['orders'] }}</td><td class="right">{{ $row['delivered'] }}</td><td class="right">{{ number_format($row['revenue_xof'], 0, ',', ' ') }}</td></tr>@endforeach
</tbody></table>@endif
</body></html>
