<?php

namespace App\Models;

use App\Models\Concerns\PertenceEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Link de autoatendimento: o operador gera no atendimento e manda pro cliente.
 * O cliente preenche sozinho (página pública), gera PIX e recebe a passagem no mesmo WhatsApp.
 * SEM IA — as mensagens saem direto pela conexão do WhatsApp.
 */
class AutoLink extends Model
{
    use PertenceEmpresa;

    protected $table = 'auto_links';
    protected $guarded = [];
    protected $casts = ['dados' => 'array', 'expira_em' => 'datetime'];

    const STATUS = [
        'enviado'    => 'Link enviado',
        'cadastro'   => 'Cadastro feito · não pago',
        'aguardando' => 'Aguardando comprovante',
        'pago'       => 'Pago',
        'expirado'   => 'Expirado',
        'cancelado'  => 'Cancelado',
    ];

    public function conversa()
    {
        return $this->belongsTo(Conversa::class);
    }

    public function conexao()
    {
        return $this->belongsTo(WhatsappConexao::class, 'whatsapp_conexao_id');
    }

    public function passagem()
    {
        return $this->belongsTo(Passagem::class);
    }

    public function statusLabel(): string
    {
        if ($this->status === 'aguardando' && $this->expira_em && $this->expira_em->isPast()) {
            return 'Reserva expirada · sem comprovante';
        }

        return self::STATUS[$this->status] ?? $this->status;
    }

    public function expirado(): bool
    {
        return $this->status === 'aguardando' && $this->expira_em && $this->expira_em->isPast();
    }

    public static function gerarToken(): string
    {
        do {
            $t = Str::lower(Str::random(10));
        } while (static::withoutGlobalScopes()->where('token', $t)->exists());

        return $t;
    }
}
