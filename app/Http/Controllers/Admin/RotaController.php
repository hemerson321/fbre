<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Embarcacao;
use App\Models\Localidade;
use App\Models\Rota;
use App\Models\TabelaPreco;
use App\Models\TrechoPreco;
use App\Support\Tenant;
use Illuminate\Http\Request;

class RotaController extends Controller
{
    public function index()
    {
        $empresa = Tenant::empresa();
        TrechoPreco::curarOrfaos();
        return view('admin.rotas', [
            'rotas' => Rota::with(['paradas', 'embarcacao'])->orderBy('ordem')->orderBy('nome')->get(),
            'embarcacoes' => Embarcacao::orderBy('nome')->get(),
            'tiposPassageiro' => \App\Models\TipoPassageiro::where('ativo', true)
                ->orderBy('eh_normal', 'desc')->orderBy('ordem')->orderBy('nome')->get(),
            'trechoPrecosMapa' => TrechoPreco::where('ativo', true)
                ->get(['origem', 'destino', 'tipo_passageiro_id', 'tarifa', 'alimentacao', 'integral'])
                ->mapWithKeys(fn ($r) => [mb_strtolower($r->origem.'|'.$r->destino.'|'.$r->tipo_passageiro_id) => ['tarifa' => (float) $r->tarifa, 'alim' => (float) $r->alimentacao, 'integral' => (float) $r->integral]])
                ->toArray(),
            'usaAlimentacao' => (bool) $empresa->config('usa_alimentacao', false),
            'usaTarifaTransporte' => (bool) $empresa->config('usa_tarifa_transporte', true),
            'usaDescontoTabela' => (bool) $empresa->config('usa_desconto_tabela', true),
            'localidades' => Rota::todasLocalidades(),
            'dias' => Rota::DIAS,
        ]);
    }

    public function reordenar(Request $request)
    {
        $ids = (array) $request->input('ordem', []);
        foreach (array_values($ids) as $i => $id) {
            Rota::where('id', (int) $id)->update(['ordem' => $i]);
        }
        return response()->json(['ok' => true]);
    }

    /** Converte "Dom".."Sab" (ou nome completo) em 0..6; vazio/numero/desconhecido => null (rota aberta). */
    private static function diaSemanaDe(string $txt): ?int
    {
        $t = mb_strtolower(trim($txt));
        if ($t === '') return null;
        $map = ['dom' => 0, 'seg' => 1, 'ter' => 2, 'qua' => 3, 'qui' => 4, 'sex' => 5, 'sab' => 6,
                'domingo' => 0, 'segunda' => 1, 'terca' => 2, 'quarta' => 3, 'quinta' => 4, 'sexta' => 5, 'sabado' => 6];
        $t = strtr($t, ['ç' => 'c', 'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'â' => 'a', 'ê' => 'e']);
        return $map[\Illuminate\Support\Str::substr($t, 0, 3)] ?? ($map[$t] ?? null);
    }

    public function modeloCsv()
    {
        // Exporta o CADASTRO REAL de rotas (todas as paradas: localidade, hora e dia da semana),
        // com a coluna "embarcacao" EM BRANCO: o usuario so preenche o barco e reimporta.
        $dias = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sab'];
        $esc = function ($v) {
            $v = (string) $v;
            return (strpbrk($v, ",\"\n") !== false) ? '"'.str_replace('"', '""', $v).'"' : $v;
        };
        $linhas = ["embarcacao,rota,ordem,localidade,hora,dia_semana"];
        $rotas = Rota::with(['paradas' => fn ($q) => $q->orderBy('ordem')])->orderBy('nome')->get();
        foreach ($rotas as $rt) {
            foreach ($rt->paradas as $p) {
                $hora = $p->hora ? \Illuminate\Support\Str::substr((string) $p->hora, 0, 5) : '';
                $dia = ($p->dia_semana !== null && isset($dias[(int) $p->dia_semana])) ? $dias[(int) $p->dia_semana] : '';
                $linhas[] = implode(',', ['', $esc($rt->nome), (int) $p->ordem, $esc($p->localidade), $hora, $dia]);
            }
        }
        // Sem rotas ainda: devolve um exemplo pra orientar o preenchimento.
        if (count($linhas) === 1) {
            $linhas[] = ',Manaus - Tabatinga,1,Manaus,05:00,Dom';
            $linhas[] = ',Manaus - Tabatinga,2,Codajas,11:30,Dom';
            $linhas[] = ',Manaus - Tabatinga,3,Coari,14:30,Dom';
            $linhas[] = ',Manaus - Tabatinga,4,Tefe,,';
        }
        $csv = implode("\n", $linhas)."\n";
        return response("\xEF\xBB\xBF".$csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="cadastro-rotas.csv"',
        ]);
    }

    public function importar(Request $request)
    {
        abort_unless(auth()->user()->isAdmin() || auth()->user()->isSuper(), 403);
        $request->validate(['arquivo' => 'required|file|max:8192']);
        $linhas = file($request->file('arquivo')->getRealPath(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        if (! $linhas) return back()->with('erro', 'Arquivo vazio.');
        if (stripos($linhas[0], 'embarcacao') !== false) array_shift($linhas);
        $barcoPadrao = trim((string) $request->input('barco', ''));

        $embCache = []; $rotaCache = []; $nE = 0; $nR = 0; $nP = 0;
        \Illuminate\Support\Facades\DB::transaction(function () use ($linhas, $barcoPadrao, &$embCache, &$rotaCache, &$nE, &$nR, &$nP) {
            foreach ($linhas as $linha) {
                $c = array_map(fn ($x) => trim((string) $x), str_getcsv($linha));
                [$emb, $rota, $ordem, $loc, $hora, $diaTxt] = array_pad($c, 6, '');
                if ($emb === '' && $barcoPadrao !== '') $emb = $barcoPadrao; // barco escolhido no form
                if ($emb === '' || $rota === '' || $loc === '') continue;

                $ek = mb_strtolower($emb);
                if (! isset($embCache[$ek])) {
                    $e = Embarcacao::firstOrCreate(['nome' => $emb], ['ativo' => true, 'comissao_empresa_pct' => 10]);
                    if ($e->wasRecentlyCreated) $nE++;
                    $embCache[$ek] = $e;
                }
                $e = $embCache[$ek];

                $rk = $ek.'|'.mb_strtolower($rota);
                if (! isset($rotaCache[$rk])) {
                    $rt = Rota::firstOrCreate(['nome' => $rota, 'embarcacao_id' => $e->id], ['ativo' => true]);
                    if ($rt->wasRecentlyCreated) { $nR++; }
                    else { \App\Models\RotaParada::where('rota_id', $rt->id)->delete(); } // re-import limpa paradas antigas
                    $rotaCache[$rk] = $rt;
                }
                $rt = $rotaCache[$rk];

                \App\Models\RotaParada::create([
                    'rota_id' => $rt->id,
                    'ordem' => (int) ($ordem ?: 0),
                    'localidade' => $loc,
                    'hora' => $hora !== '' ? $hora : null,
                    'dia_semana' => self::diaSemanaDe($diaTxt), // aceita Dom..Sab (ou vazio = rota aberta)
                ]);
                $nP++;
            }
        });

        return back()->with('ok', "Importado: {$nE} embarcações novas, {$nR} rotas novas, {$nP} paradas.");
    }

    protected function dadosDatasFixas(Request $request): array
    {
        $datas = array_values(array_unique(array_filter(array_map(fn ($d) => substr((string) $d, 0, 10), (array) $request->input('datas_fixas', [])))));
        sort($datas);

        return [
            'datas_fixas' => $datas,
            'datas_fixas_ativo' => (bool) $request->boolean('datas_fixas_ativo') && count($datas) > 0,
            'datas_fixas_auto' => (bool) $request->boolean('datas_fixas_auto'),
        ];
    }

    public function store(Request $request)
    {
        $data = $this->validar($request);
        $rota = Rota::create(['nome' => $data['nome'], 'embarcacao_id' => $data['embarcacao_id'] ?? null, 'descricao' => $data['descricao'] ?? null] + $this->dadosDatasFixas($request));
        $this->salvarParadas($rota, $data['paradas']);
        $this->salvarPrecos($data['precos'] ?? [], $data['paradas']);
        return back()->with('ok', "Rota {$rota->nome} criada.");
    }

    public function update(Request $request, Rota $rota)
    {
        abort_unless($rota->empresa_id === \App\Support\Tenant::id(), 404);
        $data = $this->validar($request);
        $rota->update(['nome' => $data['nome'], 'embarcacao_id' => $data['embarcacao_id'] ?? null, 'descricao' => $data['descricao'] ?? null] + $this->dadosDatasFixas($request));
        $rota->paradas()->delete();
        $this->salvarParadas($rota, $data['paradas']);
        $this->salvarPrecos($data['precos'] ?? [], $data['paradas']);
        return back()->with('ok', 'Rota atualizada.');
    }

    public function toggle(Rota $rota)
    {
        abort_unless($rota->empresa_id === \App\Support\Tenant::id(), 404);
        $rota->update(['ativo' => ! $rota->ativo]);
        return back()->with('ok', $rota->ativo ? 'Rota ativada.' : 'Rota desativada.');
    }

    public function excluir(Rota $rota)
    {
        abort_unless($rota->empresa_id === Tenant::id(), 404);
        $viagemIds = $rota->viagens()->pluck('id');
        $temUso = \App\Models\Passagem::where('rota_id', $rota->id)->exists()
            || ($viagemIds->isNotEmpty() && (\App\Models\Passagem::whereIn('viagem_id', $viagemIds)->exists() || \App\Models\Encomenda::whereIn('viagem_id', $viagemIds)->exists()));
        if ($temUso) {
            $rota->update(['ativo' => false]);
            return back()->with('erro', 'Rota com passagens/encomendas registradas — nao pode ser excluida, foi desativada.');
        }
        $rota->paradas()->delete();
        $rota->viagens()->delete();
        $rota->delete();
        return back()->with('ok', 'Rota excluida.');
    }

    /** Duplica uma rota (paradas) para cadastrar outro transporte sem refazer tudo. */
    public function duplicar(Rota $rota)
    {
        abort_unless($rota->empresa_id === \App\Support\Tenant::id(), 404);
        $nova = Rota::create([
            'nome' => mb_substr($rota->nome.' (copia)', 0, 80),
            'embarcacao_id' => null,
            'descricao' => $rota->descricao,
        ]);
        foreach ($rota->paradas()->orderBy('ordem')->get() as $p) {
            $nova->paradas()->create([
                'ordem' => $p->ordem,
                'localidade' => $p->localidade,
                'dia_semana' => $p->dia_semana,
                'hora' => $p->hora,
            ]);
        }
        return redirect()->route('admin.rotas', ['editar' => $nova->id])
            ->with('ok', 'Rota copiada de "'.$rota->nome.'". Ajuste a embarcacao e os dias e salve.');
    }

    protected function validar(Request $request): array
    {
        return $request->validate([
            'nome' => 'required|string|max:80',
            'embarcacao_id' => 'nullable|integer',
            'descricao' => 'nullable|string|max:255',
            'datas_fixas' => 'nullable|array',
            'datas_fixas.*' => 'date',
            'datas_fixas_ativo' => 'nullable|boolean',
            'datas_fixas_auto' => 'nullable|boolean',
            'paradas' => 'required|array|min:2',
            'paradas.*.localidade' => 'required|string|max:80',
            'paradas.*.dia_semana' => 'nullable|integer|between:0,6',
            'paradas.*.hora' => 'nullable',
            'precos' => 'nullable|array',
            'precos.*.origem' => 'required_with:precos|string|max:80',
            'precos.*.destino' => 'required_with:precos|string|max:80',
            'precos.*.tipo_id' => 'required_with:precos|integer',
            'precos.*.tarifa' => 'nullable|numeric|min:0',
            'precos.*.alim' => 'nullable|numeric|min:0',
            'precos.*.integral' => 'nullable|numeric|min:0',
        ]);
    }

    /** Salva o preço por TIPO de cada trecho (origem→destino) em trecho_precos. */
    protected function salvarPrecos(array $precos, array $paradas = []): void
    {
        $empresaId = Tenant::id();

        // pares (origem,destino) da rota — para limpar antes de regravar (reflete o editor)
        $cidades = [];
        foreach ($paradas as $p) {
            $c = trim($p['localidade'] ?? '');
            if ($c !== '') $cidades[] = $c;
        }
        $n = count($cidades);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $o = $cidades[$i];
                $d = $cidades[$j];
                if (mb_strtolower($o) === mb_strtolower($d)) continue;
                TrechoPreco::where('empresa_id', $empresaId)
                    ->whereRaw('LOWER(origem)=?', [mb_strtolower($o)])
                    ->whereRaw('LOWER(destino)=?', [mb_strtolower($d)])
                    ->delete();
            }
        }

        foreach ($precos as $pr) {
            $o = trim($pr['origem'] ?? '');
            $d = trim($pr['destino'] ?? '');
            $tipoId = (int) ($pr['tipo_id'] ?? 0);
            $tarifa = (float) ($pr['tarifa'] ?? 0);
            $alim = (float) ($pr['alim'] ?? 0);
            $integral = (float) ($pr['integral'] ?? 0);
            if ($o === '' || $d === '' || $tipoId <= 0 || mb_strtolower($o) === mb_strtolower($d)) continue;
            if ($tarifa <= 0 && $alim <= 0 && $integral <= 0) continue;
            if ($integral <= 0) $integral = $tarifa + $alim;
            TrechoPreco::updateOrCreate(
                ['empresa_id' => $empresaId, 'origem' => $o, 'destino' => $d, 'tipo_passageiro_id' => $tipoId],
                ['tarifa' => $tarifa, 'alimentacao' => $alim, 'integral' => $integral, 'ativo' => true],
            );
        }
    }

    protected function salvarParadas(Rota $rota, array $paradas): void
    {
        $ordem = 1;
        foreach ($paradas as $p) {
            if (empty($p['localidade'])) continue;
            $rota->paradas()->create([
                'ordem' => $ordem++,
                'localidade' => $p['localidade'],
                'dia_semana' => ($p['dia_semana'] ?? '') === '' ? null : (int) $p['dia_semana'],
                'hora' => $p['hora'] ?: null,
            ]);
        }
    }
}
