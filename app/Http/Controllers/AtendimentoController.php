<?php

namespace App\Http\Controllers;

use App\Models\Conversa;
use App\Services\Atendimento;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Caixa de atendimento do WhatsApp (humano). O agente IA entra na próxima etapa.
 */
class AtendimentoController extends Controller
{
    /** Restringe a consulta às conversas da TELA de atendimento em que o usuário está. */
    protected function naTela($q)
    {
        return \App\Models\AtendTela::filtrar($q, \App\Models\AtendTela::atualId(auth()->user()), Tenant::id());
    }

    public function index(Request $request)
    {
        if ($request->has('tela')) \App\Models\AtendTela::escolher(auth()->user(), (int) $request->query('tela'));
        $filtro = $request->query('status', 'ativas');
        $q = $this->naTela(Conversa::query()->with('atendente'));
        $q = match ($filtro) {
            'aguardando' => $q->where('status', 'aguardando'),
            'humano'     => $q->where('status', 'humano'),
            'fechadas'   => $q->where('status', 'fechada'),
            default      => $q->where('status', '!=', 'fechada'),
        };
        $conversas = $q->orderByRaw('COALESCE(ultima_msg_em, created_at) desc')->limit(100)->get();

        return view('atendimento.index', [
            'conversas' => $conversas,
            'filtro' => $filtro,
            'aguardando' => $this->naTela(Conversa::where('status', 'aguardando'))->count(),
            'precisaHumano' => $this->precisaHumanoCount(),
            'conversa' => null,
            'vendaResumo' => null,
        ]);
    }

    public function show(Request $request, Conversa $conversa)
    {
        abort_unless($conversa->empresa_id === Tenant::id(), 404);
        // a conversa pertence a uma tela: só entra quem atende nela, e a lista ao lado passa a ser a dessa tela
        $telaConv = \App\Models\AtendTela::daConversa($conversa);
        abort_if($telaConv && ! $telaConv->permite(auth()->user()), 403, 'Você não atende na tela "'.($telaConv->nome ?? '').'".');
        \App\Models\AtendTela::escolher(auth()->user(), (int) ($telaConv->id ?? 0));
        $conversa->update(['nao_lidas' => 0]);
        $conversa->load('mensagens.autor', 'atendente');

        $lista = $this->naTela(Conversa::where('status', '!=', 'fechada'))
            ->orderByRaw('COALESCE(ultima_msg_em, created_at) desc')->limit(100)->get();

        // dados da venda embutida na aba Vender (mesmo formulário do operador, sem iframe)
        $vendaInline = [];
        try {
            $pend = \App\Models\AutoLink::where('conversa_id', $conversa->id)->whereIn('status', ['aguardando', 'cadastro'])->orderByDesc('id')->get();
            $preAuto = $pend->first(fn ($a) => ! empty($a->dados['passageiros'] ?? [])) ?: $pend->first();
            if ($preAuto) $request->merge(['pre' => $preAuto->id]);
            $vendaInline = app(\App\Http\Controllers\PassagemController::class)->dadosFormVenda($request);
        } catch (\Throwable $e) { $vendaInline = []; }

        $ctxV = $conversa->contexto ?? [];
        $temPre = isset($pend) && $pend->contains(fn ($a) => ! empty($a->dados['passageiros'] ?? []));
        $podeVender = $temPre || empty($ctxV['venda_concluida_em']) || ! empty($ctxV['venda']);

        return view('atendimento.index', array_merge($vendaInline, [
            'vendaInlineOk' => ! empty($vendaInline),
            'podeVender' => $podeVender,
            'conversas' => $lista,
            'filtro' => 'ativas',
            'aguardando' => $this->naTela(Conversa::where('status', 'aguardando'))->count(),
            'precisaHumano' => $this->precisaHumanoCount(),
            'conversa' => $conversa,
            'vendaResumo' => $this->resumoVenda($conversa),
            'respostas' => \App\Models\AtendResposta::where('ativo', true)->orderBy('ordem')->orderBy('titulo')->get(),
            'etiquetasTodas' => \App\Models\AtendEtiqueta::orderBy('nome')->get(),
            'agendadasConv' => \App\Models\AtendAgendada::where('conversa_id', $conversa->id)->where('status', 'pendente')->orderBy('enviar_em')->get(),
            'autoLinks' => \App\Models\AutoLink::where('conversa_id', $conversa->id)->orderByDesc('id')->limit(5)->get(),
            'histVendas' => (function () use ($conversa) {
                $fone = preg_replace('/\D/', '', (string) $conversa->cliente_telefone);
                $f8 = $fone !== '' ? substr($fone, -8) : '';
                if ($f8 === '') return collect();
                return \App\Models\Passagem::with('passageiros')->where('comprador_telefone', 'like', "%$f8%")->orderByDesc('id')->limit(40)->get();
            })(),
            'histLinks' => (function () use ($conversa) {
                $fone = preg_replace('/\D/', '', (string) $conversa->cliente_telefone);
                $f8 = $fone !== '' ? substr($fone, -8) : '';
                $q = \App\Models\AutoLink::query();
                if ($f8 !== '') { $q->where(function ($w) use ($conversa, $f8) { $w->where('conversa_id', $conversa->id)->orWhereHas('conversa', fn ($c) => $c->where('cliente_telefone', 'like', "%$f8%")); }); }
                else { $q->where('conversa_id', $conversa->id); }
                return $q->orderByDesc('id')->limit(40)->get();
            })(),
        ]));
    }

    /** Pesquisa vendas (passagens) da empresa pro painel do atendimento. */
    public function vendasBusca(Request $request)
    {
        $t = trim((string) $request->query('q', ''));
        if (mb_strlen($t) < 2) return response()->json(['itens' => []]);
        $ps = \App\Models\Passagem::with('passageiros')->filtrar(['busca' => $t, 'cancelada' => 'todas'])
            ->orderByDesc('id')->limit(30)->get();
        return response()->json(['itens' => $ps->map(fn ($v) => [
            'id' => $v->id,
            'numero' => $v->numeroFormatado(),
            'trecho' => $v->origem.' → '.$v->destino,
            'data' => $v->data_viagem ? $v->data_viagem->format('d/m/Y') : '',
            'total' => number_format((float) $v->total, 2, ',', '.'),
            'status' => $v->statusTexto(),
            'cancelada' => (bool) $v->cancelada,
            'pago' => ($v->status_pagamento ?? '') === 'pago',
            'comprador' => (string) ($v->comprador_nome ?? ''),
            'passageiros' => $v->passageiros->map(fn ($p) => trim(($p->nome ?? '').($p->poltrona ? ' ('.$p->poltrona.')' : '')))->filter()->values(),
            'editar' => route('passagens.editar', $v),
            'comprovante' => route('passagens.comprovante', $v),
        ])->values()]);
    }

    /** Pré-cadastro do link mais recente da conversa (pra preencher a aba Vender na hora que abre). */
    public function prefill(Conversa $conversa)
    {
        abort_unless($conversa->empresa_id === Tenant::id(), 404);
        $pend = \App\Models\AutoLink::where('conversa_id', $conversa->id)->whereIn('status', ['aguardando', 'cadastro'])->orderByDesc('id')->get();
        $al = $pend->first(fn ($a) => ! empty($a->dados['passageiros'] ?? []));
        if (! $al) return response()->json(['prefill' => null]);
        $d = $al->dados ?? [];
        $pols = array_values((array) ($d['poltronas'] ?? []));
        $emb = \App\Models\Embarcacao::where('nome', (string) ($d['lancha'] ?? ''))->first();
        $foneConv = (function ($t) { $t = preg_replace('/\D/', '', (string) $t); if (strlen($t) >= 12 && str_starts_with($t, '55')) $t = substr($t, 2); return $t; })($conversa->cliente_telefone);
        $pax = [];
        foreach (array_values((array) ($d['passageiros'] ?? [])) as $i => $px) {
            $pax[] = ['nome' => $px['nome'] ?? '', 'documento' => $px['documento'] ?? '', 'doc_tipo' => $px['doc_tipo'] ?? '', 'nascimento' => $px['nascimento'] ?? '', 'sexo' => $px['sexo'] ?? '', 'telefone' => $i === 0 ? $foneConv : '', 'poltrona' => $pols[$i] ?? ''];
        }
        return response()->json(['prefill' => [
            'origem' => (string) ($d['origem'] ?? ''), 'destino' => (string) ($d['destino'] ?? ''),
            'data' => $d['data'] ?? null, 'embarcacao_id' => $emb?->id, 'auto_link_id' => $al->id,
            'passageiros' => $pax,
        ]]);
    }

    public function destroyConversa(Conversa $conversa)
    {
        abort_unless($conversa->empresa_id === Tenant::id(), 404);
        $conversa->mensagens()->delete();
        $conversa->delete();
        return response()->json(['ok' => true]);
    }

    public function destroyConversasTodas()
    {
        abort_unless(auth()->user()?->isAdmin() ?? false, 403);
        $ids = Conversa::where('empresa_id', Tenant::id())->pluck('id');
        if ($ids->isNotEmpty()) {
            \App\Models\Mensagem::whereIn('conversa_id', $ids)->delete();
            Conversa::whereIn('id', $ids)->delete();
        }
        return response()->json(['ok' => true, 'qtd' => $ids->count()]);
    }

    protected function apagarPassagem(\App\Models\Passagem $p): void
    {
        \App\Models\Pagamento::where('modulo', 'passagem')->where('origem_id', $p->id)->delete();
        $p->passageiros()->delete();
        $p->delete();
    }

    public function destroyVenda(Conversa $conversa, \App\Models\Passagem $passagem)
    {
        abort_unless($passagem->empresa_id === Tenant::id(), 404);
        $this->apagarPassagem($passagem);
        return response()->json(['ok' => true]);
    }

    public function destroyVendasTodas(Conversa $conversa)
    {
        abort_unless(auth()->user()?->isAdmin() ?? false, 403);
        $fone = preg_replace('/\D/', '', (string) $conversa->cliente_telefone);
        $f8 = $fone !== '' ? substr($fone, -8) : '';
        if ($f8 === '') return response()->json(['ok' => true, 'qtd' => 0]);
        $ps = \App\Models\Passagem::where('comprador_telefone', 'like', "%$f8%")->get();
        foreach ($ps as $p) { $this->apagarPassagem($p); }
        return response()->json(['ok' => true, 'qtd' => $ps->count()]);
    }

    public function destroyLink(Conversa $conversa, \App\Models\AutoLink $autoLink)
    {
        abort_unless($autoLink->empresa_id === Tenant::id(), 404);
        $autoLink->delete();
        return response()->json(['ok' => true]);
    }

    public function destroyLinksTodos(Conversa $conversa)
    {
        abort_unless(auth()->user()?->isAdmin() ?? false, 403);
        $fone = preg_replace('/\D/', '', (string) $conversa->cliente_telefone);
        $f8 = $fone !== '' ? substr($fone, -8) : '';
        $q = \App\Models\AutoLink::query();
        if ($f8 !== '') { $q->where(function ($w) use ($conversa, $f8) { $w->where('conversa_id', $conversa->id)->orWhereHas('conversa', fn ($c) => $c->where('cliente_telefone', 'like', "%$f8%")); }); }
        else { $q->where('conversa_id', $conversa->id); }
        $ids = $q->pluck('id');
        if ($ids->isNotEmpty()) \App\Models\AutoLink::whereIn('id', $ids)->delete();
        return response()->json(['ok' => true, 'qtd' => $ids->count()]);
    }

    public function enviarBilhete(Request $request, Conversa $conversa, \App\Models\Passagem $passagem)
    {
        abort_unless($conversa->empresa_id === Tenant::id() && $passagem->empresa_id === Tenant::id(), 404);
        $enviado = false;
        try {
            if ($conversa->conexao) {
                $pdf = app(\App\Services\PdfComprovante::class)->gerar($passagem);
                if ($pdf) {
                    app(\App\Services\WhatsApp::class)->enviarDocumento(
                        $conversa->conexao, $conversa->cliente_telefone, base64_encode($pdf),
                        'bilhete-'.$passagem->numeroFormatado().'.pdf', 'Seu bilhete em PDF 📄'
                    );
                    $enviado = true;
                }
            }
        } catch (\Throwable $e) {}
        try {
            app(\App\Services\Atendimento::class)->registrarSaida(
                $conversa,
                '🎫 Bilhete '.$passagem->numeroFormatado().' emitido pelo atendente'.($enviado ? ' e enviado ao cliente.' : '.'),
                'humano', auth()->id(), auth()->user()->name ?? 'Operador'
            );
        } catch (\Throwable $e) {}
        // marca o pré-cadastro pendente desta conversa como concluído (some o botão "Finalizar")
        try {
            $al = \App\Models\AutoLink::where('conversa_id', $conversa->id)->whereIn('status', ['aguardando', 'cadastro'])->orderByDesc('id')->first();
            if ($al) { $al->forceFill(['status' => 'pago'])->save(); }
        } catch (\Throwable $e) {}
        // venda concluída: limpa a venda em andamento da conversa (some "abrir venda"/Vender até chegar uma nova)
        try {
            $ctx = $conversa->contexto ?? [];
            unset($ctx['venda'], $ctx['passageiros'], $ctx['poltronas_agente'], $ctx['poltrona_agente'], $ctx['pref_poltrona'], $ctx['lancha_agente'], $ctx['auto_link_id'], $ctx['mapa_pendente']);
            $ctx['venda_concluida_em'] = now()->toIso8601String();
            $ctx['ultima_passagem_id'] = $passagem->id;
            $conversa->forceFill(['contexto' => $ctx])->save();
            try { app(\App\Services\Vagas::class)->liberarConversa($conversa->id); } catch (\Throwable $e) {}
        } catch (\Throwable $e) {}
        return response()->json(['ok' => true, 'enviado' => $enviado]);
    }

    public function responder(Request $request, Conversa $conversa, Atendimento $at)
    {
        abort_unless($conversa->empresa_id === Tenant::id(), 404);
        $data = $request->validate(['texto' => 'nullable|string|max:4000', 'arquivo' => 'nullable|file|max:51200']);
        $texto = trim((string) ($data['texto'] ?? ''));
        $ajax = $request->header('X-Requested-With') === 'fetch' || $request->wantsJson();
        $resp = function (array $r) use ($ajax) {
            $ok = (bool) ($r['ok'] ?? false);
            if ($ajax) return response()->json(['ok' => $ok, 'erro' => $ok ? null : ($r['erro'] ?? 'erro')]);
            return back()->with($ok ? 'ok' : 'erro', $ok ? null : ('Não enviou: '.($r['erro'] ?? 'erro')));
        };
        if ($texto === '' && ! $request->hasFile('arquivo')) {
            return $ajax ? response()->json(['ok' => false, 'erro' => 'Escreva uma mensagem ou anexe um arquivo.'], 422) : back()->with('erro', 'Escreva uma mensagem ou anexe um arquivo.');
        }
        if ($conversa->status !== 'humano') {
            $at->assumirHumano($conversa, auth()->id());
        }
        if ($request->hasFile('arquivo')) {
            // foto, vídeo, áudio ou documento — vai com o texto como legenda
            $f = $request->file('arquivo');
            $caminho = 'storage/'.$f->store('atendimento/'.Tenant::id(), 'public');
            return $resp($at->registrarSaidaMidia($conversa, $caminho, (string) ($f->getMimeType() ?: 'application/octet-stream'), mb_substr($f->getClientOriginalName(), 0, 150), $texto, 'humano', auth()->id()));
        }
        return $resp($at->registrarSaida($conversa, $texto, 'humano', auth()->id()));
    }

    public function assumir(Conversa $conversa, Atendimento $at)
    {
        abort_unless($conversa->empresa_id === Tenant::id(), 404);
        $at->assumirHumano($conversa, auth()->id());
        return back()->with('ok', 'Você assumiu o atendimento.');
    }

    public function reiniciar(Conversa $conversa)
    {
        abort_unless($conversa->empresa_id === Tenant::id(), 404);
        $ultimo = (int) $conversa->mensagens()->max('id');
        // limpa TUDO que o agente guardou (venda, poltronas, passageiros, orçamento...) — só fica o que identifica a conversa de teste
        $ctx = array_intersect_key($conversa->contexto ?? [], ['demo' => 1, 'agente_id' => 1]);
        $ctx['reinicio_id'] = $ultimo + 1; // agente ignora tudo que veio ate aqui
        $ctx['limite_zerado_id'] = $ultimo + 1; // libera o limite de mensagens (proteção contra abuso) — só um operador faz isso
        $conversa->forceFill([
            'contexto' => $ctx,
            'funil' => 'novo',
            'status' => 'aguardando',
            'ia_ativa' => false,
            'precisa_humano' => false,
            'assumida_por' => null,
        ])->save();
        try { app(\App\Services\Vagas::class)->liberarConversa($conversa->id); } catch (\Throwable $e) {}
        return back()->with('ok', 'Sessão reiniciada — o agente vai atender como novo a partir da próxima mensagem.');
    }

    public function fechar(Conversa $conversa)
    {
        abort_unless($conversa->empresa_id === Tenant::id(), 404);
        $conversa->update(['status' => 'fechada', 'atendida' => true, 'nao_lidas' => 0, 'funil' => 'finalizado']);
        try { app(\App\Services\Vagas::class)->liberarConversa($conversa->id); } catch (\Throwable $e) {}
        return redirect()->route('atendimento.index')->with('ok', 'Pedido finalizado.');
    }

    /** Polling do painel: conversas que a IA transferiu e aguardam atendente (p/ bip + lista). */
    protected function precisaHumanoCount(): int
    {
        if (! Schema::hasColumn('conversas', 'precisa_humano')) return 0;
        return $this->naTela(Conversa::where('precisa_humano', true)->where('status', '!=', 'fechada'))->count();
    }

    public function alertas()
    {
        if (! Schema::hasColumn('conversas', 'precisa_humano')) return response()->json(['precisa' => 0, 'itens' => [], 'hash' => $this->listaHash()]);
        $itens = $this->naTela(Conversa::where('precisa_humano', true)->where('status', '!=', 'fechada'))
            ->orderByDesc('transferida_em')->limit(50)->get()
            ->map(fn ($c) => [
                'id' => $c->id,
                'nome' => $c->cliente_nome ?: $c->cliente_telefone,
                'telefone' => $c->cliente_telefone,
                'motivo' => $c->transferida_motivo,
            ]);
        return response()->json(['precisa' => $itens->count(), 'itens' => $itens, 'hash' => $this->listaHash()]);
    }

    /** Impressão digital barata da lista (muda quando chega msg, assume, lê, abre/fecha conversa). */
    protected function listaHash(): string
    {
        $a = $this->naTela(Conversa::where('status', '!=', 'fechada'))
            ->selectRaw("COUNT(*) c, COALESCE(MAX(ultima_msg_em), '') m, COALESCE(SUM(nao_lidas), 0) n, COALESCE(MAX(updated_at), '') u")
            ->first();
        return md5(($a->c ?? 0).'|'.($a->m ?? '').'|'.($a->n ?? 0).'|'.($a->u ?? ''));
    }

    /** Lista de conversas renderizada (p/ atualizar sozinho sem recarregar a página). */
    public function lista(Request $request)
    {
        $filtro = $request->query('status', 'ativas');
        $busca = trim((string) $request->query('q', ''));
        $q = $this->naTela(Conversa::query()->with('atendente'));
        if (mb_strlen($busca) >= 2) {
            // pesquisando: procura em TODAS (inclusive fechadas) pelo nome, número ou última mensagem
            $dig = preg_replace('/\D/', '', $busca);
            $q->where(function ($w) use ($busca, $dig) {
                $w->where('cliente_nome', 'like', "%$busca%")->orWhere('ultima_msg_texto', 'like', "%$busca%");
                if (strlen($dig) >= 3) $w->orWhere('cliente_telefone', 'like', "%$dig%");
            });
        } else {
            $q = match ($filtro) {
                'aguardando' => $q->where('status', 'aguardando'),
                'humano'     => $q->where('status', 'humano'),
                'fechadas'   => $q->where('status', 'fechada'),
                default      => $q->where('status', '!=', 'fechada'),
            };
        }
        $conversas = $q->orderByRaw('COALESCE(ultima_msg_em, created_at) desc')->limit(100)->get();
        $selId = $request->integer('sel') ?: null;
        $sel = $selId ? $conversas->firstWhere('id', $selId) : null;

        return response()->json([
            'hash' => $this->listaHash(),
            'html' => view('atendimento._lista', ['conversas' => $conversas, 'sel' => $sel])->render(),
        ]);
    }

    /** Resumo da venda que o agente/operador montou nesta conversa (pro painel ao vivo). */
    public function resumoVenda(Conversa $conversa): array
    {
        $ctx = $conversa->contexto ?? [];
        $venda = $ctx['venda'] ?? [];
        $pax = $venda['passageiros'] ?? ($ctx['passageiros'] ?? []);
        return [
            'origem' => $venda['origem'] ?? null,
            'destino' => $venda['destino'] ?? null,
            'data' => $venda['data'] ?? null,
            'passageiros' => is_array($pax) ? (count($pax) ?: null) : null,
            'pref' => $ctx['pref_poltrona'] ?? null,
            'poltronas' => array_values((array) ($ctx['poltronas_agente'] ?? [])),
            'funil' => $conversa->funilLabel(),
            'cliente' => $conversa->nomeExibicao(),
        ];
    }

    /** Polling: mensagens novas desde um id (JSON). */
    public function mensagens(Request $request, Conversa $conversa)
    {
        abort_unless($conversa->empresa_id === Tenant::id(), 404);
        $desde = (int) $request->query('desde', 0);
        $msgs = $conversa->mensagens()->where('id', '>', $desde)->get()
            ->map(fn ($m) => [
                'id' => $m->id,
                'direcao' => $m->direcao,
                'origem' => $m->origem,
                'texto' => $m->texto,
                'hora' => $m->created_at?->format('H:i'),
                'autor' => $m->autor?->name,
                'arquivo' => ! empty($m->meta['arquivo']) ? asset($m->meta['arquivo']) : null,
                'mime' => $m->meta['mime'] ?? null,
                'nome' => $m->meta['nome'] ?? null,
            ]);
        if ($msgs->isNotEmpty()) {
            $conversa->update(['nao_lidas' => 0]);
        }
        return response()->json(['mensagens' => $msgs, 'status' => $conversa->status, 'venda' => $this->resumoVenda($conversa)]);
    }
}
