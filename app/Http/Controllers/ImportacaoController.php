<?php

namespace App\Http\Controllers;

use App\Models\Embarcacao;
use App\Models\Importacao;
use App\Models\Pagamento;
use App\Models\Passagem;
use App\Models\Rota;
use App\Models\TipoPassageiro;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ferramentas → Importar manifesto (PDF do sistema antigo). SEM IA.
 * O PDF é lido no navegador (pdf.js); aqui só chegam as linhas já separadas por coluna.
 * As passagens entram EM ABERTO (sem pagamento → não entram em caixa nenhum); o acerto
 * acontece depois na prestação de contas. Cada importação guarda os IDs pra poder desfazer.
 */
class ImportacaoController extends Controller
{
    protected function soAdmin(): void
    {
        $u = auth()->user();
        abort_unless($u && ($u->isAdmin() || $u->isSuper()), 403);
    }

    public function index()
    {
        $this->soAdmin();
        $embarcacoes = Embarcacao::where('ativo', true)->orderBy('nome')->get(['id', 'nome']);
        $importacoes = Importacao::with('usuario:id,name', 'embarcacao:id,nome')->latest()->limit(60)->get();
        return view('importacao.index', compact('embarcacoes', 'importacoes'));
    }

    public function analisar(Request $request)
    {
        $this->soAdmin();
        return response()->json($this->processar($request, false));
    }

    public function importar(Request $request)
    {
        $this->soAdmin();
        $r = $this->processar($request, true);
        return response()->json($r, empty($r['erro']) ? 200 : 422);
    }

    public function excluir(Importacao $importacao)
    {
        $this->soAdmin();
        abort_unless($importacao->empresa_id === Tenant::id(), 404);
        $n = 0;
        DB::transaction(function () use ($importacao, &$n) {
            foreach (array_chunk(array_map('intval', $importacao->passagem_ids ?? []), 200) as $ids) {
                foreach (Passagem::whereIn('id', $ids)->get() as $p) {
                    Pagamento::where('modulo', 'passagem')->where('origem_id', $p->id)->delete();
                    $p->passageiros()->delete();
                    $p->delete();
                    $n++;
                }
            }
            $importacao->delete();
        });
        return back()->with('ok', 'Importação apagada: '.$n.' passagem(ns) removida(s).');
    }

    // ------------------------------------------------------------------ núcleo

    /** Pagamentos lançados pela importação: ficam fora do caixa (o caixa ignora essa categoria). */
    public const CATEGORIA = 'Importação PDF';

    protected static function meioDaForma(string $f): string
    {
        $k = self::k($f);
        if (str_contains($k, 'pix')) return 'pix';
        if (str_contains($k, 'debito')) return 'debito';
        if (str_contains($k, 'cartao') || str_contains($k, 'credito')) return 'credito';
        return 'dinheiro';
    }

    protected static function k($s): string
    {
        return preg_replace('/[^a-z0-9]+/', '', mb_strtolower(Str::ascii(trim((string) $s))));
    }

    protected static function tokens($s): array
    {
        $t = preg_split('/[^a-z0-9]+/', mb_strtolower(Str::ascii((string) $s)));
        return array_values(array_filter($t, fn ($x) => $x !== ''));
    }

    /** Casa o nome do PDF (às vezes abreviado: "S.P.O", "Santo A. Iça") com a cidade cadastrada. */
    protected function acharCidade(string $txt, array $locs, array $mapa): ?string
    {
        $txt = trim($txt);
        if ($txt === '') return null;
        if (! empty($mapa[$txt])) return (string) $mapa[$txt];
        $kt = self::k($txt);
        foreach ($locs as $l) if (self::k($l) === $kt) return $l;
        $stop = ['de', 'do', 'da', 'dos', 'das', 'e'];
        $a = self::tokens($txt);
        $achou = [];
        foreach ($locs as $l) {
            $L = array_values(array_filter(self::tokens($l), fn ($x) => ! in_array($x, $stop, true)));
            $Lall = self::tokens($l);
            $ok = false;
            // sigla: "SPO" = São Paulo (de) Olivença
            if (count($a) === 1 && count($L) >= 2 && strlen($a[0]) === count($L)) {
                $ok = implode('', array_map(fn ($x) => $x[0], $L)) === $a[0];
            }
            // por palavra: "Santo A. Iça" = Santo Antônio (do) Içá
            foreach ([$L, $Lall] as $cand) {
                if ($ok || count($a) !== count($cand) || count($a) < 2) continue;
                $ok = true;
                foreach ($a as $i => $tk) if (! str_starts_with($cand[$i], $tk)) { $ok = false; break; }
            }
            if (! $ok && strlen($kt) >= 4 && str_starts_with(self::k($l), $kt)) $ok = true;
            if ($ok) $achou[] = $l;
        }
        return count($achou) === 1 ? $achou[0] : null;
    }

    protected function acharVendedor(string $nome, $users, array $mapa): ?int
    {
        $nome = trim($nome);
        if ($nome === '') return null;
        if (! empty($mapa[$nome])) return (int) $mapa[$nome];
        $kn = self::k($nome);
        foreach ($users as $u) if (self::k($u->name) === $kn) return $u->id;
        $tn = self::tokens($nome);
        $cands = $users->filter(function ($u) use ($tn) {
            $tu = self::tokens($u->name);
            foreach ($tn as $t) if (! in_array($t, $tu, true)) return false;
            return true;
        });
        if ($cands->count() === 1) return $cands->first()->id;
        return null;
    }

    protected function tipoDaLetra(string $p, $tipos): string
    {
        $p = strtoupper(trim($p));
        $pref = ['A' => 'adult', 'C' => 'crian', 'E' => 'estud', 'I' => 'idos'][$p] ?? null;
        if ($p === 'A' && ($n = $tipos->firstWhere('eh_normal', true))) return $n->nome;
        if ($pref) foreach ($tipos as $t) if (str_starts_with(self::k($t->nome), $pref)) return $t->nome;
        return ['A' => 'Adulto', 'C' => 'Criança', 'E' => 'Estudante', 'I' => 'Idoso'][$p] ?? 'Adulto';
    }

    protected function rotaDe($rotas, string $o, string $d, ?Carbon $data): ?Rota
    {
        $melhor = null; $pts = -1;
        foreach ($rotas as $r) {
            $locs = $r->localidades();
            $io = array_search($o, $locs, true); $id = array_search($d, $locs, true);
            if ($io === false || $id === false) continue;
            $p = 0;
            if ($io < $id) $p += 5;
            $par = $r->paradas->values()[$io] ?? null;
            if ($data && $par && $par->dia_semana !== null && (int) $par->dia_semana === (int) $data->dayOfWeek) $p += 10;
            if ($p > $pts) { $pts = $p; $melhor = $r; }
        }
        return $melhor;
    }

    protected static function dataBr(?string $s): ?Carbon
    {
        $s = trim((string) $s);
        if (! preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $s, $m)) return null;
        try { return Carbon::createFromDate((int) $m[3], (int) $m[2], (int) $m[1])->startOfDay(); } catch (\Throwable $e) { return null; }
    }

    protected function processar(Request $request, bool $gravar): array
    {
        $linhas = (array) $request->input('linhas', []);
        $embId = (int) $request->input('embarcacao_id');
        $emb = $embId ? Embarcacao::find($embId) : null;
        if (! $emb) return ['erro' => 'Escolha o transporte (lancha) do manifesto.'];
        if (! $linhas) return ['erro' => 'Nenhuma linha lida do PDF.'];
        if (count($linhas) > 3000) return ['erro' => 'PDF grande demais (máx. 3000 linhas por vez).'];
        $mapaCid = (array) $request->input('mapa_cidades', []);
        $mapaVend = (array) $request->input('mapa_vendedores', []);
        // pago = lança o recebimento (marcado "Importação PDF": não aparece em caixa nenhum) e a passagem
        // fica paga → entra na Prestação de contas do transporte. aberto = sem pagamento.
        $modo = $request->input('modo') === 'pago' ? 'pago' : 'aberto';

        $rotas = Rota::with('paradas')->where('ativo', true)->where('embarcacao_id', $emb->id)->get();
        if ($rotas->isEmpty()) $rotas = Rota::with('paradas')->where('ativo', true)->get();
        $locs = $rotas->flatMap(fn ($r) => $r->localidades())->map(fn ($x) => (string) $x)->unique()->values()->all();
        $users = User::where('empresa_id', Tenant::id())->orderBy('name')->get(['id', 'name']);
        $tipos = TipoPassageiro::where('ativo', true)->orderBy('ordem')->get();

        // tickets já importados nesse transporte (não duplica se rodar o mesmo PDF de novo)
        $tickets = array_values(array_filter(array_map(fn ($l) => preg_replace('/\D/', '', (string) ($l['ticket'] ?? '')), $linhas)));
        $jaTem = Passagem::where('embarcacao_id', $emb->id)->whereIn('numero_completo', $tickets ?: ['-'])->where('cancelada', false)
            ->pluck('numero_completo')->map(fn ($x) => (string) $x)->flip()->all();

        // cortesia sem trecho ("./."): usa a viagem inteira da rota que sai da cidade mais comum naquela data
        $porData = [];
        foreach ($linhas as $l) {
            if (($l['origem'] ?? '') === '' || preg_match('/cancel/i', (string) ($l['status'] ?? ''))) continue;
            $porData[$l['data_viagem'] ?? ''][] = $l;
        }

        $cidFalta = []; $vendFalta = []; $saida = [];
        $resumo = ['importar' => 0, 'pular' => 0, 'erros' => 0, 'pax' => 0, 'total' => 0.0, 'por_forma' => [], 'modo' => $modo];
        $plano = [];
        foreach ($linhas as $i => $l) {
            $ticket = preg_replace('/\D/', '', (string) ($l['ticket'] ?? ''));
            $status = trim((string) ($l['status'] ?? ''));
            $forma = trim((string) ($l['forma'] ?? ''));
            $valor = round((float) ($l['valor'] ?? 0), 2);
            $row = ['i' => $i, 'ticket' => $ticket, 'nome' => (string) ($l['nome'] ?? ''), 'colo' => $l['colo'] ?? null, 'data' => (string) ($l['data_viagem'] ?? ''),
                'trecho' => (string) ($l['trecho'] ?? ''), 'valor' => $valor, 'status' => $status, 'forma' => $forma, 'lugar' => (string) ($l['lugar'] ?? ''),
                'vendedor' => (string) ($l['vendedor'] ?? ''), 'acao' => 'importar', 'motivo' => '', 'avisos' => []];

            if (preg_match('/cancel/i', $status) || preg_match('/cancel/i', $forma)) { $row['acao'] = 'pular'; $row['motivo'] = 'Cancelada no sistema antigo'; }
            elseif ($ticket === '') { $row['acao'] = 'erro'; $row['motivo'] = 'Sem número do ticket'; }
            elseif (isset($jaTem[$ticket])) { $row['acao'] = 'pular'; $row['motivo'] = 'Já importado antes'; }
            elseif (trim($row['nome']) === '') { $row['acao'] = 'erro'; $row['motivo'] = 'Sem nome do passageiro'; }

            $data = self::dataBr($row['data']);
            if ($row['acao'] === 'importar' && ! $data) { $row['acao'] = 'erro'; $row['motivo'] = 'Data da viagem inválida'; }

            $o = null; $d = null;
            if ($row['acao'] === 'importar') {
                $oTxt = trim((string) ($l['origem'] ?? '')); $dTxt = trim((string) ($l['destino'] ?? ''));
                if ($oTxt === '' || $dTxt === '') {
                    // "./." (cortesia): pega a cidade de saída mais comum do dia e a rota inteira dela
                    $cont = [];
                    foreach ($porData[$row['data']] ?? [] as $x) { $cont[$x['origem']] = ($cont[$x['origem']] ?? 0) + 1; }
                    arsort($cont);
                    $oTxt = (string) (array_key_first($cont) ?? '');
                    $oc = $this->acharCidade($oTxt, $locs, $mapaCid);
                    if ($oc) {
                        foreach ($rotas as $r) { $lc = $r->localidades(); if (($lc[0] ?? null) === $oc && count($lc) > 1) { $o = $oc; $d = end($lc); break; } }
                        if (! $d) {
                            $paresD = [];
                            foreach ($porData[$row['data']] ?? [] as $x) if ($x['origem'] === $oTxt) $paresD[$x['destino']] = 1;
                            foreach (array_keys($paresD) as $dt) { $dc = $this->acharCidade($dt, $locs, $mapaCid); if ($dc) { $o = $oc; $d = $dc; } }
                        }
                    }
                    $row['avisos'][] = 'Trecho "./." → viagem inteira';
                    if (! $o || ! $d) { $row['acao'] = 'erro'; $row['motivo'] = 'Não deu pra deduzir o trecho da cortesia'; }
                } else {
                    $o = $this->acharCidade($oTxt, $locs, $mapaCid);
                    $d = $this->acharCidade($dTxt, $locs, $mapaCid);
                    if (! $o) $cidFalta[$oTxt] = true;
                    if (! $d) $cidFalta[$dTxt] = true;
                    if (! $o || ! $d) { $row['acao'] = 'erro'; $row['motivo'] = 'Cidade não encontrada: '.(! $o ? $oTxt : $dTxt); }
                }
            }

            $rota = null;
            if ($row['acao'] === 'importar') {
                $rota = $this->rotaDe($rotas, $o, $d, $data);
                if (! $rota) { $row['acao'] = 'erro'; $row['motivo'] = 'Nenhuma rota de '.$emb->nome.' faz '.$o.' → '.$d; }
            }

            $userId = $this->acharVendedor($row['vendedor'], $users, $mapaVend);
            if (! $userId && $row['vendedor'] !== '') { $vendFalta[$row['vendedor']] = true; if ($row['acao'] === 'importar') $row['avisos'][] = 'Vendedor não achado → fica no seu nome'; }

            $row['origem'] = $o; $row['destino'] = $d;
            $row['tipo'] = $this->tipoDaLetra((string) ($l['p'] ?? 'A'), $tipos);
            $resumo[$row['acao'] === 'importar' ? 'importar' : ($row['acao'] === 'pular' ? 'pular' : 'erros')]++;
            if ($row['acao'] === 'importar') {
                $resumo['pax'] += 1 + (! empty($row['colo']) ? 1 : 0);
                $resumo['total'] += $valor;
                $resumo['por_forma'][$forma ?: '—'] = round(($resumo['por_forma'][$forma ?: '—'] ?? 0) + $valor, 2);
                $plano[] = compact('l', 'row', 'rota', 'data', 'userId');
            }
            $saida[] = $row;
        }
        $resumo['total'] = round($resumo['total'], 2);

        $base = [
            'linhas' => $saida, 'resumo' => $resumo,
            'cidades_faltando' => array_keys($cidFalta), 'vendedores_faltando' => array_keys($vendFalta),
            'localidades' => $locs, 'usuarios' => $users->map(fn ($u) => ['id' => $u->id, 'nome' => $u->name])->values(),
        ];
        if (! $gravar) return $base;
        if (! $plano) return $base + ['erro' => 'Nada pra importar (tudo cancelado, já importado ou com erro).'];

        $meuId = (int) auth()->id();
        $ids = [];
        $imp = DB::transaction(function () use ($plano, $emb, $meuId, &$ids, $request, $resumo, $modo) {
            foreach ($plano as $it) {
                ['l' => $l, 'row' => $row, 'rota' => $rota, 'data' => $data, 'userId' => $userId] = $it;
                $viagemId = null;
                try { $viagemId = optional($rota->viagemPara($data))->id; } catch (\Throwable $e) {}
                $compra = self::dataBr($l['data_compra'] ?? null);
                $obs = trim(implode(' · ', array_filter([
                    'Importado do PDF',
                    'Ticket '.$row['ticket'],
                    $row['status'] ? 'Status: '.$row['status'] : null,
                    $row['forma'] ? 'Forma: '.$row['forma'] : null,
                    ! empty($l['cliente']) ? 'Cliente: '.$l['cliente'] : null,
                    ! empty($l['agencia']) ? 'Agência: '.$l['agencia'] : null,
                    $row['vendedor'] ? 'Vendedor: '.$row['vendedor'] : null,
                    ($row['trecho'] === './.') ? 'Trecho original ./.' : null,
                ])));
                $lugar = strtoupper(preg_replace('/\s+/', '', (string) $row['lugar']));
                $p = new Passagem([
                    'numero' => (int) $row['ticket'],
                    'numero_completo' => $row['ticket'],
                    'embarcacao_id' => $emb->id,
                    'viagem_id' => $viagemId,
                    'rota_id' => $rota->id,
                    'data_viagem' => $data->toDateString(),
                    'origem' => $row['origem'],
                    'destino' => $row['destino'],
                    'tipo' => $lugar !== '' ? 'poltrona' : 'rede',
                    'comprador_nome' => $row['nome'],
                    'forma' => 'avista',
                    'parcelas' => 1,
                    'observacao' => mb_substr($obs, 0, 1000),
                    'desconto' => 0,
                    'user_id' => $userId ?: $meuId,
                    'origem_offline' => false,
                    'criada_no_aparelho_em' => $compra ? $compra->copy()->setTime(12, 0) : null,
                ]);
                if ($compra) { $p->created_at = $compra->copy()->setTime(12, 0); }
                $p->save();
                $pax = $p->passageiros()->create([
                    'nome' => mb_strtoupper(trim($row['nome'])),
                    'tipo' => $row['tipo'],
                    'percentual' => 100,
                    'checkin' => true,
                    'poltrona' => $lugar !== '' ? $lugar : null,
                    'valor_passagem' => $row['valor'],
                    'valor_taxa' => 0,
                    'valor_alimentacao' => 0,
                    'valor_integral' => $row['valor'],
                    'valor_total' => $row['valor'],
                ]);
                if (! empty($row['colo'])) {
                    $p->passageiros()->create([
                        'nome' => mb_strtoupper(trim((string) $row['colo'])), 'tipo' => 'Bebê de colo', 'papel' => 'colo', 'colo_de_id' => $pax->id,
                        'percentual' => 0, 'checkin' => true, 'poltrona' => null,
                        'valor_passagem' => 0, 'valor_taxa' => 0, 'valor_alimentacao' => 0, 'valor_integral' => 0, 'valor_total' => 0,
                        'observacao' => 'Colo de '.trim($row['nome']),
                    ]);
                }
                if ($modo === 'pago' && $row['valor'] > 0.009) {
                    $pg = new Pagamento([
                        'empresa_id' => $p->empresa_id,
                        'modulo' => 'passagem',
                        'origem_id' => $p->id,
                        'encomenda_id' => null,
                        'meio' => self::meioDaForma($row['forma']),
                        'pix_auto' => false,
                        'valor' => $row['valor'],
                        'user_id' => $userId ?: $meuId,
                        'momento' => 'cadastro',
                        'tipo_mov' => 'entrada',
                        'categoria' => self::CATEGORIA,
                        'conferido' => true,
                        'conferido_em' => now(),
                    ]);
                    if ($compra) $pg->created_at = $compra->copy()->setTime(12, 0);
                    $pg->save();
                }
                $p->recalcular();
                $ids[] = $p->id;
            }
            return Importacao::create([
                'user_id' => $meuId,
                'embarcacao_id' => $emb->id,
                'arquivo' => mb_substr((string) $request->input('arquivo'), 0, 190),
                'titulo' => mb_substr((string) $request->input('titulo'), 0, 190),
                'qtd_passagens' => count($ids),
                'qtd_passageiros' => $resumo['pax'],
                'total' => $resumo['total'],
                'passagem_ids' => $ids,
                'resumo' => $resumo,
            ]);
        });

        return $base + ['ok' => true, 'importacao_id' => $imp->id, 'criadas' => count($ids)];
    }
}
