<?php

namespace App\Services;

use App\Models\Embarcacao;
use App\Models\TabelaPreco;
use App\Models\TaxaEmbarque;
use App\Models\TipoPassageiro;
use App\Models\TrechoPreco;
use App\Support\Tenant;
use Illuminate\Support\Collection;

/**
 * Preço por TIPO de passageiro (adulto, criança, bebê de colo…) — a MESMA regra da venda do operador
 * (precoDoTipo / tipoPorIdade do formulário). Usado pelo link de autoatendimento.
 */
class PrecoPassageiro
{
    protected static array $cache = [];

    protected static function base(): array
    {
        $eid = (int) Tenant::id();
        if (isset(self::$cache[$eid])) return self::$cache[$eid];
        $emp = Tenant::empresa();
        $tipos = TipoPassageiro::where('ativo', true)->orderByDesc('eh_normal')->orderBy('ordem')->orderBy('nome')->get();
        $tp = [];
        foreach (TrechoPreco::where('ativo', true)->get(['origem', 'destino', 'tipo_passageiro_id', 'tarifa', 'alimentacao', 'integral']) as $r) {
            $tp[self::k($r->origem, $r->destino).'|'.$r->tipo_passageiro_id] = $r;
        }
        $tx = [];
        foreach (TaxaEmbarque::where('ativo', true)->get(['origem', 'destino', 'taxa']) as $r) {
            $tx[self::k($r->origem, $r->destino)] = (float) $r->taxa;
        }
        return self::$cache[$eid] = [
            'usaTaxa' => (bool) ($emp?->config('usa_taxa_embarque', false)),
            'usaAlim' => (bool) ($emp?->config('usa_alimentacao', true)),
            'tipos' => $tipos,
            'normal' => $tipos->firstWhere('eh_normal', true) ?: $tipos->first(),
            'tp' => $tp,
            'tx' => $tx,
        ];
    }

    protected static function k($o, $d): string { return mb_strtolower(trim((string) $o)).'|'.mb_strtolower(trim((string) $d)); }
    protected static function n($v): ?int { return ($v === null || $v === '') ? null : (int) $v; }

    protected static function trecho(array $b, $o, $d, $tipoId)
    {
        return $b['tp'][self::k($o, $d).'|'.$tipoId] ?? $b['tp'][self::k($d, $o).'|'.$tipoId] ?? null;
    }

    public static function normal(): ?TipoPassageiro { return self::base()['normal']; }

    /** Quanto o passageiro desse tipo paga no trecho (passagem + alimentação + taxa de embarque). */
    public static function valor(string $o, string $d, ?TipoPassageiro $tipo): float
    {
        if (! $tipo) return 0.0;
        $b = self::base();
        $alimOn = $b['usaAlim'];
        $c = self::trecho($b, $o, $d, $tipo->id);
        if ($c) {
            $tar = (float) $c->tarifa;
            $v = $tar > 0 ? $tar + ($alimOn ? (float) $c->alimentacao : 0.0) : (float) $c->integral;
        } elseif (($tipo->modo ?? 'valor') === 'porcentagem' && ! $tipo->eh_normal) {
            $n = $b['normal'];
            $nc = $n ? self::trecho($b, $o, $d, $n->id) : null;
            $baseT = $nc ? (float) $nc->tarifa : ($n ? (float) $n->tarifa_padrao : 0.0);
            $baseA = $nc ? (float) $nc->alimentacao : ($n ? (float) $n->alimentacao_padrao : 0.0);
            $pct = ((float) $tipo->percentual) / 100;
            $v = round($baseT * $pct, 2) + ($alimOn ? (($tipo->pct_sobre === 'tudo') ? round($baseA * $pct, 2) : $baseA) : 0.0);
        } else {
            $v = (float) $tipo->tarifa_padrao + ($alimOn ? (float) $tipo->alimentacao_padrao : 0.0);
            if ($v <= 0 && $tipo->eh_normal) {
                $pre = TabelaPreco::para($o, $d);
                $v = $pre ? (float) $pre->passagem : 0.0;
            }
        }
        if ($b['usaTaxa'] && $tipo->paga_taxa) $v += $b['tx'][self::k($o, $d)] ?? $b['tx'][self::k($d, $o)] ?? 0.0;
        return round(max(0, $v), 2);
    }

    /**
     * Tipos que o link escolhe SOZINHO pela idade. Gratuidade (idoso grátis/meia) e PCD ficam de fora
     * porque precisam de conferência e têm cota — o operador ajusta na hora de finalizar.
     */
    public static function tiposAuto(): Collection
    {
        return self::base()['tipos']->reject(fn ($t) => $t->gratuito || $t->pcd || $t->idoso_meia || ($t->modo ?? '') === 'manual');
    }

    /** Faixas de idade valendo: a regra da embarcação (se tiver) ou a do próprio tipo. */
    public static function bandas(?Embarcacao $emb): array
    {
        $ok = self::tiposAuto()->keyBy('id');
        $out = [];
        $ov = $emb?->bandasIdade();
        if ($ov) {
            foreach ($ov as $bd) {
                $tid = (int) ($bd['tipo_id'] ?? 0);
                if (! $ok->has($tid)) continue;
                $mn = self::n($bd['min'] ?? null); $mx = self::n($bd['max'] ?? null);
                if ($mn === null && $mx === null) continue;
                $out[] = ['tipo_id' => $tid, 'min' => $mn, 'max' => $mx];
            }
        } else {
            foreach ($ok as $t) {
                $mn = self::n($t->idade_min ?? null); $mx = self::n($t->idade_max ?? null);
                if ($mn === null && $mx === null) continue;
                $out[] = ['tipo_id' => (int) $t->id, 'min' => $mn, 'max' => $mx];
            }
        }
        return $out;
    }

    /** Tipo do passageiro pela data de nascimento (sem faixa que case = Normal/Adulto). */
    public static function tipoPorIdade(?string $nascIso, ?Embarcacao $emb): ?TipoPassageiro
    {
        $b = self::base();
        if (! $nascIso) return $b['normal'];
        try { $idade = \Carbon\Carbon::parse($nascIso)->age; } catch (\Throwable $e) { return $b['normal']; }
        $melhor = null; $span = PHP_INT_MAX;
        foreach (self::bandas($emb) as $bd) {
            if (($bd['min'] === null || $idade >= $bd['min']) && ($bd['max'] === null || $idade <= $bd['max'])) {
                $s = ($bd['max'] ?? 120) - ($bd['min'] ?? 0);
                if ($s < $span) { $span = $s; $melhor = $bd['tipo_id']; }
            }
        }
        return $melhor ? ($b['tipos']->firstWhere('id', $melhor) ?? $b['normal']) : $b['normal'];
    }

    /** Pacote pro link: tipos com faixa de idade e valor no trecho + o Normal. */
    public static function paraLink(string $o, string $d, ?Embarcacao $emb): array
    {
        $b = self::base();
        $lista = [];
        foreach (self::bandas($emb) as $bd) {
            $t = $b['tipos']->firstWhere('id', $bd['tipo_id']);
            if (! $t) continue;
            $lista[] = ['id' => $t->id, 'nome' => $t->nome, 'min' => $bd['min'], 'max' => $bd['max'], 'valor' => self::valor($o, $d, $t)];
        }
        $n = $b['normal'];
        return [
            'tipos' => $lista,
            'normal' => ['id' => $n?->id, 'nome' => $n?->nome ?: 'Adulto', 'valor' => self::valor($o, $d, $n)],
        ];
    }
}
