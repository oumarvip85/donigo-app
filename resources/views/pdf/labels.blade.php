<!doctype html>
<html lang="fr"><head><meta charset="utf-8">
<style>
@page{margin:14px}
body{font-family:DejaVu Sans,sans-serif;font-size:10px;color:#1a1a1a;margin:0}
.label{page-break-after:always;border:2px solid #1a1a1a;border-radius:6px;padding:10px;height:372px}
.label:last-child{page-break-after:auto}
.top{border-bottom:1px solid #1a1a1a;padding-bottom:6px;margin-bottom:6px}
.ref{font-size:18px;font-weight:bold;letter-spacing:1px}
.code{font-family:DejaVu Sans Mono,monospace;font-size:11px;letter-spacing:2px}
table.qr{border-collapse:collapse;margin:6px auto}
table.qr td{width:3.6px;height:3.6px;padding:0;border:0}
td.on{background:#000}
.k{color:#555;font-size:8px;text-transform:uppercase;letter-spacing:.5px;margin-top:5px}
.v{font-size:11px;font-weight:bold}
.warn{margin-top:6px;border:1px dashed #1a1a1a;padding:4px;font-size:9px}
</style></head><body>
@foreach($labels as $l)
@php($s = $l['s'])
<div class="label">
  <div class="top"><div class="ref">{{ $s->reference }}</div><div>{{ $l['carrier'] }} · {{ $s->service }}@if($l['template']) · {{ $l['template'] }}@endif @if($s->weight_g) · {{ number_format($s->weight_g / 1000, 1, ',', ' ') }} kg @endif</div></div>
  <table class="qr" aria-label="QR">@foreach($l['qr'] as $row)<tr>@foreach($row as $on)<td class="{{ $on ? 'on' : '' }}"></td>@endforeach</tr>@endforeach</table>
  <div style="text-align:center" class="code">{{ $s->label_code }}</div>
  <div class="k">Destinataire</div><div class="v">{{ $s->recipient_name }}</div>
  <div>{{ $s->destination_label }} — {{ $s->destination_commune }}</div>
  <div class="k">Expéditeur</div><div>{{ $org->name }} — {{ $s->origin_label }}</div>
  @if($s->cod_amount_xof > 0)<div class="warn">À ENCAISSER À LA REMISE : {{ number_format($s->cod_amount_xof, 0, ',', ' ') }} F CFA</div>@endif
  <div class="warn">Manipuler avec précaution. Le code ci-dessus est l'identifiant du colis : il ne contient aucune donnée personnelle.</div>
</div>
@endforeach
</body></html>
