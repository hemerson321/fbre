<?php

namespace App\Http\Controllers;

use App\Models\AutoLink;
use App\Models\Cobranca;
use App\Models\Conversa;
use App\Models\Embarcacao;
use App\Models\PagamentoApi;
use App\Models\Rota;
use App\Models\TabelaPreco;
use App\Services\Atendimento;
use App\Services\MercadoPago;
use App\Services\Vagas;
use App\Support\Tenant;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * AUTOATENDIMENTO — o operador manda um link no WhatsApp; o cliente se cadastra sozinho
 * numa página simples (celular), escolhe poltrona (sem duplicar) e paga por PIX.
 * Reaproveita a MESMA venda do agente (conversa.contexto['venda']) e o mesmo pipeline de
 * pagamento (Cobranca + webhook + ConfirmaPagamento). SEM IA.
 */
class AutoatendimentoController extends Controller
{
    public function __construct(protected Vagas $vagas, protected MercadoPago $mp, protected Atendimento $atendimento) {}

    // ---------- OPERADOR: gera e manda o link ----------
    public function gerar(Request $r, Conversa $conversa)
    {
        abort_unless($conversa->empresa_id === Tenant::id(), 404);
        $empresa = Tenant::empresa();
        if (! $empresa?->config('autoatend_ativo')) {
            return response()->json(['ok' => false, 'erro' => 'Ative o autoatendimento em Administração → Empresa.'], 422);
        }
        $pix = in_array($r->input('pix'), ['dinamico', 'estatico'], true)
            ? $r->input('pix') : $empresa->config('autoatend_pix', 'dinamico');

        $link = AutoLink::create([
            'empresa_id' => $empresa->id,
            'token' => AutoLink::gerarToken(),
            'conversa_id' => $conversa->id,
            'whatsapp_conexao_id' => $conversa->whatsapp_conexao_id,
            'cliente_telefone' => $conversa->cliente_telefone,
            'cliente_nome' => $conversa->cliente_nome,
            'pix_tipo' => $pix,
            'status' => 'enviado',
            'criado_por' => auth()->id(),
        ]);

        $url = route('auto.form', ['token' => $link->token]);
        $msg = "Para você mesmo cadastrar sua passagem é só tocar no link abaixo 👇 (é rapidinho, pelo celular):\n".$url;
        try {
            $this->atendimento->registrarSaida($conversa, $msg, 'humano', auth()->id(), auth()->user()?->name);
        } catch (\Throwable $e) {
            Log::warning('auto.gerar registrarSaida: '.$e->getMessage());
        }

        return response()->json(['ok' => true, 'url' => $url, 'status' => $link->statusLabel()]);
    }

    // ---------- PÚBLICO ----------
    protected function link(string $token): AutoLink
    {
        $link = AutoLink::withoutGlobalScopes()->where('token', $token)->first();
        abort_unless($link, 404);
        Tenant::set($link->empresa_id);

        return $link;
    }

    /** Link ainda vale? (não pago/cancelado/expirado e dentro da validade em horas). */
    protected function linkAtivo(AutoLink $link): bool
    {
        if (in_array($link->status, ['pago', 'cancelado', 'expirado'], true)) return false;
        $horas = max(1, (int) (Tenant::empresa()?->config('autoatend_link_horas', 1)));
        if ($link->created_at && $link->created_at->copy()->addHours($horas)->isPast()) {
            try { $link->forceFill(['status' => 'expirado'])->save(); } catch (\Throwable $e) {}
            return false;
        }

        return true;
    }

    public function form(string $token)
    {
        $link = $this->link($token);
        $empresa = Tenant::empresa();
        if (! $this->linkAtivo($link)) {
            return view('publico.auto-fim', ['empresa' => $empresa, 'link' => $link]);
        }

        return view('publico.autoatendimento', [
            'empresa' => $empresa,
            'link' => $link,
            'trechos' => $this->trechos(),
        ]);
    }

    /** Monta origem→destino→transportes(datas, preço) a partir das rotas ativas. */
    protected function trechos(): array
    {
        $usaTaxa = (bool) (Tenant::empresa()?->config('usa_taxa_embarque'));
        $rotas = Rota::where('ativo', true)->whereNotNull('embarcacao_id')
            ->with(['paradas' => fn ($q) => $q->orderBy('ordem'), 'embarcacao:id,nome,usa_poltrona'])->get();

        $mapa = []; // "origem|destino" => dados
        foreach ($rotas as $rota) {
            $paradas = $rota->paradas->values();
            $emb = $rota->embarcacao;
            if (! $emb) continue;
            for ($i = 0; $i < $paradas->count(); $i++) {
                for ($j = $i + 1; $j < $paradas->count(); $j++) {
                    $o = (string) $paradas[$i]->localidade;
                    $d = (string) $paradas[$j]->localidade;
                    if ($o === '' || $d === '') continue;
                    $pre = TabelaPreco::para($o, $d);
                    $valor = $pre ? (float) $pre->passagem + ($usaTaxa ? (float) $pre->taxa_embarque : 0) : 0.0;
                    $datas = $this->proximasDatas($paradas[$i]->dia_semana, $paradas[$i]->hora);
                    $key = $o.'|'.$d;
                    if (! isset($mapa[$key])) $mapa[$key] = ['origem' => $o, 'destino' => $d, 'transportes' => []];
                    $mapa[$key]['transportes'][] = [
                        'id' => $emb->id,
                        'nome' => $emb->nome,
                        'poltrona' => (bool) $emb->usa_poltrona,
                        'preco' => $valor,
                        'hora' => $paradas[$i]->hora ? substr((string) $paradas[$i]->hora, 0, 5) : null,
                        'datas' => $datas,
                    ];
                }
            }
        }

        return array_values($mapa);
    }

    /** Próximas datas (ISO + rótulo) do dia-da-semana da parada, nos próximos 2 meses. */
    protected function proximasDatas(?int $dia, ?string $hora): array
    {
        if ($dia === null) return [];
        $diasCurto = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
        $hh = $hora ? substr($hora, 0, 5) : null;
        $out = [];
        $d = now()->startOfDay();
        $limite = now()->startOfDay()->addMonths(2);
        while ($d->lte($limite) && count($out) < 8) {
            if ($d->dayOfWeek === (int) $dia) {
                $passou = $d->isToday() && $hh && now()->format('H:i') >= $hh;
                if (! $passou) {
                    $out[] = ['iso' => $d->format('Y-m-d'), 'label' => $diasCurto[$dia].' '.$d->format('d/m/Y')];
                }
            }
            $d->addDay();
        }

        return $out;
    }

    /** Mapa de poltronas (livres/ocupadas) pro trecho/data/lancha. */
    public function poltronas(Request $r, string $token)
    {
        $link = $this->link($token);
        if (! $this->linkAtivo($link)) return response()->json(['ok' => false, 'erro' => 'Este link não é mais válido.'], 410);
        $data = $r->input('data') ? Carbon::parse($r->input('data')) : null;
        $lancha = trim((string) $r->input('lancha')) ?: null;
        try {
            $mapa = $this->vagas->mapaLivre(
                (string) $r->input('origem'),
                (string) $r->input('destino'),
                $data, $lancha, (int) $link->conversa_id
            );
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'erro' => 'não achei o mapa']);
        }

        return response()->json(['ok' => true, 'mapa' => $mapa]);
    }

    // ---------- PÚBLICO: finaliza o cadastro ----------
    public function finalizar(Request $r, string $token)
    {
        $link = $this->link($token);
        $empresa = Tenant::empresa();
        if (! $this->linkAtivo($link)) {
            return response()->json(['ok' => false, 'erro' => 'Este link não é mais válido (já usado ou expirado).'], 410);
        }
        $data = $r->validate([
            'origem' => 'required|string',
            'destino' => 'required|string',
            'data' => 'required|date',
            'lancha' => 'nullable|string',
            'passageiros' => 'required|array|min:1',
            'passageiros.*.nome' => 'required|string|max:120',
            'passageiros.*.cpf' => 'required|string|max:25',
            'passageiros.*.nascimento' => 'required|date',
            'passageiros.*.poltrona' => 'nullable|string|max:10',
        ]);

        $origem = $this->vagas->canon($data['origem']);
        $destino = $this->vagas->canon($data['destino']);
        $dataV = Carbon::parse($data['data']);
        $lancha = trim((string) ($data['lancha'] ?? '')) ?: null;
        $conv = $link->conversa;
        if (! $conv) return response()->json(['ok' => false, 'erro' => 'Atendimento não encontrado.'], 422);

        // resolve viagem/embarcacao
        $viag = $this->vagas->resolver($origem, $destino, $dataV, $lancha);
        $emb = $viag['embarcacao'];
        $usaPol = $emb && $emb->usa_poltrona;

        $n = count($data['passageiros']);
        $clientePol = (bool) $empresa->config('autoatend_cliente_poltrona', true);
        $holdMin = max(5, (int) $empresa->config('autoatend_hold_min', 30));

        // poltronas (sem duplicar) — mesma trava do sistema
        $pedidas = [];
        foreach ($data['passageiros'] as $px) {
            $p = trim((string) ($px['poltrona'] ?? ''));
            if ($p !== '') $pedidas[] = $p;
        }
        if ($usaPol && $clientePol) {
            if (count(array_unique($pedidas)) !== count($pedidas)) {
                return response()->json(['ok' => false, 'erro' => 'Tem poltrona repetida entre os passageiros.'], 422);
            }
            if (count($pedidas) !== $n) {
                return response()->json(['ok' => false, 'erro' => 'Escolha a poltrona de cada passageiro.'], 422);
            }
            $res = $this->vagas->atribuirEspecificas($origem, $destino, $dataV, $pedidas, (int) $conv->id, $lancha);
            $pegou = $res['seats'] ?? [];
            if (empty($res['ok']) || count($pegou) !== count($pedidas)) {
                $ocup = implode(', ', (array) ($res['ocupadas'] ?? []));
                $msg = $ocup !== '' ? 'Estas poltronas já foram ocupadas: '.$ocup.'. Escolha outras.' : 'Não consegui reservar as poltronas. Escolha outras.';
                return response()->json(['ok' => false, 'erro' => $msg], 422);
            }
        } elseif ($usaPol && ! $clientePol) {
            // cliente não escolhe: o sistema reserva automaticamente (o operador pode trocar depois)
            $auto = $this->vagas->atribuir($origem, $destino, $dataV, 'janela', $n, (int) $conv->id, $lancha);
            $pedidas = array_values((array) ($auto['seats'] ?? []));
        }
        if ($usaPol && $pedidas) {
            try { $this->vagas->renovarConversa((int) $conv->id, $link->pix_tipo === 'estatico' ? $holdMin : 30); } catch (\Throwable $e) {}
        }

        // preço
        $usaTaxa = (bool) $empresa->config('usa_taxa_embarque');
        $pre = TabelaPreco::para($origem, $destino);
        $unit = $pre ? (float) $pre->passagem + ($usaTaxa ? (float) $pre->taxa_embarque : 0) : 0.0;
        $total = round($unit * $n, 2);

        // grava a MESMA "venda" que o agente usa (o pipeline de emissão lê daqui)
        $passageiros = array_map(fn ($px) => [
            'nome' => trim((string) $px['nome']),
            'documento' => trim((string) ($px['cpf'] ?? '')) ?: null,
            'nascimento' => trim((string) ($px['nascimento'] ?? '')) ?: null,
        ], $data['passageiros']);

        $ctx = $conv->contexto ?? [];
        $ctx['venda'] = [
            'origem' => $origem, 'destino' => $destino,
            'data' => $dataV->format('Y-m-d'),
            'lancha' => $lancha,
            'passageiros' => $passageiros,
        ];
        $ctx['poltronas_agente'] = $pedidas;
        $ctx['auto_link_id'] = $link->id;
        $conv->forceFill(['contexto' => $ctx])->save();

        $link->forceFill([
            'dados' => $ctx['venda'] + ['poltronas' => $pedidas, 'total' => $total],
        ])->save();

        // ---- PIX DINÂMICO: cria cobrança e manda o PIX; o webhook emite e envia a passagem ----
        if ($link->pix_tipo === 'dinamico') {
            $api = PagamentoApi::where('empresa_id', $empresa->id)->where('ativo', true)->first();
            if (! $api || $total <= 0) {
                // sem API de PIX: cai pro modo estático (pede comprovante)
                return $this->finalizarEstatico($link, $conv, $total, $pedidas);
            }
            $desc = 'Passagem '.$origem.' › '.$destino;
            $res = $this->mp->cobrarPix($api, $total, $desc, ['nome' => $conv->cliente_nome, 'telefone' => $conv->cliente_telefone]);
            if (empty($res['ok'])) {
                Log::warning('auto PIX falhou: '.($res['erro'] ?? '?'));
                return $this->finalizarEstatico($link, $conv, $total, $pedidas);
            }
            $cob = Cobranca::create([
                'empresa_id' => $empresa->id,
                'pagamento_api_id' => $api->id,
                'modulo' => $conv->modulo ?? 'passagem',
                'referencia_tipo' => Conversa::class,
                'referencia_id' => $conv->id,
                'provider' => 'mercadopago',
                'provider_payment_id' => $res['payment_id'] ?? null,
                'valor' => $total,
                'status' => 'pendente',
                'qr_copia_cola' => $res['copia_cola'] ?? null,
                'qr_base64' => $res['qr_base64'] ?? null,
                'ticket_url' => $res['ticket_url'] ?? null,
                'cliente_nome' => $conv->cliente_nome,
                'cliente_telefone' => $conv->cliente_telefone,
            ]);
            $conv->forceFill(['funil' => 'aguardando_pagamento'])->save();
            $link->forceFill(['status' => 'cadastro', 'cobranca_id' => $cob->id])->save();

            $copia = $res['copia_cola'] ?? '';
            try {
                $this->atendimento->registrarSaida($conv, "✅ Cadastro recebido! Para garantir, pague os R$ ".number_format($total, 2, ',', '.')." no PIX copia e cola abaixo. Assim que o pagamento cair, sua passagem chega aqui automaticamente. 😉", 'humano', null, 'Sistema');
                if ($copia !== '') $this->atendimento->registrarSaida($conv, $copia, 'humano', null, 'Sistema');
            } catch (\Throwable $e) {
            }

            return response()->json(['ok' => true, 'modo' => 'dinamico', 'copia_cola' => $copia, 'qr_base64' => $res['qr_base64'] ?? null, 'total' => $total]);
        }

        // ---- PIX ESTÁTICO: reserva por X min e pede o comprovante ----
        return $this->finalizarEstatico($link, $conv, $total, $pedidas);
    }

    protected function finalizarEstatico(AutoLink $link, Conversa $conv, float $total, array $pedidas)
    {
        $empresa = Tenant::empresa();
        $min = max(5, (int) $empresa->config('autoatend_hold_min', 30));
        if ($pedidas) {
            try {
                $this->vagas->renovarConversa((int) $conv->id, $min);
            } catch (\Throwable $e) {
            }
        }
        $link->forceFill([
            'status' => 'aguardando',
            'expira_em' => now()->addMinutes($min),
        ])->save();
        $conv->forceFill(['funil' => 'aguardando_pagamento'])->save();

        $pixChave = trim((string) ($empresa->pix ?? ''));
        try {
            $this->atendimento->registrarSaida(
                $conv,
                "✅ Cadastro finalizado! Estamos aguardando o seu *comprovante de pagamento*.\n".
                ($pixChave !== '' ? "PIX: {$pixChave}\n" : '').
                "Sua poltrona fica reservada por {$min} minutos. É só pagar e mandar o comprovante aqui neste WhatsApp que um atendente confirma sua passagem. 🙏",
                'humano', null, 'Sistema'
            );
        } catch (\Throwable $e) {
        }

        return response()->json(['ok' => true, 'modo' => 'estatico', 'pix' => $pixChave, 'total' => $total, 'minutos' => $min]);
    }
}
