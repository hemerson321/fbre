<?php

namespace App\Models;

use App\Models\Concerns\PertenceEmpresa;
use Illuminate\Database\Eloquent\Model;

/** Importação de manifesto em PDF (sistema antigo). Guarda os IDs das passagens criadas pra poder desfazer tudo. */
class Importacao extends Model
{
    use PertenceEmpresa;

    protected $table = 'importacoes';
    protected $guarded = [];
    protected $casts = ['passagem_ids' => 'array', 'resumo' => 'array', 'total' => 'decimal:2'];

    public function usuario() { return $this->belongsTo(User::class, 'user_id'); }
    public function embarcacao() { return $this->belongsTo(Embarcacao::class); }
}
