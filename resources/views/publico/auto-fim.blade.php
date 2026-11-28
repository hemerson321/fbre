<!doctype html><html lang="pt-BR"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<title>{{ $empresa->nomeExibicao() }}</title>
@php $cor=$empresa->cor_primaria ?: '#0b1a33'; @endphp
<style>body{margin:0;font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;background:#f7f9fc;color:#111}
.box{max-width:420px;margin:0 auto;padding:40px 20px;text-align:center}
.ic{width:72px;height:72px;border-radius:50%;background:{{ $cor }};color:#fff;font-size:34px;display:flex;align-items:center;justify-content:center;margin:0 auto 14px}
h1{font-size:19px}.muted{color:#667;font-size:14px;line-height:1.5}</style></head>
<body><div class="box">
  @php $pago = $link->status==='pago'; $exp = $link->status==='expirado'; @endphp
  <div class="ic">{{ $pago ? '✅' : ($exp ? '⏰' : '🔗') }}</div>
  <h1>{{ $pago ? 'Passagem confirmada!' : ($exp ? 'O link expirou' : 'Este link não está mais disponível') }}</h1>
  <p class="muted">{{ $pago ? 'Seu pagamento foi confirmado e a passagem foi enviada no seu WhatsApp.' : 'Fale com o atendimento no WhatsApp para gerar um novo link de cadastro.' }}</p>
</div></body></html>
