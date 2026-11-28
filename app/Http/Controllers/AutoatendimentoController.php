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
            \App\Services\WhatsApp::$semPreview = true; // só o link, sem foto/prévia
            $this->atendimento->registrarSaida($conversa, $msg, 'humano', auth()->id(), auth()->user()?->name);
        } catch (\Throwable $e) {
            Log::warning('auto.gerar registrarSaida: '.$e->getMessage());
        } finally {
            \App\Services\WhatsApp::$semPreview = false;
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
        $horas = max(1, (int) $empresa->config('autoatend_link_horas', 1));
        $expiraEm = $link->created_at ? $link->created_at->copy()->addHours($horas) : null;

        // se o cadastro já foi feito, reabrir o link vai direto pro pagamento
        $retomar = in_array($link->status, ['cadastro', 'aguardando'], true) ? $this->retomarPagamento($link) : null;

        return view('publico.autoatendimento', [
            'empresa' => $empresa,
            'link' => $link,
            'trechos' => $retomar ? [] : $this->trechos(),
            'retomar' => $retomar,
            'expira_em' => $expiraEm?->toIso8601String(),
        ]);
    }

    /** Monta de novo a tela de pagamento (quando o cliente reabre o link já cadastrado). */
    protected function retomarPagamento(AutoLink $link): ?array
    {
        $empresa = Tenant::empresa();
        $d = $link->dados ?? [];
        $total = (float) ($d['total'] ?? 0);
        $resumo = [
            'origem' => $d['origem'] ?? '', 'destino' => $d['destino'] ?? '',
            'data' => $d['data'] ?? '', 'lancha' => $d['lancha'] ?? '',
            'pax' => count($d['passageiros'] ?? []), 'poltronas' => $d['poltronas'] ?? [],
        ];
        if ($link->pix_tipo === 'estatico' || $link->status === 'aguardando') {
            $pixChave = trim((string) ($empresa->pix ?? ''));
            $copia = $pixChave !== '' ? $this->pixCopiaCola($pixChave, (string) $empresa->nomeExibicao(), (string) ($empresa->cidade ?? ''), $total, $link->token) : '';
            $qr = null;
            try { if ($copia !== '' && class_exists(\chillerlan\QRCode\QRCode::class)) $qr = (new \chillerlan\QRCode\QRCode())->render($copia); } catch (\Throwable $e) {}
            $min = $link->expira_em ? max(0, (int) ceil(now()->diffInSeconds($link->expira_em, false) / 60)) : 0;
            return ['modo' => 'estatico', 'copia_cola' => $copia, 'qr' => $qr, 'pix' => $pixChave, 'total' => $total, 'minutos' => $min, 'resumo' => $resumo];
        }
        $cob = $link->cobranca_id ? \App\Models\Cobranca::find($link->cobranca_id) : null;
        return ['modo' => 'dinamico', 'copia_cola' => $cob?->qr_copia_cola ?? '', 'qr_base64' => $cob?->qr_base64 ?? null, 'total' => $total, 'resumo' => $resumo];
    }

    /** Preço do passageiro NORMAL no trecho — MESMA fonte da venda do operador (TrechoPreco:
     *  tarifa+alimentação, ou integral se tarifa 0), com tabela_precos de fallback. +taxa se usar. */
    protected function precoNormal(string $o, string $d): float
    {
        $empresa = Tenant::empresa();
        $usaTaxa = (bool) $empresa->config('usa_taxa_embarque', false);
        $usaAlim = (bool) $empresa->config('usa_alimentacao', true);
        $base = 0.0;
        $normal = \App\Models\TipoPassageiro::where('ativo', true)->where('eh_normal', true)->first();
        if ($normal) {
            $tp = \App\Models\TrechoPreco::where('ativo', true)->where('tipo_passageiro_id', $normal->id)
                ->where(function ($q) use ($o, $d) {
                    $q->where(fn ($x) => $x->where('origem', $o)->where('destino', $d))
                      ->orWhere(fn ($x) => $x->where('origem', $d)->where('destino', $o));
                })->first();
            if ($tp) {
                $tar = (float) $tp->tarifa; $alim = $usaAlim ? (float) $tp->alimentacao : 0.0; $integ = (float) $tp->integral;
                $base = $tar > 0 ? ($tar + $alim) : $integ;
            }
        }
        if ($base <= 0) {
            $pre = TabelaPreco::para($o, $d);
            $base = $pre ? (float) $pre->passagem : 0.0;
        }
        if ($usaTaxa) $base += \App\Models\TaxaEmbarque::para($o, $d);
        return round($base, 2);
    }

    /** Monta origem→destino→transportes(datas, preço). Preços em 1 query e cache curto (link abre rápido). */
    protected function trechos(): array
    {
        $empresa = Tenant::empresa();

        return \Illuminate\Support\Facades\Cache::remember('autoatend_trechos_'.($empresa?->id ?? 0), 120, function () use ($empresa) {
            $usaTaxa = (bool) ($empresa?->config('usa_taxa_embarque'));
            $usaAlim = (bool) ($empresa?->config('usa_alimentacao', true));
            // preço do NORMAL por trecho — mesma fonte da venda do operador (TrechoPreco)
            $trMap = [];
            $normal = \App\Models\TipoPassageiro::where('ativo', true)->where('eh_normal', true)->first();
            if ($normal) {
                foreach (\App\Models\TrechoPreco::where('ativo', true)->where('tipo_passageiro_id', $normal->id)->get(['origem', 'destino', 'tarifa', 'alimentacao', 'integral']) as $t) {
                    $tar = (float) $t->tarifa; $alim = $usaAlim ? (float) $t->alimentacao : 0.0; $integ = (float) $t->integral;
                    $trMap[mb_strtolower(trim((string) $t->origem).'|'.trim((string) $t->destino))] = $tar > 0 ? ($tar + $alim) : $integ;
                }
            }
            $taxaMap = [];
            if ($usaTaxa) {
                foreach (\App\Models\TaxaEmbarque::where('ativo', true)->get(['origem', 'destino', 'taxa']) as $tx) {
                    $taxaMap[mb_strtolower(trim((string) $tx->origem).'|'.trim((string) $tx->destino))] = (float) $tx->taxa;
                }
            }
            // fallback: tabela_precos (passagem base)
            $precos = [];
            foreach (TabelaPreco::where('ativo', true)->get(['origem', 'destino', 'passagem', 'taxa_embarque']) as $tp) {
                $precos[mb_strtolower(trim((string) $tp->origem).'|'.trim((string) $tp->destino))] = $tp;
            }
            $rotas = Rota::where('ativo', true)->whereNotNull('embarcacao_id')
                ->with(['paradas' => fn ($q) => $q->orderBy('ordem'), 'embarcacao:id,nome,usa_poltrona,regra_idade'])->get();

            $mapa = [];
            foreach ($rotas as $rota) {
                $paradas = $rota->paradas->values();
                $emb = $rota->embarcacao;
                if (! $emb) continue;
                $fixasDatas = null;
                $fixas = $rota->datasFixasAtivas();
                if ($fixas !== null) {
                    $fixasDatas = [];
                    $hoje = now()->toDateString();
                    $dc = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
                    foreach ($fixas as $iso) {
                        if ($iso < $hoje) continue;
                        $cc = \Carbon\Carbon::parse($iso);
                        $fixasDatas[] = ['iso' => $cc->format('Y-m-d'), 'label' => $dc[$cc->dayOfWeek].' '.$cc->format('d/m/Y')];
                    }
                }
                for ($i = 0; $i < $paradas->count(); $i++) {
                    for ($j = $i + 1; $j < $paradas->count(); $j++) {
                        $o = (string) $paradas[$i]->localidade;
                        $d = (string) $paradas[$j]->localidade;
                        if ($o === '' || $d === '') continue;
                        $ok = mb_strtolower(trim($o).'|'.trim($d)); $dk = mb_strtolower(trim($d).'|'.trim($o));
                        $base = $trMap[$ok] ?? $trMap[$dk] ?? null;
                        if ($base === null) {
                            $pre = $precos[$ok] ?? $precos[$dk] ?? null;
                            $base = $pre ? (float) $pre->passagem + ($usaTaxa ? (float) $pre->taxa_embarque : 0) : 0.0;
                        } else {
                            $base += $usaTaxa ? ($taxaMap[$ok] ?? $taxaMap[$dk] ?? 0.0) : 0.0;
                        }
                        $pl = \App\Services\PrecoPassageiro::paraLink($o, $d, $emb);
                        $valor = (float) ($pl['normal']['valor'] ?: round($base, 2));
                        if (! $pl['normal']['valor']) $pl['normal']['valor'] = $valor;
                        $datas = $fixasDatas ?? $this->proximasDatas($paradas[$i]->dia_semana, $paradas[$i]->hora);
                        $key = $o.'|'.$d;
                        if (! isset($mapa[$key])) $mapa[$key] = ['origem' => $o, 'destino' => $d, 'transportes' => []];
                        $mapa[$key]['transportes'][] = [
                            'id' => $emb->id,
                            'nome' => $emb->nome,
                            'poltrona' => (bool) $emb->usa_poltrona,
                            'preco' => $valor,
                            'tipos' => $pl['tipos'],
                            'normal' => $pl['normal'],
                            'hora' => $paradas[$i]->hora ? substr((string) $paradas[$i]->hora, 0, 5) : null,
                            'datas' => $datas,
                        ];
                    }
                }
            }

            return array_values($mapa);
        });
    }

    /** Próximas datas (ISO + rótulo) do dia-da-semana da parada, nos próximos 2 meses. */
    protected function proximasDatas(?int $dia, ?string $hora): array
    {
        if ($dia === null) return [];
        $diasCurto = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
        $hh = $hora ? substr($hora, 0, 5) : null;
        $out = [];
        $d = now()->startOfDay();
        $dias = max(1, (int) (Tenant::empresa()?->config('venda_antecedencia_dias', 30)));
        $limite = now()->startOfDay()->addDays($dias);
        while ($d->lte($limite) && count($out) < 12) {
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
            'passageiros.*.doc_tipo' => 'nullable|string|max:20',
            'passageiros.*.sexo' => 'nullable|in:M,F',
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
        } else {
            // cliente não escolhe poltrona: nada é reservado no link — o operador escolhe ao finalizar a venda
            $pedidas = [];
        }
        if ($usaPol && $pedidas) {
            try { $this->vagas->renovarConversa((int) $conv->id, $link->pix_tipo === 'estatico' ? $holdMin : 30); } catch (\Throwable $e) {}
        }

        // preço (mesma fonte da venda do operador — TrechoPreco, com tabela_precos de fallback)
        $embObj = \App\Models\Embarcacao::where('nome', (string) $lancha)->first();
        $tiposPax = []; $valoresPax = [];
        foreach (array_values($data['passageiros']) as $i => $px) {
            $tp = \App\Services\PrecoPassageiro::tipoPorIdade($px['nascimento'] ?? null, $embObj);
            $tiposPax[$i] = $tp;
            $valoresPax[$i] = \App\Services\PrecoPassageiro::valor($origem, $destino, $tp);
        }
        if (array_sum($valoresPax) <= 0) { // sem tabela por tipo: cai no preço normal de antes
            $unit = $this->precoNormal($origem, $destino);
            $valoresPax = array_fill(0, $n, $unit);
        }
        $total = round(array_sum($valoresPax), 2);

        // grava a MESMA "venda" que o agente usa (o pipeline de emissão lê daqui)
        $passageiros = array_map(fn ($px) => [
            'nome' => trim((string) $px['nome']),
            'documento' => trim((string) ($px['cpf'] ?? '')) ?: null,
            'doc_tipo' => trim((string) ($px['doc_tipo'] ?? '')) ?: null,
            'sexo' => in_array(($px['sexo'] ?? ''), ['M', 'F'], true) ? $px['sexo'] : null,
            'nascimento' => trim((string) ($px['nascimento'] ?? '')) ?: null,
        ], array_values($data['passageiros']));
        foreach ($passageiros as $i => $pxx) {
            $passageiros[$i]['tipo_id'] = $tiposPax[$i]?->id;
            $passageiros[$i]['tipo'] = $tiposPax[$i]?->nome;
            $passageiros[$i]['valor'] = $valoresPax[$i] ?? 0;
        }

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

        // resumo do que o cliente cadastrou (aparece na conversa pro atendente conferir)
        try {
            $linhasPax = [];
            foreach ($passageiros as $i => $px) {
                $doc = trim((string) ($px['doc_tipo'] ?? '').' '.(string) ($px['documento'] ?? ''));
                $nasc = ! empty($px['nascimento']) ? \Carbon\Carbon::parse($px['nascimento'])->format('d/m/Y') : '';
                $pol = $pedidas[$i] ?? '';
                $linhasPax[] = '• '.(($px['nome'] ?? '') ?: ('Passageiro '.($i + 1))).(! empty($px['tipo']) ? ' ('.$px['tipo'].(isset($px['valor']) ? ' · R$ '.number_format((float) $px['valor'], 2, ',', '.') : '').')' : '').($doc !== '' ? ' — '.$doc : '').($nasc !== '' ? ' · nasc '.$nasc : '').((($px['sexo'] ?? '') === 'M') ? ' · masc.' : ((($px['sexo'] ?? '') === 'F') ? ' · fem.' : '')).($pol ? ' · poltrona '.$pol : '');
            }
            $dataFmt = $dataV ? $dataV->format('d/m/Y') : '';
            $resumoCad = "📋 *Cadastro do cliente:*\n".$origem.' → '.$destino.($dataFmt !== '' ? ' · '.$dataFmt : '').($lancha ? "\nLancha: ".$lancha : '')."\n".implode("\n", $linhasPax)."\nTotal: R$ ".number_format($total, 2, ',', '.');
            $this->atendimento->registrarSaida($conv, $resumoCad, 'humano', null, 'Sistema');
        } catch (\Throwable $e) {}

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
        $copia = ''; $qr = null;
        if ($pixChave !== '') {
            $copia = $this->pixCopiaCola($pixChave, (string) $empresa->nomeExibicao(), (string) ($empresa->cidade ?? ''), $total, $link->token);
            try { if (class_exists(\chillerlan\QRCode\QRCode::class)) $qr = (new \chillerlan\QRCode\QRCode())->render($copia); } catch (\Throwable $e) {}
        }
        try {
            $this->atendimento->registrarSaida(
                $conv,
                "✅ *Cadastro finalizado!* Para garantir sua passagem:\n".
                "1) Pague o PIX (código abaixo).\n".
                "2) Volte aqui no WhatsApp do atendimento e envie o *comprovante* de pagamento.\n\n".
                ($pedidas ? "Sua poltrona fica reservada por {$min} minutos. " : '')."Assim que recebermos o comprovante, um atendente confirma sua passagem. 🙏",
                'humano', null, 'Sistema'
            );
            if ($copia !== '') $this->atendimento->registrarSaida($conv, $copia, 'humano', null, 'Sistema');
            elseif ($pixChave !== '') $this->atendimento->registrarSaida($conv, 'PIX: '.$pixChave, 'humano', null, 'Sistema');
        } catch (\Throwable $e) {
        }

        return response()->json(['ok' => true, 'modo' => 'estatico', 'pix' => $pixChave, 'copia_cola' => $copia, 'qr' => $qr, 'total' => $total, 'minutos' => $min]);
    }

    /** Monta o PIX copia-e-cola (BR Code / EMV) estático a partir da chave da empresa. */
    protected function pixCopiaCola(string $chave, string $nome, string $cidade, float $valor = 0, string $txid = '***'): string
    {
        $semAcento = fn (string $x) => (string) (@iconv('UTF-8', 'ASCII//TRANSLIT', $x) ?: $x);
        $limpa = fn (string $x, int $n) => mb_substr(trim(preg_replace('/[^A-Za-z0-9 ]/', '', $semAcento($x))), 0, $n);
        $tlv = fn (string $id, string $v) => $id.str_pad((string) strlen($v), 2, '0', STR_PAD_LEFT).$v;

        $nome = strtoupper($limpa($nome, 25)) ?: 'RECEBEDOR';
        $cidade = strtoupper($limpa($cidade, 15)) ?: 'BRASIL';
        $txid = $limpa($txid, 25) ?: '***';

        $mai = $tlv('00', 'br.gov.bcb.pix').$tlv('01', trim($chave));
        $payload = $tlv('00', '01')
            .$tlv('26', $mai)
            .$tlv('52', '0000')
            .$tlv('53', '986')
            .($valor > 0 ? $tlv('54', number_format($valor, 2, '.', '')) : '')
            .$tlv('58', 'BR')
            .$tlv('59', $nome)
            .$tlv('60', $cidade)
            .$tlv('62', $tlv('05', $txid))
            .'6304';

        return $payload.$this->crc16($payload);
    }

    protected function crc16(string $s): string
    {
        $crc = 0xFFFF;
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $crc ^= ord($s[$i]) << 8;
            for ($j = 0; $j < 8; $j++) {
                $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) : ($crc << 1);
                $crc &= 0xFFFF;
            }
        }

        return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
    }
}
