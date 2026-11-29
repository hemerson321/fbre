<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Administração → Backup / Importar banco.
 * EXPORTA o banco inteiro (todas as tabelas, todas as empresas) + opcionalmente os arquivos
 * (logos, fotos, mídias de storage/app/public) num .zip.
 * Também dá pra exportar SÓ UMA EMPRESA: vai só a linha dela em `empresas`, as linhas com o
 * `empresa_id` dela nas outras tabelas, e só os arquivos citados nesses dados (logo, fotos…).
 * Esse backup, ao importar, substitui apenas os dados daquela empresa (DELETE dela + INSERT),
 * sem derrubar as outras — serve pra migrar uma empresa de um servidor pro outro.
 * IMPORTA tudo ou só os grupos escolhidos (ex.: só usuários). Cada tabela escolhida é SUBSTITUÍDA
 * pela do arquivo. Antes de importar, salva automaticamente um backup do estado atual.
 * Só super admin (ou admin em instalação de empresa única), porque mexe em dados de todo mundo.
 */
class BackupController extends Controller
{
    /**
     * Tabelas de sistema que não vão no backup (sessão/cache/fila): restaurá-las derrubaria quem
     * está logado. A fila_impressao também fica fora: é transitória, os "dados" de cada impressão
     * são enormes (estouravam o pacote do MySQL na importação) e restaurá-la poderia reimprimir.
     */
    protected const PULAR = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'fila_impressao'];

    /** Tabelas sem empresa_id que pertencem à empresa pelo pai: filha => [tabela pai, coluna da filha]. */
    protected const FILHAS = [
        'encomenda_itens' => ['encomendas', 'encomenda_id'],
        'passagem_passageiros' => ['passagens', 'passagem_id'],
        'rota_paradas' => ['rotas', 'rota_id'],
    ];

    /** Grupos pra escolher o que importar. Tabela que não estiver aqui cai em "Outros". */
    public const GRUPOS = [
        'Empresa e configurações' => ['empresas', 'migrations', 'tipos_passageiro', 'tabela_precos', 'setores', 'avulso_categorias', 'estacoes', 'produtos', 'pagamento_apis', 'whatsapp_conexoes', 'llm_provedores', 'agentes'],
        'Usuários' => ['users', 'password_reset_tokens', 'personal_access_tokens'],
        'Transportes, rotas e preços' => ['embarcacoes', 'rotas', 'rota_paradas', 'viagens', 'localidades', 'trecho_precos', 'camarotes', 'camarote_precos', 'taxas_embarque', 'poltronas_bloqueadas', 'poltrona_holds'],
        'Passagens e clientes' => ['passagens', 'passagem_passageiros', 'pessoas', 'pre_cadastros', 'auto_links', 'orcamentos', 'importacoes'],
        'Encomendas e fretes' => ['encomendas', 'encomenda_itens', 'eventos', 'capturas', 'fretes', 'frete_itens', 'frete_veiculos'],
        'Caixa e financeiro' => ['pagamentos', 'prestacoes', 'cobrancas', 'clientes_faturado'],
        'Atendimento (WhatsApp)' => ['conversas', 'mensagens', 'atend_telas', 'atend_respostas', 'atend_etiquetas', 'atend_agendadas', 'agente_usos'],
        'Marketing / telas' => ['marketing_audios', 'marketing_disparos', 'marketing_programacoes', 'marketing_terminais', 'signage_midias', 'signage_telas'],
    ];

    protected function pode(): void
    {
        $u = auth()->user();
        abort_unless($u && ($u->isSuper() || (config('fbre.single') && $u->isAdmin())), 403, 'Só o super admin pode exportar/importar o banco inteiro.');
    }

    protected function pasta(): string
    {
        $p = storage_path('app/backups');
        File::ensureDirectoryExists($p);
        return $p;
    }

    protected static function grupoDe(string $t): string
    {
        foreach (self::GRUPOS as $g => $ts) if (in_array($t, $ts, true)) return $g;
        return 'Outros';
    }

    public function index(Request $request)
    {
        $this->pode();
        $arquivos = collect(File::files($this->pasta()))
            ->filter(fn ($f) => preg_match('/\.(zip|sql\.gz)$/', $f->getFilename()))
            ->sortByDesc(fn ($f) => $f->getMTime())
            ->map(fn ($f) => ['nome' => $f->getFilename(), 'tamanho' => $f->getSize(), 'data' => date('d/m/Y H:i', $f->getMTime())])
            ->values();

        // passo 2 do importar: arquivo escolhido → mostra o que tem nele pra marcar
        $escolhido = null;
        if ($request->filled('arquivo')) {
            $nome = basename((string) $request->input('arquivo'));
            if (is_file($this->pasta().'/'.$nome)) {
                try { $escolhido = $this->conteudo($nome); } catch (\Throwable $e) { session()->flash('erro', $e->getMessage()); }
            }
        }
        $empresas = DB::table('empresas')->orderBy('nome')->get(['id', 'nome']);
        return view('admin.backup', compact('arquivos', 'escolhido', 'empresas'));
    }

    public function exportar(Request $request)
    {
        $this->pode();
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');
        $empresaId = (int) $request->input('empresa_id') ?: null;
        $prefixo = 'backup';
        if ($empresaId) {
            $emp = DB::table('empresas')->find($empresaId);
            abort_unless($emp, 404, 'Empresa não encontrada.');
            $prefixo = 'backup-empresa-'.preg_replace('/[^a-z0-9]+/', '-', mb_strtolower(\Illuminate\Support\Str::ascii($emp->nome)));
        }
        $nome = $this->gerar($prefixo, $request->boolean('com_arquivos'), $empresaId);
        return response()->download($this->pasta().'/'.$nome);
    }

    public function baixar(string $arquivo)
    {
        $this->pode();
        $p = $this->pasta().'/'.basename($arquivo);
        abort_unless(is_file($p), 404);
        return response()->download($p);
    }

    public function excluir(string $arquivo)
    {
        $this->pode();
        $p = $this->pasta().'/'.basename($arquivo);
        if (is_file($p)) @unlink($p);
        return redirect()->route('admin.backup')->with('ok', 'Backup apagado: '.basename($arquivo));
    }

    /** Passo 1 do importar: recebe o arquivo e volta pra tela com a lista do que tem nele. */
    public function enviar(Request $request)
    {
        $this->pode();
        $request->validate(['arquivo' => 'required|file|max:204800']);
        $orig = $request->file('arquivo')->getClientOriginalName();
        if (! preg_match('/\.(zip|sql\.gz)$/i', $orig)) return back()->with('erro', 'O arquivo tem que ser o .zip (ou .sql.gz) gerado aqui no backup.');
        $nome = 'enviado-'.date('Ymd-His').'-'.preg_replace('/[^A-Za-z0-9._-]+/', '_', $orig);
        $request->file('arquivo')->move($this->pasta(), $nome);
        return redirect()->route('admin.backup', ['arquivo' => $nome]);
    }

    /** Passo 2: importa tudo ou só as tabelas marcadas (+ arquivos, se pedido). */
    public function importar(Request $request)
    {
        $this->pode();
        $nome = basename((string) $request->input('arquivo'));
        $volta = redirect()->route('admin.backup', ['arquivo' => $nome]);
        if (! is_file($this->pasta().'/'.$nome)) return redirect()->route('admin.backup')->with('erro', 'Backup não encontrado.');
        if (mb_strtoupper(trim((string) $request->input('confirmar'))) !== 'IMPORTAR') return $volta->with('erro', 'Digite IMPORTAR para confirmar.');
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');

        $info = $this->conteudo($nome);
        $sel = $request->input('modo') === 'tudo' ? $info['tabelas'] : array_values(array_intersect((array) $request->input('tabelas', []), $info['tabelas']));
        $comArquivos = $request->input('modo') === 'tudo' ? $info['arquivos'] > 0 : $request->boolean('com_arquivos');
        if (! $sel && ! $comArquivos) return $volta->with('erro', 'Marque pelo menos um grupo pra importar.');

        // segurança: guarda o estado atual (só banco) antes de mexer
        $antes = $this->gerar('antes-de-importar', false);

        $ok = 0;
        [$sqlGz, $tmp] = $this->abrirSql($nome);
        $h = gzopen($sqlGz, 'rb');
        $pdo = DB::connection()->getPdo();
        $selSet = array_flip($sel);
        // backup de uma empresa só = só DELETE/INSERT (sem DDL): dá pra rodar numa transação,
        // então ou importa tudo ou não muda nada
        $transacao = ! empty($info['empresa']);
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
            $pdo->exec("SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO'");
            if ($transacao) $pdo->beginTransaction();
            $tabela = null; $buf = '';
            while (($linha = gzgets($h)) !== false) {
                $buf .= $linha;
                if (! str_ends_with($buf, "\n") && ! gzeof($h)) continue;
                $sql = trim($buf); $buf = '';
                if ($sql === '') continue;
                if (str_starts_with($sql, '-- tabela ')) { $tabela = trim(substr($sql, 10)); continue; }
                if (str_starts_with($sql, '--')) continue;
                if ($tabela === null || ! isset($selSet[$tabela])) continue;
                $pdo->exec($sql);
                $ok++;
            }
            if ($transacao) $pdo->commit();
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        } catch (\Throwable $e) {
            if ($transacao) { try { $pdo->rollBack(); } catch (\Throwable $e2) {} }
            try { $pdo->exec('SET FOREIGN_KEY_CHECKS=1'); } catch (\Throwable $e2) {}
            gzclose($h); if ($tmp) @unlink($tmp);
            report($e);
            $dica = str_contains($e->getMessage(), 'Duplicate entry')
                ? ' Parece conflito de códigos (ids) com dados que já existem aqui de outra empresa — nesse caso, importe numa instalação que veio do mesmo banco, ou me chame pra resolver.'
                : '';
            $msg = 'Falhou na tabela "'.$tabela.'": '.mb_substr($e->getMessage(), 0, 400).$dica;
            $msg .= $transacao
                ? ' — nada foi alterado (a importação por empresa desfaz tudo quando falha). O estado anterior também está salvo em "'.$antes.'".'
                : ' — o estado anterior foi salvo em "'.$antes.'" (dá pra importar ele de volta).';
            return $volta->with('erro', $msg);
        }
        gzclose($h); if ($tmp) @unlink($tmp);

        $nArq = $comArquivos ? $this->restaurarArquivos($nome) : 0;
        try { \Illuminate\Support\Facades\Artisan::call('cache:clear'); } catch (\Throwable $e) {}

        return redirect()->route('admin.backup')->with('ok', 'Importado de "'.$nome.'": '.count($sel).' tabela(s), '.$ok.' comando(s)'.($comArquivos ? ', '.$nArq.' arquivo(s)' : '').'. Backup de segurança do estado anterior: "'.$antes.'".');
    }

    // ------------------------------------------------------------------

    protected function tabelasDoBanco(): array
    {
        $db = DB::connection()->getDatabaseName();
        return collect(DB::select('SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ? ORDER BY TABLE_NAME', [$db, 'BASE TABLE']))
            ->pluck('t')->map(fn ($x) => (string) $x)->all();
    }

    /** Devolve [caminho do .sql.gz, temporário a apagar ou null]. */
    protected function abrirSql(string $nome): array
    {
        $p = $this->pasta().'/'.$nome;
        if (str_ends_with(strtolower($nome), '.sql.gz')) return [$p, null];
        $z = new \ZipArchive();
        if ($z->open($p) !== true) throw new \RuntimeException('Não consegui abrir o .zip.');
        $dados = $z->getStream('banco.sql.gz');
        if (! $dados) { $z->close(); throw new \RuntimeException('O .zip não tem o banco.sql.gz — não é um backup desta ferramenta.'); }
        $tmp = tempnam(sys_get_temp_dir(), 'fbre').'.sql.gz';
        $out = fopen($tmp, 'wb'); stream_copy_to_stream($dados, $out); fclose($out); fclose($dados);
        $z->close();
        return [$tmp, $tmp];
    }

    /** Lê o arquivo: cabeçalho, tabelas (com nº de linhas) agrupadas e quantos arquivos de mídia tem. */
    protected function conteudo(string $nome): array
    {
        [$sqlGz, $tmp] = $this->abrirSql($nome);
        $h = gzopen($sqlGz, 'rb');
        $cab = $h ? trim((string) gzgets($h)) : '';
        if (! str_starts_with($cab, '-- FBRE BACKUP')) { if ($h) gzclose($h); if ($tmp) @unlink($tmp); throw new \RuntimeException('Esse arquivo não é um backup gerado por esta ferramenta.'); }
        $tabs = []; $linhas = []; $empresa = null;
        while (($l = gzgets($h)) !== false) {
            if (str_starts_with($l, '-- tabela ')) { $t = trim(substr($l, 10)); $tabs[] = $t; $linhas[$t] = 0; }
            elseif (str_starts_with($l, '-- linhas ')) { [$t, $n] = array_pad(explode(' ', trim(substr($l, 10)), 2), 2, 0); $linhas[$t] = (int) $n; }
            elseif (str_starts_with($l, '-- empresa ')) { $empresa = trim(substr($l, 11)); }
        }
        gzclose($h); if ($tmp) @unlink($tmp);
        $arquivos = 0;
        if (str_ends_with(strtolower($nome), '.zip')) {
            $z = new \ZipArchive();
            if ($z->open($this->pasta().'/'.$nome) === true) {
                for ($i = 0; $i < $z->numFiles; $i++) if (str_starts_with((string) $z->getNameIndex($i), 'arquivos/') && ! str_ends_with((string) $z->getNameIndex($i), '/')) $arquivos++;
                $z->close();
            }
        }
        $grupos = [];
        foreach ($tabs as $t) $grupos[self::grupoDe($t)][] = ['nome' => $t, 'linhas' => $linhas[$t] ?? 0];
        $ordem = array_merge(array_keys(self::GRUPOS), ['Outros']);
        uksort($grupos, fn ($a, $b) => array_search($a, $ordem) <=> array_search($b, $ordem));
        return ['nome' => $nome, 'cabecalho' => ltrim($cab, '- '), 'tabelas' => $tabs, 'grupos' => $grupos, 'arquivos' => $arquivos, 'empresa' => $empresa];
    }

    protected function restaurarArquivos(string $nome): int
    {
        if (! str_ends_with(strtolower($nome), '.zip')) return 0;
        $z = new \ZipArchive();
        if ($z->open($this->pasta().'/'.$nome) !== true) return 0;
        $base = storage_path('app/public');
        $n = 0;
        for ($i = 0; $i < $z->numFiles; $i++) {
            $e = (string) $z->getNameIndex($i);
            if (! str_starts_with($e, 'arquivos/') || str_ends_with($e, '/')) continue;
            $rel = substr($e, 9);
            if ($rel === '' || str_contains($rel, '..')) continue;
            $dest = $base.'/'.$rel;
            File::ensureDirectoryExists(dirname($dest));
            $in = $z->getStream($e);
            if (! $in) continue;
            $out = fopen($dest, 'wb'); stream_copy_to_stream($in, $out); fclose($out); fclose($in);
            $n++;
        }
        $z->close();
        return $n;
    }

    /**
     * Gera o backup (.zip com banco.sql.gz e, se pedido, arquivos/…). Um comando SQL por linha.
     * Com $empresaId: só os dados daquela empresa; em vez de DROP/CREATE vai um DELETE das linhas
     * dela (a importação então substitui só essa empresa), e só os arquivos citados nos dados.
     */
    protected function gerar(string $prefixo, bool $comArquivos, ?int $empresaId = null): string
    {
        $pdo = DB::connection()->getPdo();
        $sqlTmp = tempnam(sys_get_temp_dir(), 'fbre').'.sql.gz';
        $gz = gzopen($sqlTmp, 'wb6');
        $w = fn (string $s) => gzwrite($gz, $s."\n");
        $empNome = $empresaId ? (string) (DB::table('empresas')->find($empresaId)?->nome ?? $empresaId) : null;
        $w('-- FBRE BACKUP · '.date('d/m/Y H:i:s').' · '.\App\Support\Versao::ATUAL.' · banco '.DB::connection()->getDatabaseName().($empresaId ? ' · só a empresa '.$empNome : '').($comArquivos ? ' · com arquivos' : ''));
        $w('-- Importar só pela ferramenta Administração → Backup / Importar (um comando por linha).');
        if ($empresaId) $w('-- empresa '.$empresaId.' '.$empNome);
        $arqRefs = []; // arquivos citados nos dados (storage/…), pro backup por empresa

        foreach ($this->tabelasDoBanco() as $t) {
            if (in_array($t, self::PULAR, true)) continue;
            $qt = '`'.str_replace('`', '``', $t).'`';

            // filtro da empresa (null = backup completo); tabela global fica de fora do backup por empresa
            $escopo = null; $delete = null;
            if ($empresaId) {
                if ($t === 'empresas') {
                    $escopo = fn ($q) => $q->where('id', $empresaId);
                    $delete = 'DELETE FROM '.$qt.' WHERE id='.$empresaId.';';
                } elseif (isset(self::FILHAS[$t])) {
                    [$pai, $fk] = self::FILHAS[$t];
                    $escopo = fn ($q) => $q->whereIn($fk, DB::table($pai)->where('empresa_id', $empresaId)->select('id'));
                    $delete = 'DELETE FROM '.$qt.' WHERE `'.$fk.'` IN (SELECT id FROM `'.$pai.'` WHERE empresa_id='.$empresaId.');';
                } elseif (DB::getSchemaBuilder()->hasColumn($t, 'empresa_id')) {
                    $escopo = fn ($q) => $q->where('empresa_id', $empresaId);
                    $delete = 'DELETE FROM '.$qt.' WHERE empresa_id='.$empresaId.';';
                } else {
                    continue;
                }
            }

            $create = (array) DB::selectOne('SHOW CREATE TABLE '.$qt);
            $ddl = (string) ($create['Create Table'] ?? (array_values($create)[1] ?? ''));
            if ($ddl === '') continue;
            $base = fn () => $escopo ? $escopo(DB::table($t)) : DB::table($t);
            $total = (int) $base()->count();
            $w('-- tabela '.$t);
            $w('-- linhas '.$t.' '.$total);
            if ($empresaId) {
                $w($delete);
            } else {
                $w('DROP TABLE IF EXISTS '.$qt.';');
                $w(str_replace(["\r\n", "\n", "\r"], ' ', $ddl).';');
            }

            $cols = null;
            $temId = DB::getSchemaBuilder()->hasColumn($t, 'id');
            $ultimo = null; $offset = 0;
            while ($total > 0) {
                $q = $base()->limit(500);
                if ($temId) { $q->orderBy('id'); if ($ultimo !== null) $q->where($t.'.id', '>', $ultimo); }
                else { $q->offset($offset); }
                $rows = $q->get();
                if ($rows->isEmpty()) break;
                // junta até ~1 MB por INSERT: um comando maior que o max_allowed_packet do MySQL
                // derruba a conexão na importação ("server has gone away")
                $vals = []; $tam = 0;
                foreach ($rows as $r) {
                    $r = (array) $r;
                    if ($cols === null) $cols = '('.implode(',', array_map(fn ($c) => '`'.str_replace('`', '``', $c).'`', array_keys($r))).')';
                    $linha = '('.implode(',', array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), array_values($r))).')';
                    if ($vals && $tam + strlen($linha) > 1048576) {
                        $w('INSERT INTO '.$qt.' '.$cols.' VALUES '.implode(',', $vals).';');
                        $vals = []; $tam = 0;
                    }
                    $vals[] = $linha; $tam += strlen($linha);
                    if ($temId) $ultimo = $r['id'];
                    if ($empresaId && $comArquivos) {
                        foreach ($r as $v) {
                            if (is_string($v) && str_contains($v, 'storage/') && preg_match_all('#storage/[A-Za-z0-9_\-./]+#', $v, $m)) {
                                foreach ($m[0] as $p) { $rel = substr($p, 8); if ($rel !== '' && ! str_contains($rel, '..')) $arqRefs[$rel] = true; }
                            }
                        }
                    }
                }
                if ($vals) $w('INSERT INTO '.$qt.' '.$cols.' VALUES '.implode(',', $vals).';');
                $offset += $rows->count();
                if ($rows->count() < 500) break;
            }
        }
        $w('-- fim');
        gzclose($gz);

        $nome = $prefixo.'-'.date('Ymd-His').'.zip';
        $z = new \ZipArchive();
        $z->open($this->pasta().'/'.$nome, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $z->addFile($sqlTmp, 'banco.sql.gz');
        $z->setCompressionName('banco.sql.gz', \ZipArchive::CM_STORE); // já está comprimido
        if ($comArquivos) {
            $base = storage_path('app/public');
            if ($empresaId) {
                // só os arquivos citados nos dados da empresa (logo, fotos, mídias…)
                foreach (array_keys($arqRefs) as $rel) {
                    $p = $base.'/'.$rel;
                    if (is_file($p)) $z->addFile($p, 'arquivos/'.$rel);
                }
            } elseif (is_dir($base)) {
                foreach (File::allFiles($base) as $f) {
                    $rel = str_replace('\\', '/', $f->getRelativePathname());
                    if (str_starts_with($rel, '.')) continue;
                    $z->addFile($f->getPathname(), 'arquivos/'.$rel);
                }
            }
        }
        $z->close();
        @unlink($sqlTmp);
        return $nome;
    }
}
