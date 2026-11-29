<?php

namespace App\Http\Controllers;

use App\Models\Encomenda;
use App\Models\Evento;
use App\Models\Pagamento;
use App\Models\User;
use App\Models\Viagem;
use App\Models\AvulsoCategoria;
use App\Support\Tenant;
use Illuminate\Http\Request;

class CaixaController extends Controller
{

    /** "Pulso" leve: hash da atividade recente (vendas/baixas) pra telas atualizarem sozinhas sem pesar. */
    public function pulse()
    {
        $desde = now()->subDays(3);
        $pg = \App\Models\Passagem::where('updated_at', '>=', $desde)
            ->selectRaw("COUNT(*) c, COALESCE(MAX(updated_at), '') m")->first();
        $py = \App\Models\Pagamento::where('created_at', '>=', $desde)
            ->selectRaw("COUNT(*) c, COALESCE(MAX(created_at), '') m, COALESCE(SUM(valor), 0) v")->first();
        return response()->json(['hash' => md5(($pg->c ?? 0).'|'.($pg->m ?? '').'|'.($py->c ?? 0).'|'.($py->m ?? '').'|'.($py->v ?? 0))]);
    }

    /** Vendas ao vivo nos cards da prestacao — leve e cacheado: 1 consulta a cada ~3s por empresa, nao importa quantos usuarios estao vendo. */
    public function vendasRecentes(Request $request)
    {
        $desde = (int) $request->query('desde', 0);
        $data = cache()->remember('vrec_'.Tenant::id(), 3, function () {
            $rows = \App\Models\Passagem::where('cancelada', false)
                ->where('created_at', '>=', now()->subMinutes(2))
                ->orderByDesc('id')->limit(50)
                ->with(['operador:id,name', 'revendedor:id,name'])
                ->get(['id', 'embarcacao_id', 'user_id', 'revendedor_id', 'created_at']);
            return [
                'max' => (int) (\App\Models\Passagem::max('id') ?? 0),
                'vendas' => $rows->map(fn ($p) => [
                    'id' => (int) $p->id,
                    'emb' => (int) $p->embarcacao_id,
                    'vendedor' => $p->revendedor_id ? ($p->revendedor->name ?? 'Agente') : ($p->operador->name ?? 'Balcao'),
                    'agente' => (bool) $p->revendedor_id,
                    'hora' => $p->created_at?->format('H:i'),
                ])->values()->all(),
            ];
        });
        if ($desde <= 0) return response()->json(['ultimo' => $data['max'], 'vendas' => []]);
        $novas = array_values(array_filter($data['vendas'], fn ($v) => $v['id'] > $desde));
        $ultimo = $novas ? max(array_column($novas, 'id')) : $desde;
        return response()->json(['ultimo' => $ultimo, 'vendas' => $novas]);
    }

    /** Contadores dos badges do menu (atendimento aguardando, pré-cadastros) em tempo real. */
    public function badges()
    {
        $atend = 0; $pre = 0;
        try { $atend = \App\Models\Conversa::where('status', 'aguardando')->count(); } catch (\Throwable $e) {}
        try { $pre = \App\Models\PreCadastro::where('status', 'pendente')->count(); } catch (\Throwable $e) {}
        return response()->json(['atendimento' => $atend, 'precadastro' => $pre]);
    }
    /** RELATÓRIO = mesma dashboard do caixa (mesmo layout), escopada pra relatório. */
    public function relatorio(Request $request)
    {
        $request->merge(['__relatorio' => true]);
        return $this->index($request);
    }

    public function index(Request $request)
    {
        try {
            $r = $this->indexCaixa($request);
            // renderiza aqui dentro pra erro da TELA (Blade) também cair no diagnóstico
            if ($r instanceof \Illuminate\Contracts\View\View) return response($r->render());
            return $r;
        } catch (\Throwable $e) {
            // Diagnóstico: admin vê o motivo do erro em vez da tela "500" muda.
            $u = auth()->user();
            if ($u && ($u->isAdmin() || $u->isSuper())) {
                report($e);
                return response('<pre style="white-space:pre-wrap;font:13px monospace;padding:16px">CAIXA ERRO: '.e(get_class($e).': '.$e->getMessage()."\n".$e->getFile().':'.$e->getLine()."\n\n".mb_substr($e->getTraceAsString(), 0, 3000)).'</pre>', 500);
            }
            throw $e;
        }
    }

    protected function indexCaixa(Request $request)
    {
        [$inicio, $fim, $periodo] = $this->periodo($request);
        // Caixa abre nos ÚLTIMOS 30 DIAS (de 30 dias atrás até agora) quando nenhum período foi escolhido. Relatório segue no padrão dele.
        if (! $request->filled('periodo') && ! $request->boolean('__relatorio')) {
            $inicio = now()->subDays(30)->startOfDay(); $fim = now()->endOfDay(); $periodo = '30d';
        }
        // escopo: quem não vê "de todos" fica travado no próprio
        $ehRelatorio = $request->boolean('__relatorio');
        $verTodos = $ehRelatorio ? auth()->user()->relatorioTodos() : auth()->user()->caixaTodos();
        $userId = $verTodos ? $request->input('user_id') : auth()->id();
        $viagemId = $request->input('viagem_id');
        $modulo = $request->input('modulo');
        $canal = $request->input('canal'); // dinheiro|pix_manual|pix_auto|debito|credito
        // Na Prestação de Contas a escolha do transporte/viagem é obrigatória, então quem confere o caixa pode filtrar.
        $podeTransporte = auth()->user()->podeFiltrarTransporte() || ($request->input('foco') === 'prestacoes' && auth()->user()->caixaTodos());
        $transporteId = $podeTransporte ? $request->input('transporte_id') : null;
        $transportes = \App\Models\Embarcacao::orderBy('nome')->get();
        // Próximas viagens (datas) por transporte — pro seletor de avulso no caixa (padrão = próxima)
        $viagensTransporte = [];
        foreach (\App\Models\Passagem::where('cancelada', false)->whereNotNull('embarcacao_id')->whereNotNull('data_viagem')
                    ->whereDate('data_viagem', '>=', now()->toDateString())
                    ->select('embarcacao_id', 'data_viagem')->distinct()->orderBy('data_viagem')->get()
                    ->groupBy('embarcacao_id') as $eid => $rows) {
            $viagensTransporte[(int) $eid] = $rows->pluck('data_viagem')
                ->map(fn ($d) => \Illuminate\Support\Carbon::parse($d))
                ->unique(fn ($d) => $d->toDateString())->take(12)
                ->map(fn ($d) => ['d' => $d->toDateString(), 'l' => ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'][$d->dayOfWeek].' '.$d->format('d/m/Y')])
                ->values()->all();
        }
        $dataViagem = $podeTransporte ? ($request->input('data_viagem') ?: null) : null;
        $datasViagem = $transporteId
            ? \App\Models\Passagem::where('embarcacao_id', $transporteId)->where('cancelada', false)->whereNotNull('data_viagem')
                ->whereBetween('data_viagem', [now()->subMonthsNoOverflow(3)->toDateString(), now()->addMonthsNoOverflow(3)->toDateString()])
                ->select('data_viagem')->distinct()->orderByDesc('data_viagem')->pluck('data_viagem')
            : collect();
        $filtraDataViagem = fn ($q) => $q->where('modulo', 'passagem')->whereIn('origem_id', \App\Models\Passagem::whereDate('data_viagem', $dataViagem)->select('id'));
        $filtraTransp = fn ($q) => $q->where(function ($w) use ($transporteId) {
            $w->where(fn ($x) => $x->where('modulo', 'passagem')->whereIn('origem_id', \App\Models\Passagem::where('embarcacao_id', $transporteId)->select('id')))
              ->orWhere(fn ($x) => $x->where('modulo', 'encomenda')->whereIn('encomenda_id', \App\Models\Encomenda::where('embarcacao_id', $transporteId)->select('id')));
        });
        $viagens = \App\Support\Tenant::empresa()->temRecurso('viagens')
            ? Viagem::orderByDesc('data_partida')->limit(60)->get() : collect();
        // quando filtra por viagem, ignora o período (viagem é o recorte)
        $encIds = $viagemId ? Encomenda::where('viagem_id', $viagemId)->pluck('id') : null;
        // venda de agente de repasse (revendedor) NAO entra no caixa ate o acerto; o repasse vira entrada na baixa
        $revendaIds = \App\Models\Passagem::whereNotNull('revendedor_id')->select('id');
        $semRevenda = function ($q) use ($revendaIds) {
            $q->where(fn ($w) => $w->where('modulo', '!=', 'passagem')->orWhereNotIn('origem_id', $revendaIds));
        };

        // ===== Repasse de dono: a venda de agente acertada vira entrada marcada no barco (embarcacao_id).
        // O caixa mostra TODO o balcao/guiche (qualquer barco) + os repasses dos barcos do PROPRIO dono.
        // Repasses de agentes de OUTROS donos (outro embarcacao_id) nao entram no caixa dele. =====
        $meusBarcos = auth()->user()->ehDonoTransporte()
            ? \App\Models\Embarcacao::where('dono_id', auth()->id())->pluck('id')->map(fn ($i) => (int) $i)->all()
            : [];
        $filtraRepasseDono = function ($q) use ($meusBarcos) {
            $q->where(function ($w) use ($meusBarcos) {
                $w->whereNull('embarcacao_id');
                if (! empty($meusBarcos)) $w->orWhereIn('embarcacao_id', $meusBarcos);
            });
        };
        // O ledger de débito do dono (devolução/abatido) não é dinheiro de caixa — fica fora das somas.
        $semDebitoLedger = function ($q) {
            $q->where(fn ($w) => $w->whereNull('categoria')->orWhereNotIn('categoria', ['Débito do dono (devolução)', 'Débito do dono — abatido']));
        };

        // Prestação com OPERADOR (opcional na empresa). Com "só entra no Caixa depois da prestação" ligado,
        // o Caixa GERAL deixa de fora o que o operador de balcão recebeu e ainda não prestou conta.
        $empCfg = Tenant::empresa();
        $prestOperador = (bool) $empCfg->config('prestacao_operador');
        $opIdsBalcao = $prestOperador ? \App\Models\User::where('empresa_id', Tenant::id())->where('is_revendedor', false)->pluck('id') : collect();
        $seguraCaixa = $prestOperador && (bool) $empCfg->config('caixa_apos_prestacao') && $verTodos && ! $ehRelatorio && $request->input('foco') !== 'prestacoes';
        $soPrestado = function ($q) use ($opIdsBalcao) {
            $q->where(fn ($w) => $w->where('conferido', true)->orWhereNull('user_id')->orWhereNotIn('user_id', $opIdsBalcao));
        };
        $emAbertoOperadores = $seguraCaixa
            ? round((float) Pagamento::where('estornado', false)->where('tipo_mov', '!=', 'saida')->where('meio', '!=', 'desconto')->where('conferido', false)->whereIn('user_id', $opIdsBalcao)->sum('valor'), 2)
            : 0.0;

        $base = Pagamento::where('estornado', false)
            ->where('meio', '!=', 'desconto')
            ->where(fn ($q) => $q->whereNull('categoria')->orWhere('categoria', '!=', \App\Http\Controllers\ImportacaoController::CATEGORIA)) // importação de PDF não entra no caixa
            ->when($seguraCaixa, fn ($q) => $q->where($soPrestado))
            ->when($encIds === null && ! $dataViagem, fn ($q) => $q->whereBetween('created_at', [$inicio, $fim]))
            ->when($encIds !== null, fn ($q) => $q->whereIn('encomenda_id', $encIds))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->when($modulo, fn ($q) => $q->where('modulo', $modulo))
            ->when($canal, fn ($q) => $this->filtrarCanal($q, $canal))
            ->when($transporteId, $filtraTransp)
            ->where($filtraRepasseDono)
            ->where($semDebitoLedger)
            ->when($dataViagem, $filtraDataViagem)
            ->where('tipo_mov', '!=', 'saida')
            ->when(! $ehRelatorio, fn ($q) => $q->where($semRevenda));

        $canalSql = Pagamento::canalSql();
        $porMeio = (clone $base)->selectRaw("$canalSql as canal_sql, SUM(valor) valor, COUNT(*) qtd")->groupBy('canal_sql')->get()->keyBy('canal_sql');
        $porOperador = (clone $base)->selectRaw("user_id, $canalSql as canal_sql, SUM(valor) valor")->groupBy('user_id', 'canal_sql')->get()
            ->groupBy('user_id')->map(fn ($rows) => [
                'total' => $rows->sum('valor'),
                'meios' => $rows->pluck('valor', 'canal_sql'),
            ]);
        $porModulo = (clone $base)->selectRaw('modulo, SUM(valor) valor, COUNT(*) qtd')->groupBy('modulo')->get()->keyBy('modulo');

        // ===== POR LANCHA (transporte): soma do caixa por embarcação, mapeado em PHP (evita join ambíguo). =====
        $pgsL = (clone $base)->selectRaw("modulo, origem_id, encomenda_id, $canalSql as canal_sql, valor")->get();
        $passIdsL = $pgsL->where('modulo', 'passagem')->pluck('origem_id')->filter()->unique()->all();
        $encIdsL = $pgsL->where('modulo', 'encomenda')->pluck('encomenda_id')->filter()->unique()->all();
        $embPass = $passIdsL ? \App\Models\Passagem::whereIn('id', $passIdsL)->pluck('embarcacao_id', 'id') : collect();
        $embEnc = $encIdsL ? \App\Models\Encomenda::whereIn('id', $encIdsL)->pluck('embarcacao_id', 'id') : collect();
        $porLancha = [];
        foreach ($pgsL as $pg) {
            $emb = $pg->modulo === 'passagem'
                ? ($embPass[$pg->origem_id] ?? null)
                : ($pg->modulo === 'encomenda' ? ($embEnc[$pg->encomenda_id] ?? null) : null);
            $k = (int) ($emb ?: 0);
            if (! isset($porLancha[$k])) $porLancha[$k] = ['total' => 0.0, 'meios' => []];
            $porLancha[$k]['total'] += (float) $pg->valor;
            $porLancha[$k]['meios'][$pg->canal_sql] = ($porLancha[$k]['meios'][$pg->canal_sql] ?? 0) + (float) $pg->valor;
        }
        uasort($porLancha, fn ($a, $b) => $b['total'] <=> $a['total']);

        $usuarios = User::where('empresa_id', Tenant::id())->orderBy('name')->get()->keyBy('id');

        $descontos = Pagamento::where('estornado', false)->where('meio', 'desconto')
            ->when($encIds === null && ! $dataViagem, fn ($q) => $q->whereBetween('created_at', [$inicio, $fim]))
            ->when($encIds !== null, fn ($q) => $q->whereIn('encomenda_id', $encIds))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))->when($modulo, fn ($q) => $q->where('modulo', $modulo))->when($transporteId, $filtraTransp)->where($filtraRepasseDono)->when($dataViagem, $filtraDataViagem)->when(! $ehRelatorio, fn ($q) => $q->where($semRevenda))->sum('valor');

        $entregas = Evento::where('tipo', 'entrega')
            ->when($encIds === null && ! $dataViagem, fn ($q) => $q->whereBetween('created_at', [$inicio, $fim]))
            ->when($encIds !== null, fn ($q) => $q->whereIn('encomenda_id', $encIds))
            ->when($transporteId, fn ($q) => $q->whereIn('encomenda_id', \App\Models\Encomenda::where('embarcacao_id', $transporteId)->select('id')))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))->count();
        $cadastros = Encomenda::when($encIds === null, fn ($q) => $q->whereBetween('created_at', [$inicio, $fim]))
            ->when($viagemId, fn ($q) => $q->where('viagem_id', $viagemId))
            ->when($transporteId, fn ($q) => $q->where('embarcacao_id', $transporteId))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))->count();

        $saidas = Pagamento::where('estornado', false)->where('tipo_mov', 'saida')
            // Pagamento ao dono (baixa de prestacao) NAO e saida do caixa: a parte do dono ja e descontada como comissao no dia da venda.
            ->where(fn ($q) => $q->whereNull('categoria')->orWhere(fn ($w) => $w->where('categoria', 'not like', 'Pagamento ao dono%')->where('categoria', 'not like', 'Repasse de agente%')))
            ->when($encIds === null && ! $dataViagem, fn ($q) => $q->whereBetween('created_at', [$inicio, $fim]))
            ->when($encIds !== null, fn ($q) => $q->whereIn('origem_id', $encIds))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->when($modulo, fn ($q) => $q->where('modulo', $modulo))->when($transporteId, $filtraTransp)->where($filtraRepasseDono)->when($dataViagem, $filtraDataViagem)->sum('valor');

        // Cancelados do periodo (passagens canceladas) — mesmo recorte do caixa.
        $cancelados = \App\Models\Passagem::where('cancelada', true)
            ->when($encIds === null && ! $dataViagem, fn ($q) => $q->whereBetween('created_at', [$inicio, $fim]))
            ->when($viagemId, fn ($q) => $q->where('viagem_id', $viagemId))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->when($transporteId, fn ($q) => $q->where('embarcacao_id', $transporteId))
            ->when($dataViagem, fn ($q) => $q->whereDate('data_viagem', $dataViagem))
            ->selectRaw('COUNT(*) as qtd, COALESCE(SUM(total),0) as valor')->first();
        $categorias = AvulsoCategoria::where('ativo', true)->orderBy('ordem')->orderBy('nome')->get();
        $podeAvulso = auth()->user()->podeModulo('avulso');
        // Total pago na maquineta dos proprietários (cartão que caiu direto pro dono, não na agência)
        $maqProprietarios = round((float) Pagamento::where('modulo', 'passagem')->where('estornado', false)->where('pago_proprietario', true)
            ->when(! $dataViagem && ! $viagemId, fn ($q) => $q->whereBetween('created_at', [$inicio, $fim]))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->when($transporteId, fn ($q) => $q->whereIn('origem_id', \App\Models\Passagem::where('embarcacao_id', $transporteId)->select('id')))
            ->when($dataViagem, fn ($q) => $q->whereIn('origem_id', \App\Models\Passagem::whereDate('data_viagem', $dataViagem)->select('id')))
            ->sum('valor'), 2);
        // Maquineta do proprietário, quebrada por forma de pagamento (pra mostrar "do lado" nos totais).
        $maqPropPorMeio = Pagamento::where('modulo', 'passagem')->where('estornado', false)->where('pago_proprietario', true)
            ->when(! $dataViagem && ! $viagemId, fn ($q) => $q->whereBetween('created_at', [$inicio, $fim]))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->when($transporteId, fn ($q) => $q->whereIn('origem_id', \App\Models\Passagem::where('embarcacao_id', $transporteId)->select('id')))
            ->when($dataViagem, fn ($q) => $q->whereIn('origem_id', \App\Models\Passagem::whereDate('data_viagem', $dataViagem)->select('id')))
            ->selectRaw("$canalSql as canal_sql, SUM(valor) valor")->groupBy('canal_sql')->get()->keyBy('canal_sql');

        $movimentos = (clone $base)->with(['user', 'encomenda'])->orderByDesc('id')->paginate(100)->withQueryString();
        // dados das passagens dos lançamentos desta página (cor por tipo + trecho)
        $passIdsMov = collect($movimentos->items())->where('modulo', 'passagem')->pluck('origem_id')->filter()->unique()->all();
        $passMov = $passIdsMov
            ? \App\Models\Passagem::whereIn('id', $passIdsMov)->with(['passageiros:id,passagem_id,papel,tipo,cancelado'])->get(['id', 'origem', 'destino', 'forma', 'cancelada'])->keyBy('id')
            : collect();

        // Manifesto (modelo prestacao). CAIXA: sem agente externo. RELATORIO: TODAS as passagens do filtro (com agente externo).
        $relWith = ['passageiros', 'operador', 'pagamentos', 'revendedor:id,name', 'clienteFaturado:id,nome,empresa'];
        if ($ehRelatorio) {
            $passCx = \App\Models\Passagem::where('cancelada', false)
                ->when($encIds === null && ! $dataViagem, fn ($q) => $q->whereBetween('created_at', [$inicio, $fim]))
                ->when($viagemId, fn ($q) => $q->where('viagem_id', $viagemId))
                ->when($dataViagem, fn ($q) => $q->whereDate('data_viagem', $dataViagem))
                ->when($userId, fn ($q) => $q->where('user_id', $userId))
                ->when($transporteId, fn ($q) => $q->where('embarcacao_id', $transporteId))
                ->with($relWith)->orderByDesc('id')->get();
        } else {
            $passIdsCx = (clone $base)->where('modulo', 'passagem')->distinct()->pluck('origem_id')->filter()->all();
            $passCx = $passIdsCx
                ? \App\Models\Passagem::whereIn('id', $passIdsCx)->whereNull('revendedor_id')->with($relWith)->orderByDesc('id')->get()
                : collect();
        }
        $linhasCaixa = \App\Support\ManifestoCaixa::dados($passCx)['linhas'];

        // Lançamentos separados por transporte (lancha): uma sub-tabela por embarcação.
        $tmapNome = $transportes->keyBy('id');
        $linhasCaixaGrupos = $passCx->groupBy('embarcacao_id')->map(function ($grupo, $eid) use ($tmapNome) {
            $linhas = \App\Support\ManifestoCaixa::dados($grupo)['linhas'];
            return (object) [
                'eid' => $eid ?: null,
                'nome' => $eid ? (optional($tmapNome[$eid] ?? null)->nome ?: ('Transporte '.$eid)) : null,
                'linhas' => $linhas,
                'qtd' => $linhas->where('cancelado', false)->count(),
                'vendas' => round((float) $linhas->where('cancelado', false)->sum('valor'), 2),
            ];
        })->sortBy(fn ($g) => mb_strtolower((string) ($g->nome ?? 'zzzz')))->values();

        // 3 categorias de venda (Balcão · Proprietário · Agente interior), cada uma por forma de pagamento.
        $novaCat = fn () => ['qtd' => 0, 'total' => 0.0, 'dinheiro' => 0.0, 'pix' => 0.0, 'debito' => 0.0, 'credito' => 0.0, 'areceber' => 0.0];
        $porCategoria = ['balcao' => $novaCat(), 'proprietario' => $novaCat(), 'agente' => $novaCat()];
        foreach ($passCx->where('cancelada', false) as $p) {
            $cat = $p->revendedor_id
                ? 'agente'
                : ($p->pagamentos->contains(fn ($pg) => (bool) ($pg->pago_proprietario ?? false)) ? 'proprietario' : 'balcao');
            $porCategoria[$cat]['qtd']++;
            $porCategoria[$cat]['total'] += (float) $p->total;
            $porCategoria[$cat]['areceber'] += (float) $p->devido; // parcelado / em aberto
            foreach ($p->pagamentos as $pg) {
                if ($pg->meio === 'desconto' || (float) $pg->valor <= 0) continue;
                $k = $pg->meio === 'pix' ? 'pix' : $pg->meio;
                if (isset($porCategoria[$cat][$k])) $porCategoria[$cat][$k] += (float) $pg->valor;
            }
        }

        // VENDAS (BRUTO): valor total vendido no filtro, independente de ter entrado no caixa (ex.: venda de agente ainda nao repassada)
        $filtroData = function ($q) use ($inicio, $fim, $userId, $transporteId, $dataViagem) {
            return $q->when(! $dataViagem, fn ($x) => $x->whereBetween('created_at', [$inicio, $fim]))
                ->when($userId, fn ($x) => $x->where('user_id', $userId))
                ->when($transporteId, fn ($x) => $x->where('embarcacao_id', $transporteId));
        };
        $aplicaVB = function ($q) use ($viagemId, $userId, $transporteId, $filtroData) {
            if ($viagemId) {
                return $q->where('viagem_id', $viagemId)
                    ->when($userId, fn ($x) => $x->where('user_id', $userId))
                    ->when($transporteId, fn ($x) => $x->where('embarcacao_id', $transporteId));
            }
            return $filtroData($q);
        };
        $vendasBruto = 0.0;
        if (! $modulo || $modulo === 'passagem') $vendasBruto += (float) $aplicaVB(\App\Models\Passagem::where('cancelada', false)->when(! $ehRelatorio, fn ($x) => $x->whereNull('revendedor_id'))->when($dataViagem, fn ($x) => $x->whereDate('data_viagem', $dataViagem)))->sum('total');
        if ((! $modulo || $modulo === 'encomenda') && ! $dataViagem) $vendasBruto += (float) $aplicaVB(Encomenda::query())->sum('total');
        if (! $modulo || $modulo === 'frete') $vendasBruto += (float) $filtroData(\App\Models\Frete::query())->sum('total');

        // Acerto com donos (balcao): o admin paga cada dono a parte do balcao do barco dele.
        // So aparece para quem confere o caixa (caixaTodos) e nunca o(s) proprio(s) barco(s) do viewer.
        $donosBalcao = collect();
        if (auth()->user()->caixaTodos()) {
            $meusIds = $meusBarcos ?: [];
            // Todos os transportes entram, com ou sem login de proprietário (o login pode ser criado depois).
            $donosBalcao = \App\Models\Embarcacao::whereNotIn('id', $meusIds)
                ->when($transporteId, fn ($q) => $q->where('id', $transporteId))
                ->orderBy('nome')->get()
                ->map(function ($e) use ($dataViagem) {
                    $pct = (int) $e->comissao_empresa_pct;
                    // Balcão SEM faturado: faturado é acertado no Financeiro (entra na prestação como "Recebimento faturado").
                    $p = \App\Models\Passagem::where('embarcacao_id', $e->id)->whereNull('revendedor_id')->where('cancelada', false)->where('transferida', false)->where('acerto_dono', false)->where('forma', '!=', 'faturado')
                        ->when($dataViagem, fn ($q) => $q->whereDate('data_viagem', $dataViagem))
                        ->selectRaw('COUNT(*) as qtd, COALESCE(SUM(GREATEST(total - COALESCE(devido,0),0)),0) as bruto, COALESCE(SUM(COALESCE(devido,0)),0) as devido, COALESCE(SUM(CASE WHEN COALESCE(devido,0) > 0.009 THEN 1 ELSE 0 END),0) as qtd_aberto, COALESCE(SUM(GREATEST(total - COALESCE(devido,0),0) * (100 - '.$pct.') / 100),0) as v')->first();
                    // Faturado a receber desse barco (só listado — entra na prestação quando pago no Financeiro).
                    $fat = \App\Models\Passagem::where('embarcacao_id', $e->id)->whereNull('revendedor_id')->where('cancelada', false)->where('transferida', false)->where('acerto_dono', false)->where('forma', 'faturado')
                        ->when($dataViagem, fn ($q) => $q->whereDate('data_viagem', $dataViagem))
                        ->selectRaw('COALESCE(SUM(COALESCE(devido,0)),0) as aberto, COALESCE(SUM(CASE WHEN COALESCE(devido,0) > 0.009 THEN 1 ELSE 0 END),0) as qtd')->first();
                    $ag = \App\Models\Passagem::where('embarcacao_id', $e->id)->whereNotNull('revendedor_id')->where('cancelada', false)->where('transferida', false)->where('acerto_dono', false)
                        ->when($dataViagem, fn ($q) => $q->whereDate('data_viagem', $dataViagem))
                        ->selectRaw('COUNT(*) as qtd, COALESCE(SUM(total),0) as bruto, COALESCE(SUM(acerto_empresa_valor),0) as repasse')->first();
                    $avP = \App\Models\Pagamento::where('modulo', 'avulso')->where('momento', 'cadastro')->where('estornado', false)->where('embarcacao_id', $e->id)->whereNull('prestacao_id')
                        ->when($dataViagem, fn ($q) => $q->whereDate('data_viagem', $dataViagem))
                        ->selectRaw("COALESCE(SUM(CASE WHEN tipo_mov='entrada' THEN valor ELSE 0 END),0) as e, COALESCE(SUM(CASE WHEN tipo_mov='saida' THEN valor ELSE 0 END),0) as s")->first();
                    $deb = round(
                        (float) \App\Models\Pagamento::where('embarcacao_id', $e->id)->where('estornado', false)->where('categoria', 'Débito do dono (devolução)')->sum('valor')
                        - (float) \App\Models\Pagamento::where('embarcacao_id', $e->id)->where('estornado', false)->where('categoria', 'Débito do dono — abatido')->sum('valor'), 2);
                    $deb = max(0.0, $deb);
                    // filtrando UMA viagem que não tem venda em aberto (já foi acertada): o débito de devolução/cancelamento não é dela — aparece na prestação em aberto
                    if ($dataViagem && (int) $p->qtd === 0) $deb = 0.0;
                    // Faturado em aberto NÃO entra como débito: bruto/v já são sobre o recebido (total - devido). O a-receber é só listado e entra na próxima prestação quando for pago no Financeiro.
                    $deb = round($deb, 2);
                    $comissao = round((float) $p->bruto - (float) $p->v, 2);
                    $passIdsDono = \App\Models\Passagem::where('embarcacao_id', $e->id)->whereNull('revendedor_id')->where('cancelada', false)->where('transferida', false)->where('acerto_dono', false)->where('forma', '!=', 'faturado')
                        ->when($dataViagem, fn ($q) => $q->whereDate('data_viagem', $dataViagem))->pluck('id');
                    $cartao = round((float) \App\Models\Pagamento::where('modulo', 'passagem')->whereIn('origem_id', $passIdsDono)->where('estornado', false)->where('meio', 'credito')->where(fn ($w) => $w->whereNull('pago_proprietario')->orWhere('pago_proprietario', false))->sum('valor'), 2); // só cartão na maquineta da EMPRESA (o do proprietário entra em credProp)
                    $credProp = round((float) \App\Models\Pagamento::where('modulo', 'passagem')->whereIn('origem_id', $passIdsDono)->where('estornado', false)->where('pago_proprietario', true)->sum('valor'), 2);
                    $despesas = round($comissao + $deb + $cartao + $credProp, 2);
                    return (object) ['emb' => $e, 'qtd' => (int) $p->qtd, 'bruto' => (float) $p->bruto, 'comissao' => $comissao, 'valor' => (float) $p->v, 'debito' => $deb, 'cartao' => $cartao, 'credProp' => $credProp, 'despesas' => $despesas, 'liquidoPrest' => round((float) $p->bruto - $despesas, 2), 'liquido' => round(max(0.0, (float) $p->v - $credProp) - $deb + (float) $avP->e - (float) $avP->s, 2), 'avE' => (float) $avP->e, 'avS' => (float) $avP->s, 'dono' => optional($e->dono)->name ?? $e->dono_nome,
                        'aberto' => (float) $fat->aberto, 'qtdAberto' => (int) $fat->qtd,
                        'qtdAg' => (int) $ag->qtd, 'brutoAg' => (float) $ag->bruto, 'repasseAg' => (float) $ag->repasse];
                })->filter(fn ($x) => $x->valor > 0 || $x->debito > 0 || $x->qtdAg > 0 || $x->avE > 0 || $x->avS > 0 || $x->aberto > 0)->values();
        }

        // Prestação GERAL do filtro: soma as passagens + avulsos do(s) transporte(s) do filtro.
        $prestacaoTransporte = null;
        $comissaoAgencia = 0.0; $ownerShareG = 0.0; $comissaoProp = 0.0;
        // TODAS as passagens do filtro: comissão da agência no CAIXA (não zera quando o dono é acertado).
        $pqAll = \App\Models\Passagem::where('cancelada', false)->where('transferida', false)
            ->when(! $ehRelatorio, fn ($q) => $q->whereNull('revendedor_id')) // Caixa e Prestação excluem agente externo (o proprietário acerta direto com o agente); só o Relatório mostra
            ->when($transporteId, fn ($q) => $q->where('embarcacao_id', $transporteId))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            // venda de operador que ainda não prestou conta não conta na comissão do Caixa (entra após a prestação dele)
            ->when($seguraCaixa, fn ($q) => $q->where(fn ($w) => $w->whereNull('user_id')->orWhereNotIn('user_id', $opIdsBalcao)
                ->orWhereIn('id', Pagamento::where('modulo', 'passagem')->where('estornado', false)->where('conferido', true)->select('origem_id'))))
            // Prestação sem data = todas as viagens em aberto do transporte (não corta por período)
            ->when($dataViagem, fn ($q) => $q->whereDate('data_viagem', $dataViagem), fn ($q) => $request->input('foco') === 'prestacoes' ? $q : $q->whereBetween('created_at', [$inicio, $fim]));
        $passAll = (clone $pqAll)->get(['id', 'embarcacao_id', 'total', 'devido', 'acerto_dono']);
        if ($passAll->count() > 0) {
            $embIdsA = $passAll->pluck('embarcacao_id')->filter()->unique()->values();
            $pctsA = \App\Models\Embarcacao::whereIn('id', $embIdsA)->pluck('comissao_empresa_pct', 'id');
            $comissaoAgencia = round((float) $passAll->sum(fn ($p) => (float) $p->total * (int) ($pctsA[$p->embarcacao_id] ?? 0) / 100), 2);
            // CAIXA = dinheiro em maos. A parte do dono SAI do caixa quando a venda e acertada (acerto_dono) ou
            // e venda na maquineta do proprietario (pago_proprietario). Ela e descontada AQUI (ownerShare), no caixa
            // DO DIA DA VENDA. O "Pagamento ao dono" gerado na baixa fica FORA de $saidas (senao descontaria 2x e
            // cairia no caixa do dia da baixa, nao no dia da venda). Ate o acerto, o bruto fica no caixa. Base no recebido.
            $propIds = \App\Models\Pagamento::where('modulo', 'passagem')->whereIn('origem_id', $passAll->pluck('id'))
                ->where('estornado', false)->where('pago_proprietario', true)->distinct()->pluck('origem_id')->flip();
            $recebidoA = fn ($p) => max(0.0, (float) $p->total - (float) $p->devido);
            $ownerShareG = round((float) $passAll->filter(fn ($p) => $p->acerto_dono || $propIds->has($p->id))
                ->sum(fn ($p) => $recebidoA($p) * (100 - (int) ($pctsA[$p->embarcacao_id] ?? 0)) / 100), 2);
            // Nossa comissão sobre as vendas na maquineta do proprietário (o que JÁ é nosso desse valor).
            $comissaoProp = round((float) $passAll->filter(fn ($p) => $propIds->has($p->id))
                ->sum(fn ($p) => $recebidoA($p) * (int) ($pctsA[$p->embarcacao_id] ?? 0) / 100), 2);
        }
        // PENDENTE (acerto_dono=false): é o que a PRESTAÇÃO mostra — zera depois do fechamento.
        $pqG = (clone $pqAll)->where('acerto_dono', false);
        $idsComDono = null;
        if ($request->input('foco') === 'prestacoes') {
            $idsComDono = \App\Models\Embarcacao::whereNotIn('id', $meusBarcos ?: [])->pluck('id');
            $pqG->whereIn('embarcacao_id', $idsComDono);
        }
        $passG = (clone $pqG)->get(['id', 'embarcacao_id', 'total', 'devido', 'forma']);
        // Entradas/saídas AVULSAS amarradas ao transporte: entram na PRESTAÇÃO (não no caixa da agência).
        // Só avulso LANÇADO pelo operador (momento=cadastro). Pagamento ao dono, repasse de agente e ledger de débito
        // também são modulo=avulso com embarcacao_id, mas são movimentos do sistema (momento=baixa) e não entram aqui.
        $avBase = Pagamento::where('modulo', 'avulso')->where('estornado', false)->whereNotNull('embarcacao_id')
            ->where('momento', 'cadastro')->whereNull('prestacao_id')
            ->when($transporteId, fn ($q) => $q->where('embarcacao_id', $transporteId))
            ->when($dataViagem, fn ($q) => $q->whereDate('data_viagem', $dataViagem), fn ($q) => $request->input('foco') === 'prestacoes' ? $q : $q->whereBetween('created_at', [$inicio, $fim]));
        if ($idsComDono !== null) $avBase->whereIn('embarcacao_id', $idsComDono);
        $avEntrada = round((float) (clone $avBase)->where('tipo_mov', 'entrada')->sum('valor'), 2);
        $avSaida = round((float) (clone $avBase)->where('tipo_mov', 'saida')->sum('valor'), 2);
        // Lista de avulsos da página: Prestação = os do transporte/viagem; Caixa = os da agência; Relatório não tem.
        $avulsosLista = collect();
        if ($request->input('foco') === 'prestacoes') {
            $avulsosLista = (clone $avBase)->with(['user:id,name', 'embarcacao:id,nome'])->orderByDesc('id')->limit(300)->get();
        } elseif (! $ehRelatorio) {
            // Caixa: avulsos da agência + os de transporte AINDA NÃO prestados (depois do acerto saem).
            // Com filtro de transporte, só os daquele transporte.
            $avulsosLista = Pagamento::where('modulo', 'avulso')->where('estornado', false)->where('momento', 'cadastro')
                ->whereNull('prestacao_id')
                ->when($transporteId, fn ($q) => $q->where('embarcacao_id', $transporteId))
                ->whereBetween('created_at', [$inicio, $fim])
                ->when($userId, fn ($q) => $q->where('user_id', $userId))
                ->with(['user:id,name', 'embarcacao:id,nome'])->orderByDesc('id')->limit(300)->get();
        }
        if ($passG->count() > 0 || $avEntrada > 0 || $avSaida > 0) {
            $brutoG = 0.0; $comissaoG = 0.0; $debitoG = 0.0; $cartaoG = 0.0; $credPropG = 0.0; $abertoG = 0.0;
            $nomeG = 'Todos os transportes'; $pctG = null;
            if ($passG->count() > 0) {
                $embIdsG = $passG->pluck('embarcacao_id')->filter()->unique()->values();
                $pcts = \App\Models\Embarcacao::whereIn('id', $embIdsG)->pluck('comissao_empresa_pct', 'id');
                $recebidoDe = fn ($p) => max(0.0, round((float) $p->total - (float) $p->devido, 2));
                $naoFat = $passG->filter(fn ($p) => $p->forma !== 'faturado'); // faturado é acertado no Financeiro
                $brutoG = round((float) $naoFat->sum($recebidoDe), 2);
                $comissaoG = round((float) $naoFat->sum(fn ($p) => $recebidoDe($p) * (int) ($pcts[$p->embarcacao_id] ?? 0) / 100), 2);
                $idsG = $naoFat->pluck('id');
                $cartaoG = round((float) \App\Models\Pagamento::where('modulo', 'passagem')->whereIn('origem_id', $idsG)->where('estornado', false)->where('meio', 'credito')->where(fn ($w) => $w->whereNull('pago_proprietario')->orWhere('pago_proprietario', false))->sum('valor'), 2);
                $credPropG = round((float) \App\Models\Pagamento::where('modulo', 'passagem')->whereIn('origem_id', $idsG)->where('estornado', false)->where('pago_proprietario', true)->sum('valor'), 2);
                $debitoG = round(
                    (float) \App\Models\Pagamento::whereIn('embarcacao_id', $embIdsG)->where('estornado', false)->where('categoria', 'Débito do dono (devolução)')->sum('valor')
                    - (float) \App\Models\Pagamento::whereIn('embarcacao_id', $embIdsG)->where('estornado', false)->where('categoria', 'Débito do dono — abatido')->sum('valor'), 2);
                $debitoG = max(0.0, $debitoG);
                // Faturado em aberto NÃO vira débito: bruto/comissão já são sobre o recebido. Fica só listado e entra na próxima prestação quando pago no Financeiro.
                $abertoG = round((float) $passG->where('forma', 'faturado')->sum('devido'), 2);
                $nomeG = $embIdsG->count() === 1 ? (optional(\App\Models\Embarcacao::find($embIdsG->first()))->nome ?? 'Transporte') : 'Todos os transportes';
                $pctG = $embIdsG->count() === 1 ? (int) ($pcts[$embIdsG->first()] ?? 0) : null;
            } elseif ($transporteId) {
                $embX = \App\Models\Embarcacao::find($transporteId);
                $nomeG = optional($embX)->nome ?? 'Transporte';
                $pctG = (int) optional($embX)->comissao_empresa_pct;
            }
            $despesasG = round($comissaoG + $debitoG + $cartaoG + $credPropG, 2);
            $prestacaoTransporte = (object) [
                'nome' => $nomeG, 'pct' => $pctG, 'qtd' => $passG->count(),
                'bruto' => $brutoG, 'comissao' => $comissaoG, 'debito' => $debitoG,
                'cartao' => $cartaoG, 'credProp' => $credPropG,
                'avEntrada' => $avEntrada, 'avSaida' => $avSaida,
                'aberto' => $abertoG,
                'despesas' => $despesasG,
                'liquido' => round($brutoG - $despesasG + $avEntrada - $avSaida, 2),
            ];
        }

        // Saídas avulsas amarradas a transporte (adiantamentos etc.) também saem do caixa agora
        // (depois são recuperadas na prestação, onde abatem o que a agência paga ao dono).
        $saidasAvulsoTransp = round((float) Pagamento::where('modulo', 'avulso')->where('estornado', false)->where('tipo_mov', 'saida')->whereNotNull('embarcacao_id')
            ->whereBetween('created_at', [$inicio, $fim])
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->when($transporteId, fn ($q) => $q->where('embarcacao_id', $transporteId))
            ->sum('valor'), 2);
        // NO CAIXA = o que é NOSSO agora (positivo, sem linha negativa de dono):
        //  • Venda de balcão ainda NÃO prestada: valor integral fica no caixa (seguramos o dinheiro).
        //  • Venda já prestada (acerto_dono) OU na maquineta do proprietário: fica só a nossa comissão (~10%);
        //    a parte do dono ($ownerShareG) SAI do caixa no dia da venda (não vira saída/negativo — só deixa de contar).
        //  • Menos os AVULSOS da lista (entradas/saídas avulsas do operador).
        // O "Pagamento ao dono" da baixa continua FORA de $saidas (senão descontaria 2x).
        // Avulsos do caixa: da agência (sem transporte) + os amarrados a transporte AINDA NÃO prestados.
        // Depois do acerto com o dono (prestacao_id preenchido) saem do caixa — entram na prestação dele.
        // Com filtro de transporte, só os daquele transporte.
        $avCaixaQ = Pagamento::where('modulo', 'avulso')->where('estornado', false)->where('momento', 'cadastro')
            ->whereNull('prestacao_id')
            ->when($transporteId, fn ($q) => $q->where('embarcacao_id', $transporteId))
            ->whereBetween('created_at', [$inicio, $fim])->when($userId, fn ($q) => $q->where('user_id', $userId));
        $avCaixaSaidas = round((float) (clone $avCaixaQ)->where('tipo_mov', 'saida')->sum('valor'), 2);
        $avCaixaEntradas = round((float) (clone $avCaixaQ)->where('tipo_mov', 'entrada')->sum('valor'), 2);
        $saidasCaixa = $avCaixaSaidas; // SAÍDAS do caixa = só os avulsos da lista
        $entradasVal = (float) $porMeio->sum('valor');
        $liquidoAgencia = round($entradasVal - $ownerShareG + $avCaixaEntradas - $avCaixaSaidas, 2);

        // Tela de escolha da Prestação: pendências por transporte e por data de viagem (pra guiar o operador).
        $pendPorTransporte = collect(); $pendPorData = collect();
        if ($request->input('foco') === 'prestacoes' && auth()->user()->caixaTodos()) {
            // "Em aberto" por transporte = balcão que ainda falta PRESTAR CONTA (acerto_dono=false). Fora: agente externo (neutro) e faturado (esse é acertado no Financeiro / Contas a receber, não na prestação) — por isso, depois de fechar, o barco fica "em dia" mesmo com faturado a receber.
            $pendBase = fn () => \App\Models\Passagem::where('cancelada', false)->where('transferida', false)->whereNull('revendedor_id')
                ->where('forma', '!=', 'faturado')->where('acerto_dono', false);
            if (! $transporteId) {
                $pendPorTransporte = $pendBase()->whereNotNull('embarcacao_id')
                    ->selectRaw('embarcacao_id, COUNT(*) as qtd, COALESCE(SUM(total),0) as total')->groupBy('embarcacao_id')->get()->keyBy('embarcacao_id');
            } else {
                $pendPorData = $pendBase()->where('embarcacao_id', $transporteId)->whereNotNull('data_viagem')
                    ->selectRaw('DATE(data_viagem) as d, COUNT(*) as qtd, COALESCE(SUM(total),0) as total')->groupBy('d')->get()->keyBy('d');
            }
        }

        // PRESTAÇÃO COM OPERADORES: o que cada operador de balcão recebeu e ainda não prestou conta.
        $operadoresPrest = collect();
        if ($prestOperador && $request->input('foco') === 'prestacoes' && auth()->user()->caixaTodos()) {
            $pendOp = Pagamento::where('estornado', false)->where('tipo_mov', '!=', 'saida')->where('meio', '!=', 'desconto')->where('conferido', false)
                ->whereIn('user_id', $opIdsBalcao)
                ->selectRaw("user_id, COUNT(*) as qtd, COALESCE(SUM(valor),0) as total, COALESCE(SUM(CASE WHEN meio='dinheiro' THEN valor ELSE 0 END),0) as dinheiro, COALESCE(SUM(CASE WHEN meio='pix' THEN valor ELSE 0 END),0) as pix")
                ->groupBy('user_id')->get()->keyBy('user_id');
            $ultOp = Pagamento::where('estornado', false)->where('tipo_mov', '!=', 'saida')->where('conferido', true)->whereNotNull('conferido_em')
                ->where(fn ($q) => $q->whereNull('categoria')->orWhere('categoria', '!=', \App\Http\Controllers\ImportacaoController::CATEGORIA))
                ->whereNull('prestacao_id')->whereNull('acerto_lote')->whereIn('user_id', $opIdsBalcao)
                ->selectRaw('user_id, MAX(conferido_em) as em')->groupBy('user_id')->pluck('em', 'user_id');
            $operadoresPrest = \App\Models\User::whereIn('id', $opIdsBalcao)->orderBy('name')->get(['id', 'name'])
                ->map(function ($o) use ($pendOp, $ultOp) {
                    $r = $pendOp[$o->id] ?? null;
                    $tot = (float) ($r->total ?? 0); $din = (float) ($r->dinheiro ?? 0); $pix = (float) ($r->pix ?? 0);
                    return (object) ['op' => $o, 'qtd' => (int) ($r->qtd ?? 0), 'total' => $tot, 'dinheiro' => $din, 'pix' => $pix,
                        'outros' => round($tot - $din - $pix, 2), 'ultima' => $ultOp[$o->id] ?? null];
                })->filter(fn ($x) => $x->qtd > 0 || $x->ultima)->values();
        }

        // Desfazer acerto direto no relatório (por transporte + viagem). Serve p/ acertos antigos.
        $acertoDesfazivel = 0; $podeDesfazerTransporte = false;
        if ($transporteId && auth()->user()->caixaTodos()) {
            $acertoDesfazivel = \App\Models\Passagem::where('embarcacao_id', $transporteId)->where('cancelada', false)->where('acerto_dono', true)
                ->when($viagemId, fn ($q) => $q->where('viagem_id', $viagemId))
                ->when($dataViagem, fn ($q) => $q->whereDate('data_viagem', $dataViagem))->count();
            $podeDesfazerTransporte = $acertoDesfazivel > 0 && ((bool) Tenant::empresa()->config('desfazer_acerto') || auth()->user()->isAdmin() || auth()->user()->isSuper());
        }

        // Acertos recentes (balcão + agente) que podem ser DESFEITOS — só quando a empresa libera.
        $permiteDesfazer = (bool) Tenant::empresa()->config('desfazer_acerto');
        $acertosRecentes = collect();
        if ($permiteDesfazer && auth()->user()->caixaTodos()) {
            $acertosRecentes = Pagamento::whereNotNull('acerto_lote')->where('estornado', false)
                ->whereNull('prestacao_id') // acertos de prestação têm card próprio (histórico)
                ->whereIn('categoria', ['Pagamento ao dono (balcão)', 'Repasse do agente'])
                ->when($inicio, fn ($x) => $x->where('created_at', '>=', $inicio))
                ->when($fim, fn ($x) => $x->where('created_at', '<=', $fim))
                ->with(['embarcacao', 'user'])->orderByDesc('id')->limit(500)->get()
                ->groupBy('acerto_lote')->map(function ($g) {
                    $f = $g->first();
                    $agente = $f->categoria === 'Repasse do agente';
                    return (object) [
                        'lote' => $f->acerto_lote,
                        'emb' => $f->embarcacao,
                        'tipo' => $agente ? 'agente' : 'balcão',
                        'valor' => (float) $g->where('categoria', '!=', 'Débito do dono — abatido')->sum('valor'),
                        'quando' => $f->created_at,
                        'quem' => optional($f->user)->name,
                    ];
                })->values();
        }

        // Histórico de prestações fechadas (card separado das vendas atuais) — mais recentes primeiro.
        $prestacoesFechadas = collect();
        if (auth()->user()->caixaTodos()) {
            $prestacoesFechadas = \App\Models\Prestacao::ativas()
                ->when($transporteId, fn ($q) => $q->where('embarcacao_id', $transporteId))
                // viagem escolhida: só as prestações dessa data (gravada no fechamento ou pelas passagens que ela contém)
                ->when($dataViagem, fn ($q) => $q->where(fn ($w) => $w->whereDate('data_viagem', $dataViagem)
                    ->orWhereIn('id', \App\Models\Passagem::whereDate('data_viagem', $dataViagem)->whereNotNull('prestacao_id')->select('prestacao_id'))))
                ->with('embarcacao')->orderByDesc('fechada_em')->orderByDesc('id')->limit(100)->get();
            // Data(s) de viagem de cada prestação: a gravada no fechamento ou, se fechou "todas pendentes", as datas das passagens.
            $datasPorPrest = \App\Models\Passagem::whereIn('prestacao_id', $prestacoesFechadas->pluck('id'))->whereNotNull('data_viagem')
                ->select('prestacao_id', 'data_viagem')->distinct()->orderBy('data_viagem')->get()->groupBy('prestacao_id');
            $avPorPrest = Pagamento::whereIn('prestacao_id', $prestacoesFechadas->pluck('id'))->where('modulo', 'avulso')->where('momento', 'cadastro')->where('estornado', false)
                ->orderBy('id')->get(['id', 'prestacao_id', 'tipo_mov', 'valor', 'meio', 'descricao', 'categoria', 'created_at'])->groupBy('prestacao_id');
            foreach ($prestacoesFechadas as $pr) {
                $pr->avulsos_js = ($avPorPrest[$pr->id] ?? collect())->map(fn ($a) => [
                    'id' => $a->id, 'tipo' => $a->tipo_mov, 'valor' => (float) $a->valor, 'meio' => (string) $a->meio,
                    'motivo' => trim(($a->categoria ? $a->categoria.' · ' : '').($a->descricao ?? ''), ' ·'),
                    'descricao' => (string) ($a->descricao ?? $a->categoria ?? ''),
                    'data' => optional($a->created_at)->format('d/m H:i'),
                ])->values()->all();
                $ds = $pr->data_viagem
                    ? collect([$pr->data_viagem])
                    : ($datasPorPrest[$pr->id] ?? collect())->pluck('data_viagem');
                $pr->viagens_txt = $ds->map(fn ($d) => \Illuminate\Support\Carbon::parse($d)->format('d/m/Y'))->unique()->implode(', ') ?: '—';
            }
        }

        if ($request->boolean('pdf')) {
            $movs = (clone $base)->with(['user', 'encomenda'])->orderByDesc('id')->limit(2000)->get();
            $canais = Pagamento::CANAIS;
            $passIdsP = $movs->where('modulo', 'passagem')->pluck('origem_id')->filter()->unique()->all();
            $formasP = $passIdsP ? \App\Models\Passagem::whereIn('id', $passIdsP)->pluck('forma', 'id') : collect();
            $linhas = $movs->map(fn ($p) => (object) [
                'data' => $p->created_at,
                'descricao' => trim(($p->user?->name ? $p->user->name.' · ' : '').($p->categoria ?: ucfirst((string) $p->modulo))),
                'ref' => $p->encomenda?->numeroFormatado() ? '#'.$p->encomenda->numeroFormatado() : ($canais[$p->canal] ?? ''),
                'valor' => (float) $p->valor,
                'municipio' => $p->modulo === 'passagem' && (($formasP[$p->origem_id] ?? null) === 'faturado'),
            ]);
            $ent = (float) $porMeio->sum('valor');
            $tot = [
                ['label' => 'Entradas', 'valor' => $ent, 'forte' => true],
                ['label' => 'Saídas', 'valor' => (float) $saidas],
                ['label' => 'Líquido', 'valor' => $ent - (float) $saidas, 'forte' => true],
                ['label' => 'Vendas (bruto)', 'valor' => (float) $vendasBruto],
                ['label' => 'Cancelados ('.(int) ($cancelados->qtd ?? 0).')', 'valor' => (float) ($cancelados->valor ?? 0)],
            ];
            return view('relatorio.prestacao', [
                'empresa' => Tenant::empresa(),
                'titulo' => 'Prestação de contas — Caixa',
                'subtitulo' => $verTodos ? 'Caixa geral da empresa' : ('Caixa · '.auth()->user()->name),
                'periodo' => 'Período: '.\Carbon\Carbon::parse($inicio)->format('d/m/Y').' a '.\Carbon\Carbon::parse($fim)->format('d/m/Y'),
                'linhas' => $linhas,
                'totais' => $tot,
                'assinatura' => auth()->user()->name,
                'voltar' => route('caixa.index'),
                'canceladosLista' => \App\Models\Passagem::where('cancelada', true)
                    ->when($encIds === null && ! $dataViagem, fn ($q) => $q->whereBetween('created_at', [$inicio, $fim]))
                    ->when($viagemId, fn ($q) => $q->where('viagem_id', $viagemId))
                    ->when($userId, fn ($q) => $q->where('user_id', $userId))
                    ->when($transporteId, fn ($q) => $q->where('embarcacao_id', $transporteId))
                    ->when($dataViagem, fn ($q) => $q->whereDate('data_viagem', $dataViagem))
                    ->orderByDesc('id')->limit(300)->get()
                    ->map(fn ($p) => (object) ['data' => $p->created_at, 'numero' => $p->numeroFormatado(), 'trecho' => $p->origem.' → '.$p->destino, 'comprador' => $p->comprador_nome, 'motivo' => $p->motivo_cancelamento, 'valor' => (float) $p->total]),
            ]);
        }

        return view('caixa.index', compact('operadoresPrest', 'prestOperador', 'seguraCaixa', 'emAbertoOperadores', 'porMeio', 'porModulo', 'porOperador', 'porLancha', 'usuarios', 'descontos', 'entregas', 'cadastros', 'movimentos', 'passMov', 'linhasCaixa', 'linhasCaixaGrupos', 'inicio', 'fim', 'periodo', 'userId', 'viagens', 'viagemId', 'verTodos', 'modulo', 'saidas', 'categorias', 'podeAvulso', 'canal', 'transportes', 'cancelados', 'transporteId', 'podeTransporte', 'datasViagem', 'dataViagem', 'donosBalcao', 'acertosRecentes', 'permiteDesfazer', 'prestacaoTransporte', 'prestacoesFechadas', 'comissaoAgencia', 'liquidoAgencia', 'acertoDesfazivel', 'podeDesfazerTransporte', 'avulsosLista', 'pendPorTransporte', 'pendPorData', 'porCategoria', 'viagensTransporte', 'maqProprietarios', 'maqPropPorMeio', 'comissaoProp', 'saidasCaixa', 'ownerShareG'))
            ->with(['meios' => Pagamento::CANAIS, 'entradas' => $porMeio->sum('valor'), 'total' => $porMeio->sum('valor') - $saidas, 'vendasBruto' => $vendasBruto, 'ehRelatorio' => $ehRelatorio]);
    }

    /** Aplica o filtro por canal (PIX dividido em manual/automático). */
    protected function filtrarCanal($q, string $canal)
    {
        return match ($canal) {
            'pix_manual' => $q->where('meio', 'pix')->where(fn ($w) => $w->where('pix_auto', false)->orWhereNull('pix_auto')),
            'pix_auto' => $q->where('meio', 'pix')->where('pix_auto', true),
            'dinheiro', 'debito', 'credito' => $q->where('meio', $canal),
            default => $q,
        };
    }

    /** Registra uma entrada ou saída avulsa no caixa. */
    public function avulso(Request $request)
    {
        abort_unless($request->user()->podeModulo('avulso'), 403, 'Sem permissão para lançar avulso.');
        $data = $request->validate([
            'tipo_mov' => 'required|in:entrada,saida',
            'categoria' => 'nullable|string|max:60',
            'valor' => 'required|numeric|min:0.01',
            'meio' => 'required|in:dinheiro,pix,deposito,debito,credito',
            'descricao' => 'nullable|string|max:200',
            'embarcacao_id' => 'nullable|integer',
            'data_viagem' => 'nullable|date',
        ]);
        // Avulso amarrado a um transporte: pertence à PRESTAÇÃO daquele transporte/viagem, NÃO ao caixa da agência.
        $embId = ! empty($data['embarcacao_id'])
            ? (int) optional(\App\Models\Embarcacao::where('id', $data['embarcacao_id'])->where('empresa_id', Tenant::id())->first())->id
            : null;
        $dataViagemAv = $embId ? ($data['data_viagem'] ?? null) : null;
        $cat = ! empty($data['categoria']) ? AvulsoCategoria::where('nome', $data['categoria'])->first() : null;
        Pagamento::create([
            'empresa_id' => Tenant::id(),
            'modulo' => 'avulso',
            'origem_id' => null,
            'encomenda_id' => null,
            'meio' => $data['meio'],
            'valor' => $data['valor'],
            'user_id' => auth()->id(),
            'momento' => 'cadastro',
            'tipo_mov' => $data['tipo_mov'],
            'categoria' => $data['categoria'] ?? null,
            'descricao' => $data['descricao'] ?? null,
            'embarcacao_id' => $embId,
            'data_viagem' => $dataViagemAv,
            'acerto_conta' => $cat ? (bool) $cat->conta_acerto : true,
            'acerto_pct' => $cat ? (int) $cat->comissao_pct : 0,
        ]);
        return back()->with('ok', ($data['tipo_mov'] === 'entrada' ? 'Entrada' : 'Saída') . ' avulsa registrada.');
    }

    /** Garante que o avulso pode ser editado/excluído pelo caixa (ainda não entrou numa prestação). */
    protected function avulsoDoCaixa(Pagamento $avulso): void
    {
        abort_unless($avulso->empresa_id === Tenant::id(), 404);
        abort_unless($avulso->modulo === 'avulso' && $avulso->momento === 'cadastro' && ! $avulso->estornado, 404);
        abort_if($avulso->prestacao_id, 422, 'Esse avulso já entrou numa prestação — edite por lá.');
    }

    /** Edita um avulso lançado pelo caixa (ainda não prestado). */
    public function avulsoEditar(Request $request, Pagamento $avulso)
    {
        $this->avulsoDoCaixa($avulso);
        $data = $request->validate([
            'tipo_mov' => 'required|in:entrada,saida',
            'categoria' => 'nullable|string|max:60',
            'valor' => 'required|numeric|min:0.01',
            'meio' => 'required|in:dinheiro,pix,deposito,debito,credito',
            'descricao' => 'nullable|string|max:200',
            'embarcacao_id' => 'nullable|integer',
            'data_viagem' => 'nullable|date',
        ]);
        $embId = ! empty($data['embarcacao_id'])
            ? (int) optional(\App\Models\Embarcacao::where('id', $data['embarcacao_id'])->where('empresa_id', Tenant::id())->first())->id
            : null;
        $cat = ! empty($data['categoria']) ? AvulsoCategoria::where('nome', $data['categoria'])->first() : null;
        $avulso->update([
            'tipo_mov' => $data['tipo_mov'],
            'categoria' => $data['categoria'] ?? null,
            'valor' => $data['valor'],
            'meio' => $data['meio'],
            'descricao' => $data['descricao'] ?? null,
            'embarcacao_id' => $embId,
            'data_viagem' => $embId ? ($data['data_viagem'] ?? null) : null,
            'acerto_conta' => $cat ? (bool) $cat->conta_acerto : true,
            'acerto_pct' => $cat ? (int) $cat->comissao_pct : 0,
        ]);

        return back()->with('ok', 'Avulso atualizado.');
    }

    /** Exclui (estorna) um avulso lançado pelo caixa. */
    public function avulsoExcluir(Request $request, Pagamento $avulso)
    {
        $this->avulsoDoCaixa($avulso);
        $avulso->update(['estornado' => true]);

        return back()->with('ok', 'Avulso excluído.');
    }

    /** Resolve o período: hoje | semana | mes | personalizado */
    public static function periodo(Request $request): array
    {
        $p = $request->input('periodo', 'hoje');
        return match ($p) {
            'semana' => [now()->startOfWeek(), now()->endOfWeek(), 'semana'],
            'mes' => [now()->startOfMonth(), now()->endOfMonth(), 'mes'],
            'personalizado' => [
                \Carbon\Carbon::parse($request->input('inicio', now()->toDateString()).' '.$request->input('hora_inicio', '00:00')),
                \Carbon\Carbon::parse($request->input('fim', now()->toDateString()).' '.$request->input('hora_fim', '23:59')),
                'personalizado',
            ],
            default => [now()->startOfDay(), now()->endOfDay(), 'hoje'],
        };
    }
}
