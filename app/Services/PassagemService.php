<?php

namespace App\Services;

use App\Models\Passagem;
use App\Models\Pessoa;
use App\Models\TabelaPreco;
use App\Models\TipoPassageiro;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Criação/baixa de passagem — tela normal e sincronização offline.
 * Idempotente por uuid. Grava pagamentos no caixa unificado (modulo=passagem).
 */
class PassagemService
{
    public function criar(array $data, int $userId, ?string $uuid = null, bool $offline = false): Passagem
    {
        if ($uuid && ($existente = Passagem::where('uuid', $uuid)->first())) {
            return $existente;
        }

        $empresa = Tenant::empresa();

        // viagem a partir da rota + data (igual encomenda)
        $viagemId = $data['viagem_id'] ?? null;
        $rotaId = $data['rota_id'] ?? null;
        if (! $viagemId && $rotaId) {
            $rota = \App\Models\Rota::find($rotaId);
            if ($rota) {
                $dataRef = ! empty($data['data_viagem']) ? \Carbon\Carbon::parse($data['data_viagem'])
                    : (! empty($data['criada_em']) ? \Carbon\Carbon::parse($data['criada_em']) : now());
                $viagemId = $rota->viagemPara($dataRef)->id;
            }
        }

        // Limites de venda do operador/agente (por dia e por viagem) — trava antes de criar.
        $op = \App\Models\User::find($userId);
        if ($op) {
            $novos = count($data['passageiros'] ?? []);
            $saleTotal = round(array_sum(array_map(fn ($px) => (float) ($px['valor_integral'] ?? (($px['valor_passagem'] ?? 0) + ($px['valor_taxa'] ?? 0) + ($px['valor_alimentacao'] ?? 0))), $data['passageiros'] ?? [])) - (float) ($data['desconto'] ?? 0), 2);
            if ($op->limite_passagens_dia) {
                $qd = (int) Passagem::where('user_id', $userId)->where('cancelada', false)->whereDate('created_at', today())->sum('qtd_passageiros');
                if ($qd + $novos > $op->limite_passagens_dia) {
                    throw new \App\Exceptions\VendaRecusada('Limite diário de passagens atingido ('.$op->limite_passagens_dia.'/dia). Já vendidas hoje: '.$qd.'.');
                }
            }
            if ($op->limite_valor_dia) {
                $vd = (float) Passagem::where('user_id', $userId)->where('cancelada', false)->whereDate('created_at', today())->sum('total');
                if ($vd + $saleTotal > (float) $op->limite_valor_dia + 0.009) {
                    throw new \App\Exceptions\VendaRecusada('Limite diário de valor atingido (R$ '.number_format((float) $op->limite_valor_dia, 2, ',', '.').'/dia).');
                }
            }
            if ($viagemId && $op->limite_passagens_viagem) {
                $qv = (int) Passagem::where('user_id', $userId)->where('cancelada', false)->where('viagem_id', $viagemId)->sum('qtd_passageiros');
                if ($qv + $novos > $op->limite_passagens_viagem) {
                    throw new \App\Exceptions\VendaRecusada('Limite de passagens por viagem atingido ('.$op->limite_passagens_viagem.'/viagem). Já nesta viagem: '.$qv.'.');
                }
            }
            if ($viagemId && $op->limite_valor_viagem) {
                $vv = (float) Passagem::where('user_id', $userId)->where('cancelada', false)->where('viagem_id', $viagemId)->sum('total');
                if ($vv + $saleTotal > (float) $op->limite_valor_viagem + 0.009) {
                    throw new \App\Exceptions\VendaRecusada('Limite de valor por viagem atingido (R$ '.number_format((float) $op->limite_valor_viagem, 2, ',', '.').'/viagem).');
                }
            }
        }

        // Cotas de gratuidade / PCD — por VIAGEM COMPLETA (não por trecho).
        if ($viagemId || ! empty($data['data_viagem'])) {
            $rotulos = ['pcd' => 'PCD', 'idoso' => 'idoso (gratuito/meia)'];
            foreach (['pcd', 'idoso'] as $grupo) {
                $gi = $this->cotaUso($grupo, $empresa->id, $viagemId, $rotaId, $data['data_viagem'] ?? null, $data['embarcacao_id'] ?? null, (string) ($data['origem'] ?? ''), (string) ($data['destino'] ?? ''));
                if (! $gi['ativo']) continue;
                $novos = collect($data['passageiros'] ?? [])->filter(fn ($px) => in_array(mb_strtolower((string) ($px['tipo'] ?? '')), $gi['nomes'], true))->count();
                if ($novos > 0 && $gi['usados'] + $novos > $gi['cota']) {
                    throw new \App\Exceptions\VendaRecusada('Cota de '.$rotulos[$grupo].' já atingida nesta viagem ('.$gi['cota'].' por viagem completa). Já emitidas: '.$gi['usados'].'.');
                }
            }
        }

        // número oficial do aparelho (PREFIXO-0001); fallback no servidor
        $numeroCompleto = trim((string) ($data['numero_completo'] ?? ''));
        $seq = (int) ($data['numero_seq'] ?? 0);
        if ($numeroCompleto === '') {
            $op = \App\Models\User::find($userId);
            $pref = $op && $op->prefixo ? $op->prefixo : ('OP' . $userId);
            $seq = $op ? $op->proximoSeq() : 1;
            $numeroCompleto = $pref . '-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        }

        return DB::transaction(function () use ($data, $userId, $uuid, $offline, $empresa, $viagemId, $rotaId, $numeroCompleto, $seq) {
            $p = Passagem::create([
                'uuid' => $uuid,
                'numero' => $seq,
                'numero_completo' => $numeroCompleto,
                'embarcacao_id' => ($data['embarcacao_id'] ?? null) ?: null,
                'viagem_id' => $viagemId,
                'rota_id' => $rotaId,
                'data_viagem' => $data['data_viagem'] ?? null,
                'data_alterada' => (bool) ($data['data_alterada'] ?? false),
                'origem' => $data['origem'],
                'destino' => $data['destino'],
                'tipo' => in_array($data['tipo'] ?? null, ['poltrona', 'rede', 'camarote'], true) ? $data['tipo'] : 'rede',
                'camarote_id' => ($data['camarote_id'] ?? null) ?: null,
                'comprador_nome' => $data['comprador_nome'] ?? null,
                'comprador_telefone' => $data['comprador_telefone'] ?? null,
                'comprador_documento' => $data['comprador_documento'] ?? null,
                'forma' => $data['forma'] ?? 'avista',
                'parcelas' => max(1, min(12, (int) ($data['parcelas'] ?? 1))),
                'cliente_faturado_id' => (($data['forma'] ?? '') === 'faturado' && ! empty($data['cliente_faturado_id'])) ? (int) $data['cliente_faturado_id'] : null,
                'cobrar_dias' => (($data['forma'] ?? '') === 'faturado') ? max(1, min(365, (int) ($data['cobrar_dias'] ?? 30))) : null,
                'observacao' => $data['observacao'] ?? null,
                'desconto' => $data['desconto'] ?? 0,
                'documentos_gerais' => $this->salvarDocs($data['documentos_gerais'] ?? []) ?: null,
                'user_id' => $userId,
                'origem_offline' => $offline,
                'criada_no_aparelho_em' => ! empty($data['criada_em']) ? \Carbon\Carbon::parse($data['criada_em'])->setTimezone(config('app.timezone')) : null,
            ]);

            foreach ($data['passageiros'] as $pax) {
                $vp = round((float) ($pax['valor_passagem'] ?? 0), 2);
                $vt = round((float) ($pax['valor_taxa'] ?? 0), 2);
                $va = round((float) ($pax['valor_alimentacao'] ?? 0), 2);
                $vi = round((float) ($pax['valor_integral'] ?? ($vp + $vt + $va)), 2);
                $docs = $this->salvarDocs($pax['documentos'] ?? []);
                $paxRow = $p->passageiros()->create([
                    'nome' => $pax['nome'],
                    'tipo' => $pax['tipo'] ?? 'Adulto',
                    'papel' => $pax['papel'] ?? null,
                    'percentual' => (int) ($pax['percentual'] ?? 100),
                    'documento' => $pax['documento'] ?? null,
                    'doc_tipo' => $pax['doc_tipo'] ?? null,
                    'nascimento' => ($pax['nascimento'] ?? null) ?: null,
                    'sexo' => $pax['sexo'] ?? null,
                    'telefone' => $pax['telefone'] ?? null,
                    'nacionalidade' => $pax['nacionalidade'] ?? null,
                    'checkin' => (bool) ($pax['checkin'] ?? true),
                    'foto_rg' => $pax['foto_rg'] ?? null,
                    'foto' => $pax['foto'] ?? null,
                    'documentos' => $docs ?: null,
                    'poltrona' => $pax['poltrona'] ?? null,
                    'valor_passagem' => $vp,
                    'valor_taxa' => $vt,
                    'valor_alimentacao' => $va,
                    'valor_integral' => $vi,
                    'valor_total' => round($vp + $vt + $va, 2),
                    'observacao' => $pax['observacao'] ?? null,
                ]);
                $this->lembrarPessoa($pax['nome'], $pax['telefone'] ?? null, $pax['documento'] ?? null, [
                    'sexo' => $pax['sexo'] ?? null,
                    'doc_tipo' => $pax['doc_tipo'] ?? null,
                    'nascimento' => ($pax['nascimento'] ?? null) ?: null,
                    'nacionalidade' => $pax['nacionalidade'] ?? null,
                    'foto' => $pax['foto'] ?? null,
                    'foto_rg' => $pax['foto_rg'] ?? null,
                ]);

                // Bebe de colo: vira um passageiro gratuito ligado a mesma passagem (nao ocupa poltrona)
                $bc = $pax['bebe_colo'] ?? null;
                if (is_array($bc) && trim((string) ($bc['nome'] ?? '')) !== '') {
                    $p->passageiros()->create([
                        'nome' => trim($bc['nome']),
                        'tipo' => 'Bebê de colo',
                        'papel' => 'colo',
                        'colo_de_id' => $paxRow->id,
                        'percentual' => 0,
                        'documento' => ($bc['documento'] ?? null) ?: null,
                        'doc_tipo' => null,
                        'nascimento' => ($bc['nascimento'] ?? null) ?: null,
                        'sexo' => null,
                        'telefone' => null,
                        'nacionalidade' => $pax['nacionalidade'] ?? null,
                        'checkin' => (bool) ($pax['checkin'] ?? true),
                        'foto_rg' => null,
                        'foto' => null,
                        'documentos' => null,
                        'poltrona' => null,
                        'valor_passagem' => 0,
                        'valor_taxa' => 0,
                        'valor_alimentacao' => 0,
                        'valor_integral' => 0,
                        'valor_total' => 0,
                        'observacao' => 'Colo de '.trim((string)($pax['nome'] ?? '')),
                    ]);
                }
            }

            foreach ($data['pagamentos'] ?? [] as $pag) {
                if ((float) $pag['valor'] <= 0) continue;
                \App\Models\Pagamento::create([
                    'empresa_id' => $empresa->id,
                    'modulo' => 'passagem',
                    'origem_id' => $p->id,
                    'encomenda_id' => null,
                    'meio' => $pag['meio'],
                    'pix_auto' => ($pag['meio'] === 'pix' && ! empty($pag['auto'])),
                    'valor' => $pag['valor'],
                    'user_id' => $userId,
                    'momento' => 'cadastro',
                    'tipo_mov' => 'entrada',
                    'pago_proprietario' => ! empty($pag['proprietario']),
                ]);
            }

            // Desconto da venda vira um lançamento meio=desconto (pro caixa mostrar em "Descontos").
            if ((float) ($data['desconto'] ?? 0) > 0.009) {
                \App\Models\Pagamento::create([
                    'empresa_id' => $empresa->id, 'modulo' => 'passagem', 'origem_id' => $p->id, 'encomenda_id' => null,
                    'meio' => 'desconto', 'valor' => (float) $data['desconto'], 'user_id' => $userId,
                    'momento' => 'cadastro', 'tipo_mov' => 'entrada',
                ]);
            }

            $this->lembrarPessoa($data['comprador_nome'] ?? '', $data['comprador_telefone'] ?? null, $data['comprador_documento'] ?? null);
            $p->recalcular();
            $this->definirRevendedor($p, $userId);
            $this->atribuirAgenteExterno($p, $data);

            if ($seq > 0) {
                \App\Models\User::where('id', $userId)->where('proximo_seq', '<=', $seq)
                    ->update(['proximo_seq' => $seq + 1]);
            }

            return $p;
        });
    }


    /** Edicao completa de uma venda: limpa e recria passageiros, pagamentos e agente, recalculando tudo. "Editar livre e recalcular". */
    public function atualizar(Passagem $p, array $data, int $userId): Passagem
    {
        $empresa = Tenant::empresa();

        // viagem a partir da rota + data (igual criar)
        $viagemId = $data['viagem_id'] ?? null;
        $rotaId = $data['rota_id'] ?? null;
        if (! $viagemId && $rotaId) {
            $rota = \App\Models\Rota::find($rotaId);
            if ($rota) {
                $dataRef = ! empty($data['data_viagem']) ? \Carbon\Carbon::parse($data['data_viagem']) : now();
                $viagemId = $rota->viagemPara($dataRef)->id;
            }
        }

        return DB::transaction(function () use ($p, $data, $userId, $empresa, $viagemId, $rotaId) {
            $origRev = $p->revendedor_id;
            $origUser = $p->user_id;
            // "era agente externo" = o dono da venda era o proprio revendedor (is_revendedor). So nesse caso o
            // operador original se perde, entao o editor vira o vendedor-base; venda normal/vendedor-revendedor mantem o vendedor.
            $eraAgente = $origRev && $origUser && ((int) $origRev === (int) $origUser)
                && optional(\App\Models\User::find($origUser))->is_revendedor;

            // limpa o que vai ser recriado (arquivos antigos ficam orfaos, sem problema)
            \App\Models\Pagamento::where('modulo', 'passagem')->where('origem_id', $p->id)->delete();
            $p->passageiros()->delete();

            // atualiza a propria passagem (mantem numero/uuid/created_at); reseta agente p/ recalcular
            $p->forceFill([
                'embarcacao_id' => ($data['embarcacao_id'] ?? null) ?: null,
                'viagem_id' => $viagemId,
                'rota_id' => $rotaId,
                'data_viagem' => $data['data_viagem'] ?? null,
                'data_alterada' => (bool) ($data['data_alterada'] ?? false),
                'origem' => $data['origem'],
                'destino' => $data['destino'],
                'tipo' => in_array($data['tipo'] ?? null, ['poltrona', 'rede', 'camarote'], true) ? $data['tipo'] : $p->tipo,
                'comprador_nome' => $data['comprador_nome'] ?? null,
                'comprador_telefone' => $data['comprador_telefone'] ?? null,
                'comprador_documento' => $data['comprador_documento'] ?? null,
                'forma' => $data['forma'] ?? 'avista',
                'parcelas' => max(1, min(12, (int) ($data['parcelas'] ?? 1))),
                'cliente_faturado_id' => (($data['forma'] ?? '') === 'faturado' && ! empty($data['cliente_faturado_id'])) ? (int) $data['cliente_faturado_id'] : null,
                'cobrar_dias' => (($data['forma'] ?? '') === 'faturado') ? max(1, min(365, (int) ($data['cobrar_dias'] ?? 30))) : null,
                'observacao' => $data['observacao'] ?? null,
                'desconto' => $data['desconto'] ?? 0,
                'documentos_gerais' => $this->salvarDocs($data['documentos_gerais'] ?? []) ?: null,
                'revendedor_id' => null,
                'acerto_empresa' => false,
                'acerto_empresa_valor' => 0,
                'acerto_revendedor_valor' => 0,
                'user_id' => $eraAgente ? $userId : ($origUser ?: $userId),
            ])->save();

            $sellerId = (int) $p->user_id;

            foreach ($data['passageiros'] as $pax) {
                $vp = round((float) ($pax['valor_passagem'] ?? 0), 2);
                $vt = round((float) ($pax['valor_taxa'] ?? 0), 2);
                $va = round((float) ($pax['valor_alimentacao'] ?? 0), 2);
                $vi = round((float) ($pax['valor_integral'] ?? ($vp + $vt + $va)), 2);
                $docs = $this->salvarDocs($pax['documentos'] ?? []);
                $paxRow = $p->passageiros()->create([
                    'nome' => $pax['nome'],
                    'tipo' => $pax['tipo'] ?? 'Adulto',
                    'papel' => $pax['papel'] ?? null,
                    'percentual' => (int) ($pax['percentual'] ?? 100),
                    'documento' => $pax['documento'] ?? null,
                    'doc_tipo' => $pax['doc_tipo'] ?? null,
                    'nascimento' => ($pax['nascimento'] ?? null) ?: null,
                    'sexo' => $pax['sexo'] ?? null,
                    'telefone' => $pax['telefone'] ?? null,
                    'nacionalidade' => $pax['nacionalidade'] ?? null,
                    'checkin' => (bool) ($pax['checkin'] ?? true),
                    'foto_rg' => $pax['foto_rg'] ?? null,
                    'foto' => $pax['foto'] ?? null,
                    'documentos' => $docs ?: null,
                    'poltrona' => $pax['poltrona'] ?? null,
                    'valor_passagem' => $vp,
                    'valor_taxa' => $vt,
                    'valor_alimentacao' => $va,
                    'valor_integral' => $vi,
                    'valor_total' => round($vp + $vt + $va, 2),
                    'observacao' => $pax['observacao'] ?? null,
                ]);
                $this->lembrarPessoa($pax['nome'], $pax['telefone'] ?? null, $pax['documento'] ?? null, [
                    'sexo' => $pax['sexo'] ?? null,
                    'doc_tipo' => $pax['doc_tipo'] ?? null,
                    'nascimento' => ($pax['nascimento'] ?? null) ?: null,
                    'nacionalidade' => $pax['nacionalidade'] ?? null,
                    'foto' => $pax['foto'] ?? null,
                    'foto_rg' => $pax['foto_rg'] ?? null,
                ]);

                $bc = $pax['bebe_colo'] ?? null;
                if (is_array($bc) && trim((string) ($bc['nome'] ?? '')) !== '') {
                    $p->passageiros()->create([
                        'nome' => trim($bc['nome']),
                        'tipo' => 'Bebê de colo',
                        'papel' => 'colo',
                        'colo_de_id' => $paxRow->id,
                        'percentual' => 0,
                        'documento' => ($bc['documento'] ?? null) ?: null,
                        'doc_tipo' => null,
                        'nascimento' => ($bc['nascimento'] ?? null) ?: null,
                        'sexo' => null,
                        'telefone' => null,
                        'nacionalidade' => $pax['nacionalidade'] ?? null,
                        'checkin' => (bool) ($pax['checkin'] ?? true),
                        'foto_rg' => null,
                        'foto' => null,
                        'documentos' => null,
                        'poltrona' => null,
                        'valor_passagem' => 0,
                        'valor_taxa' => 0,
                        'valor_alimentacao' => 0,
                        'valor_integral' => 0,
                        'valor_total' => 0,
                        'observacao' => 'Colo de '.trim((string) ($pax['nome'] ?? '')),
                    ]);
                }
            }

            foreach ($data['pagamentos'] ?? [] as $pag) {
                if ((float) $pag['valor'] <= 0) continue;
                \App\Models\Pagamento::create([
                    'empresa_id' => $empresa->id,
                    'modulo' => 'passagem',
                    'origem_id' => $p->id,
                    'encomenda_id' => null,
                    'meio' => $pag['meio'],
                    'pix_auto' => ($pag['meio'] === 'pix' && ! empty($pag['auto'])),
                    'valor' => $pag['valor'],
                    'user_id' => $sellerId,
                    'momento' => 'cadastro',
                    'tipo_mov' => 'entrada',
                    'pago_proprietario' => ! empty($pag['proprietario']),
                ]);
            }

            if ((float) ($data['desconto'] ?? 0) > 0.009) {
                \App\Models\Pagamento::create([
                    'empresa_id' => $empresa->id, 'modulo' => 'passagem', 'origem_id' => $p->id, 'encomenda_id' => null,
                    'meio' => 'desconto', 'valor' => (float) $data['desconto'], 'user_id' => $sellerId,
                    'momento' => 'cadastro', 'tipo_mov' => 'entrada',
                ]);
            }

            $this->lembrarPessoa($data['comprador_nome'] ?? '', $data['comprador_telefone'] ?? null, $data['comprador_documento'] ?? null);
            $p->recalcular();
            $this->definirRevendedor($p, $sellerId);
            $this->atribuirAgenteExterno($p, $data);

            return $p->refresh();
        });
    }

    /** Baixa: pagamento e/ou embarque (check-in). */
    /**
     * Uso da cota de gratuidade NO TRECHO pedido (soma por segmento da viagem, como as poltronas).
     * @return array{ativo:bool,cota:int,usados:int,restante:int,nomes:array}
     */
    /** Atalho: cota de gratuidade (idoso gratuito). */
    public function gratuidadeUso(int $empresaId, ?int $viagemId, $rotaId, ?string $dataViagem, ?int $embarcacaoId, string $origem, string $destino): array
    {
        return $this->cotaUso('gratuito', $empresaId, $viagemId, $rotaId, $dataViagem, $embarcacaoId, $origem, $destino);
    }

    /** Uso de uma COTA por grupo ('gratuito' | 'pcd') NO TRECHO pedido (soma por segmento). */
    public function cotaUso(string $grupo, int $empresaId, ?int $viagemId, $rotaId, ?string $dataViagem, ?int $embarcacaoId, string $origem, string $destino): array
    {
        // POOL ÚNICO de idoso: gratuito + meia somam na MESMA cota (tam. = gratuito_qtd). PCD à parte.
        $map = [
            'idoso'      => ['flags' => ['gratuito', 'idoso_meia'], 'qtd' => 'gratuito_qtd'],
            'pcd'        => ['flags' => ['pcd'],                      'qtd' => 'pcd_qtd'],
            'gratuito'   => ['flags' => ['gratuito'],                 'qtd' => 'gratuito_qtd'],
            'idoso_meia' => ['flags' => ['idoso_meia'],               'qtd' => 'idoso_meia_qtd'],
        ];
        $cfg = $map[$grupo] ?? $map['idoso'];
        $flags = $cfg['flags']; $qtdCol = $cfg['qtd'];
        $empresa = \App\Models\Empresa::find($empresaId);
        $nomes = \App\Models\TipoPassageiro::where('empresa_id', $empresaId)->where('ativo', true)
            ->where(function ($w) use ($flags) { foreach ($flags as $fl) $w->orWhere($fl, true); })
            ->pluck('nome')->map(fn ($n) => mb_strtolower((string) $n))->all();
        $cota = null;
        if ($embarcacaoId && ($emb = \App\Models\Embarcacao::find($embarcacaoId)) && $emb->{$qtdCol} !== null) $cota = (int) $emb->{$qtdCol};
        if ($cota === null) $cota = (int) ($empresa ? $empresa->config($qtdCol, 2) : 2);

        if (! $nomes) return ['ativo' => false, 'cota' => $cota, 'usados' => 0, 'restante' => $cota, 'nomes' => []];

        if (! $viagemId && $rotaId) {
            $rt = \App\Models\Rota::find($rotaId);
            if ($rt) {
                $dataRef = $dataViagem ? \Carbon\Carbon::parse($dataViagem) : now();
                $viagemId = $rt->viagemPara($dataRef)->id;
            }
        }
        if (! $viagemId && ! $dataViagem) return ['ativo' => true, 'cota' => $cota, 'usados' => 0, 'restante' => $cota, 'nomes' => $nomes];

        // Gratuidade/PCD por VIAGEM COMPLETA (não por trecho): conta o total de
        // gratuidades já emitidas na viagem inteira, independente de origem/destino.
        $usados = (int) DB::table('passagens as p')
            ->join('passagem_passageiros as pp', 'p.id', '=', 'pp.passagem_id')
            ->where('p.empresa_id', $empresaId)->where('p.cancelada', false)
            ->when($viagemId, fn ($q) => $q->where('p.viagem_id', $viagemId))
            ->when(! $viagemId && $dataViagem, fn ($q) => $q->whereDate('p.data_viagem', $dataViagem))
            ->whereIn(DB::raw('LOWER(pp.tipo)'), $nomes)
            ->count();

        return ['ativo' => true, 'cota' => $cota, 'usados' => $usados, 'restante' => max(0, $cota - $usados), 'nomes' => $nomes];
    }

    public function baixa(Passagem $p, array $data, int $userId): void
    {
        if ($p->cancelada) return;

        DB::transaction(function () use ($p, $data, $userId) {
            $soma = 0;
            foreach (['dinheiro', 'pix', 'debito', 'credito', 'desconto'] as $meio) {
                $v = (float) ($data[$meio] ?? 0);
                if ($v > 0) {
                    \App\Models\Pagamento::create([
                        'empresa_id' => $p->empresa_id, 'modulo' => 'passagem', 'origem_id' => $p->id,
                        'encomenda_id' => null, 'meio' => $meio, 'pix_auto' => ($meio === 'pix' && ! empty($data['pix_auto'])), 'valor' => $v, 'user_id' => $userId,
                        'momento' => 'baixa', 'tipo_mov' => 'entrada',
                    ]);
                    $soma += $v;
                }
            }
            if ($soma > 0) $p->recalcular();

            $podeEmbarcar = $p->devido <= 0.009 || $p->forma === 'faturado';
            $quitou = $soma > 0 && $p->devido <= 0.009;
            if ((! empty($data['embarcar']) || $quitou) && ! $p->embarcou && $podeEmbarcar) {
                $p->forceFill(['embarcou' => true, 'embarcou_em' => now(), 'embarcou_por' => $userId])->save();
            }
        });
    }

    /** Define a quem a venda pertence (revendedor) e quanto é o repasse de cada nível. */
    protected function definirRevendedor(\App\Models\Passagem $p, int $userId): void
    {
        $seller = \App\Models\User::find($userId);
        if (! $seller) return;
        $revId = $seller->revendedorDono();
        if (! $revId) return; // venda direta da empresa: sem acerto de revendedor

        $total = (float) $p->total;
        $rev = \App\Models\User::find($revId);
        $p->forceFill([
            'revendedor_id' => $revId,
            'acerto_empresa_valor' => $rev ? $rev->repasseDe($total) : $total,
            'acerto_revendedor_valor' => $seller->revendedor_id ? $seller->repasseDe($total) : 0,
        ])->save();
    }

    /**
     * Operador lançou a venda EM NOME de um agente externo (interior), que manda as vendas pelo WhatsApp.
     * Atribui a passagem ao agente (p/ aparecer na coluna Agência e sair do caixa da empresa).
     * com acerto = gera pendência pra acertar depois | sem acerto = já quitado, não gera pendência.
     */
    protected function atribuirAgenteExterno(\App\Models\Passagem $p, array $data): void
    {
        $agenteId = (int) ($data['agente_id'] ?? 0);
        if ($agenteId <= 0) return;
        $ag = \App\Models\User::where('is_revendedor', true)->find($agenteId);
        if (! $ag) return;

        $total = (float) $p->total;
        $comAcerto = (bool) ($data['agente_acerto'] ?? false); // agente externo e sempre sem acerto
        $p->forceFill([
            'revendedor_id' => $ag->id,
            'user_id' => $ag->id, // o DONO da venda é o agente (não o operador que digitou)
            'acerto_empresa_valor' => $ag->repasseDe($total),
            'acerto_empresa' => ! $comAcerto, // sem acerto = já acertado (não fica pendente)
            'acerto_revendedor_valor' => 0,
        ])->save();
        // os pagamentos dessa venda também ficam no nome do agente
        \App\Models\Pagamento::where('modulo', 'passagem')->where('origem_id', $p->id)->update(['user_id' => $ag->id]);
    }

    /**
     * Normaliza a lista de anexos de documentos: aceita string legada (caminho),
     * data-URL (qualquer tipo: imagem, PDF, etc.) ou objeto {d:dataUrl, n:nome, t:tipo}
     * e devolve uma lista de objetos ['u'=>caminho, 'n'=>nome, 't'=>mime].
     */
    protected function salvarDocs($raw): array
    {
        $out = [];
        foreach ((array) $raw as $d) {
            if (is_string($d)) {
                $d = trim($d);
                if ($d === '') continue;
                if (str_starts_with($d, 'data:')) {
                    $u = $this->salvarArquivoDataUrl($d);
                    if ($u) $out[] = ['u' => $u, 'n' => basename($u), 't' => \App\Support\Docs::mimePorPath($u)];
                } else {
                    $out[] = ['u' => $d, 'n' => basename($d), 't' => \App\Support\Docs::mimePorPath($d)];
                }
                continue;
            }
            if (is_array($d)) {
                $nome = isset($d['n']) ? mb_substr((string) $d['n'], 0, 120) : null;
                $tipo = $d['t'] ?? null;
                $dataUrl = $d['d'] ?? null;
                if (is_string($dataUrl) && str_starts_with($dataUrl, 'data:')) {
                    $u = $this->salvarArquivoDataUrl($dataUrl, $tipo);
                    if ($u) $out[] = ['u' => $u, 'n' => $nome ?: basename($u), 't' => $tipo ?: \App\Support\Docs::mimePorPath($u)];
                } elseif (! empty($d['u'])) {
                    $out[] = ['u' => $d['u'], 'n' => $nome ?: basename($d['u']), 't' => $tipo ?: \App\Support\Docs::mimePorPath($d['u'])];
                }
            }
        }
        return array_slice($out, 0, 20);
    }

    /** Salva um data-URL (qualquer mime) no storage publico e devolve o caminho relativo. */
    protected function salvarArquivoDataUrl(string $dataUrl, ?string $mimeHint = null): ?string
    {
        if (! preg_match('#^data:([^;,]*)(;[^,]*)?;base64,(.+)$#s', $dataUrl, $m)) {
            if (! preg_match('#^data:([^;,]*);base64,(.+)$#s', $dataUrl, $m)) return null;
            $m = [$m[0], $m[1], '', $m[2]];
        }
        $mime = $m[1] !== '' ? $m[1] : ($mimeHint ?: 'application/octet-stream');
        $bin = base64_decode($m[3], true);
        if ($bin === false || strlen($bin) < 16) return null;
        if (strlen($bin) > 12 * 1024 * 1024) return null; // teto 12MB por anexo
        $ext = \App\Support\Docs::extPorMime($mime);
        $nome = 'documentos/'.date('Y/m/d').'/'.\Illuminate\Support\Str::random(28).'.'.$ext;
        \Illuminate\Support\Facades\Storage::disk('public')->put($nome, $bin);
        return 'storage/'.$nome;
    }

    protected function lembrarPessoa(string $nome, ?string $tel, ?string $doc, array $extra = []): void
    {
        $nome = trim($nome);
        if ($nome === '') return;

        // só guarda no cadastro o que veio preenchido (não apaga o que já existe)
        $campos = ['sexo', 'doc_tipo', 'nascimento', 'nacionalidade', 'foto', 'foto_rg'];
        $novos = [];
        foreach ($campos as $c) {
            $v = $extra[$c] ?? null;
            if ($v !== null && $v !== '') $novos[$c] = $v;
        }

        $p = Pessoa::where('nome', $nome)->when($tel, fn ($q) => $q->where('telefone', $tel))->first();
        if ($p) {
            $p->update(array_merge([
                'telefone' => $tel ?: $p->telefone,
                'documento' => $doc ?: $p->documento,
            ], $novos));
        } else {
            Pessoa::create(array_merge(['nome' => $nome, 'telefone' => $tel, 'documento' => $doc], $novos));
        }
    }
}
