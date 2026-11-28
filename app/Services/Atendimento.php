<?php

namespace App\Services;

use App\Models\Conversa;
use App\Models\Mensagem;
use App\Models\WhatsappConexao;
use Illuminate\Support\Carbon;

/**
 * Núcleo do canal de atendimento: registra mensagens recebidas/enviadas,
 * mantém o status da conversa e envia pelo WhatsApp. Usado pelo webhook,
 * pela caixa de atendimento (humano) e pelo agente IA.
 */
class Atendimento
{
    public function __construct(protected WhatsApp $wa) {}

    /** Mensagem recebida do cliente -> grava e atualiza a conversa. */
    public function registrarEntrada(WhatsappConexao $conexao, string $telefone, string $texto, ?string $nome = null, ?string $waId = null): ?Mensagem
    {
        // dedupe: Evolution às vezes manda o mesmo evento 2x
        if ($waId && Mensagem::where('empresa_id', $conexao->empresa_id)->where('wa_message_id', $waId)->exists()) {
            return null;
        }
        $fone = $this->wa->normalizar($telefone);

        $conversa = Conversa::firstOrNew([
            'empresa_id' => $conexao->empresa_id,
            'modulo' => 'passagem',
            'cliente_telefone' => $fone,
        ]);
        $novoContato = ! $conversa->exists;
        $ultimaAntes = $conversa->exists ? $conversa->ultima_msg_em : null;
        if (! $conversa->exists) {
            $conversa->status = 'aguardando';
            $conversa->funil = 'novo';
        }
        $reabrindo = $conversa->exists && $conversa->status === 'fechada';
        $conversa->whatsapp_conexao_id = $conexao->id;
        if ($nome && ! $conversa->cliente_nome) $conversa->cliente_nome = mb_substr($nome, 0, 120);
        if ($reabrindo) { $conversa->status = 'aguardando'; $conversa->funil = 'novo'; }
        $conversa->atendida = false;
        $conversa->cliente_respondeu_em = now();
        $conversa->ultima_msg_texto = mb_substr($texto, 0, 255);
        $conversa->ultima_msg_origem = 'cliente';
        $conversa->ultima_msg_em = now();
        $conversa->nao_lidas = (int) $conversa->nao_lidas + 1;
        $conversa->save();

        // boas-vindas automática (antes de gravar a msg do cliente, pra ficar na ordem certa no histórico)
        $bvEnviada = false;
        try { $bvEnviada = $this->boasVindas($conversa, $novoContato || $reabrindo, $ultimaAntes); }
        catch (\Throwable $e) { \Illuminate\Support\Facades\Log::warning('boasVindas: '.$e->getMessage()); }
        if ($bvEnviada) {
            // a lista de conversas continua mostrando a mensagem do cliente como a última
            $conversa->ultima_msg_texto = mb_substr($texto, 0, 255);
            $conversa->ultima_msg_origem = 'cliente';
            $conversa->ultima_msg_em = now();
            $conversa->save();
        }

        $msg = Mensagem::create([
            'empresa_id' => $conexao->empresa_id,
            'conversa_id' => $conversa->id,
            'direcao' => 'entrada',
            'origem' => 'cliente',
            'texto' => $texto,
            'wa_message_id' => $waId,
            'lida' => false,
        ]);

        // conversa reaberta apos fechar = atendimento novo: agente so olha daqui pra frente
        if ($reabrindo) {
            $ctx = $conversa->contexto ?? [];
            $ctx['reinicio_id'] = $msg->id;
            // atendimento novo começa limpo (trecho/data/poltrona do atendimento anterior não valem mais).
            // Exceção: PIX já pago e passagem ainda não emitida — aí mantém pra não perder a compra.
            if (! (! empty($ctx['pago']) && empty($ctx['passagem_id']))) {
                unset($ctx['venda'], $ctx['passageiros'], $ctx['poltronas_agente'], $ctx['poltrona_agente'], $ctx['pref_poltrona'], $ctx['lancha_agente'], $ctx['pago'], $ctx['passagem_id'], $ctx['ocioso_aviso_em'], $ctx['mapa_pendente']);
                try { app(\App\Services\Vagas::class)->liberarConversa($conversa->id); } catch (\Throwable $e) {}
            }
            $conversa->forceFill(['contexto' => $ctx])->save();
        }

        return $msg;
    }

    public const BOASVINDAS_PADRAO = "⏰ *ATENDIMENTO*\nSeg à Sex: 08h às 17:00h\nSáb/feriado: 08h às 12:00h\n\n🎫 *COMPRA DA PASSAGEM*\nNo porto do Ajato (Manaus Moderna/Balsa Laranja) ou pelo WhatsApp via Pix/Transferência\n\nOlá, {saudacao}! 🙋🏻‍♀️";

    /**
     * Mensagem de boas-vindas quando o cliente entra em contato — SÓ no atendimento com OPERADORES.
     * Se o agente de IA vai responder agora, não manda (o agente cumprimenta do jeito dele).
     * {saudacao} vira Bom dia / Boa tarde / Boa noite pelo fuso da empresa; {nome} = 1º nome do cliente.
     */
    public function boasVindas(Conversa $conversa, bool $inicio, $ultimaAntes = null): bool
    {
        $emp = \App\Models\Empresa::find($conversa->empresa_id);
        if (! $emp) return false;
        // config por TELA de atendimento (0 = tela Padrão)
        $tela = \App\Models\AtendTela::daConversa($conversa);
        $bvs = (array) ($emp->config('boasvindas_telas') ?? []);
        $bv = (array) ($bvs[(string) ($tela->id ?? 0)] ?? $bvs[(int) ($tela->id ?? 0)] ?? []);
        if (empty($bv['ativo'])) return false;

        $horas = max(1, min(168, (int) ($bv['horas'] ?? 12)));
        $voltou = $ultimaAntes && \Illuminate\Support\Carbon::parse($ultimaAntes)->lt(now()->subHours($horas));
        if (! $inicio && ! $voltou) return false;

        $ctx = $conversa->contexto ?? [];
        if (! empty($ctx['boasvindas_em']) && \Illuminate\Support\Carbon::parse($ctx['boasvindas_em'])->gt(now()->subHours($horas))) return false;

        // atendimento do AGENTE (IA) respondendo agora -> sem boas-vindas
        if (app(\App\Services\AgenteBot::class)->agenteAtendeAgora($conversa)) return false;

        $h = (int) now()->setTimezone((string) $emp->config('fuso', 'America/Manaus'))->format('G');
        $saud = $h < 12 ? 'Bom dia' : ($h < 18 ? 'Boa tarde' : 'Boa noite');
        $nome = trim((string) (explode(' ', trim((string) $conversa->cliente_nome))[0] ?? ''));
        $texto = trim((string) ($bv['texto'] ?? ''));
        if ($texto === '') $texto = self::BOASVINDAS_PADRAO;
        $texto = str_replace(['{saudacao}', '{SAUDACAO}', '{nome}', '{NOME}'], [$saud, mb_strtoupper($saud), $nome, $nome], $texto);

        $ctx['boasvindas_em'] = now()->toIso8601String();
        $conversa->forceFill(['contexto' => $ctx])->save();

        $img = trim((string) ($bv['imagem'] ?? ''));
        if ($img !== '') {
            $ext = strtolower(pathinfo($img, PATHINFO_EXTENSION));
            $mime = ['png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'][$ext] ?? 'image/jpeg';
            $r = $this->registrarSaidaMidia($conversa, $img, $mime, basename($img), $texto, 'sistema');
            if ($r['ok'] ?? false) return true;
            // imagem falhou: manda ao menos o texto
        }
        $this->registrarSaida($conversa, $texto, 'sistema');
        return true;
    }

    /** Mensagem enviada ao cliente (humano/ia/sistema) -> envia pelo WhatsApp e grava. */
    public function registrarSaida(Conversa $conversa, string $texto, string $origem = 'humano', ?int $userId = null, ?string $remetente = null, string $audioModo = 'texto'): array
    {
        // Nome de quem fala aparece pro cliente no WhatsApp (operador que assumiu ou o agente).
        // O texto é salvo limpo; o prefixo vai só no que sai pelo WhatsApp.
        if ($remetente === null && $origem === 'humano' && $userId) {
            $remetente = optional(\App\Models\User::find($userId))->name;
        }
        $textoWa = $remetente ? '*'.trim($remetente)."*\n".$texto : $texto;

        $conexao = $conversa->conexao;
        $querAudio = in_array($audioModo, ['audio', 'audio_texto'], true);
        $querTextoJunto = ($audioModo === 'audio_texto');
        $envioAudio = null;
        $enviadoAudio = false;

        // Responder em áudio (ex.: cliente mandou áudio). A voz lê o texto limpo, sem o nome em asterisco.
        if ($querAudio && $conexao) {
            $ag  = \App\Models\AtendTela::agentePara($conversa);
            $tok = $ag ? trim((string) ($ag->regras['audio_token'] ?? '')) : '';
            $voz = $ag ? (string) ($ag->regras['audio_voz'] ?? 'alloy') : 'alloy';
            $b64 = app(\App\Services\SinteseVoz::class)->sintetizar($texto, $voz ?: 'alloy', $tok ?: null);
            if ($b64 === '') {
                \Illuminate\Support\Facades\Log::warning('Audio: voz nao gerada (TTS vazio) na conversa '.$conversa->id.'. Confira o token OpenAI do agente (campo "Token OpenAI p/ audio").');
            } else {
                $envioAudio = $this->wa->enviarAudio($conexao, $conversa->cliente_telefone, $b64);
                $enviadoAudio = ($envioAudio['ok'] ?? false);
                if (! $enviadoAudio) {
                    \Illuminate\Support\Facades\Log::warning('Audio: falha ao ENVIAR pelo WhatsApp na conversa '.$conversa->id.': '.($envioAudio['erro'] ?? 'erro'));
                }
            }
        }

        // Texto: manda quando NÃO é só-áudio, quando é áudio+texto, ou como fallback se o áudio falhou.
        $envioTexto = null;
        if (! $querAudio || $querTextoJunto || ! $enviadoAudio) {
            $envioTexto = $conexao
                ? $this->wa->enviarTexto($conexao, $conversa->cliente_telefone, $textoWa)
                : ['ok' => false, 'erro' => 'Conversa sem conexão de WhatsApp.'];
        }

        // Resultado representativo (prioriza o texto quando houve; senão o áudio).
        $envio = $envioTexto ?? $envioAudio ?? ['ok' => false, 'erro' => 'Conversa sem conexão de WhatsApp.'];
        $envio['ok'] = (($envioTexto['ok'] ?? false) || ($envioAudio['ok'] ?? false));

        $msg = Mensagem::create([
            'empresa_id' => $conversa->empresa_id,
            'conversa_id' => $conversa->id,
            'direcao' => 'saida',
            'origem' => $origem,
            'texto' => $texto,
            'user_id' => $userId,
            'wa_message_id' => $envio['resposta']['key']['id'] ?? ($envio['resposta']['messages'][0]['id'] ?? null),
            'lida' => true,
            'meta' => $envio['ok'] ? ($enviadoAudio ? ['audio' => true] : null) : ['erro' => $envio['erro'] ?? 'falha'],
        ]);

        $conversa->ultima_msg_texto = mb_substr($texto, 0, 255);
        $conversa->ultima_msg_origem = $origem;
        $conversa->ultima_msg_em = now();
        $conversa->save();

        return ['ok' => $envio['ok'] ?? false, 'mensagem' => $msg, 'erro' => $envio['erro'] ?? null];
    }

    /** Envia uma MÍDIA (foto, vídeo, áudio, arquivo) na conversa e grava no histórico. $caminho = 'storage/...' (disco público). */
    public function registrarSaidaMidia(Conversa $conversa, string $caminho, string $mime, string $nome, string $legenda = '', string $origem = 'humano', ?int $userId = null): array
    {
        $conexao = $conversa->conexao;
        $abs = public_path($caminho);
        if (! is_file($abs)) $abs = storage_path('app/public/'.preg_replace('#^storage/#', '', $caminho));
        if (! $conexao) $envio = ['ok' => false, 'erro' => 'Conversa sem conexão de WhatsApp.'];
        elseif (! is_file($abs)) $envio = ['ok' => false, 'erro' => 'Arquivo não encontrado.'];
        else $envio = $this->wa->enviarMidia($conexao, $conversa->cliente_telefone, base64_encode((string) file_get_contents($abs)), $mime, $nome, $legenda);

        $rotulo = str_starts_with($mime, 'image/') ? '📷 Foto' : (str_starts_with($mime, 'video/') ? '🎬 Vídeo' : (str_starts_with($mime, 'audio/') ? '🎤 Áudio' : '📎 '.$nome));
        $msg = Mensagem::create([
            'empresa_id' => $conversa->empresa_id, 'conversa_id' => $conversa->id, 'direcao' => 'saida', 'origem' => $origem,
            'texto' => $legenda !== '' ? $legenda : $rotulo, 'user_id' => $userId,
            'wa_message_id' => $envio['resposta']['key']['id'] ?? null, 'lida' => true,
            'meta' => ['arquivo' => $caminho, 'mime' => $mime, 'nome' => $nome] + (($envio['ok'] ?? false) ? [] : ['erro' => $envio['erro'] ?? 'falha']),
        ]);
        $conversa->ultima_msg_texto = mb_substr($legenda !== '' ? $legenda : $rotulo, 0, 255);
        $conversa->ultima_msg_origem = $origem;
        $conversa->ultima_msg_em = now();
        $conversa->save();
        return ['ok' => $envio['ok'] ?? false, 'mensagem' => $msg, 'erro' => $envio['erro'] ?? null];
    }

    /** Humano assume a conversa. */
    public function assumirHumano(Conversa $conversa, int $userId): void
    {
        $conversa->status = 'humano';
        $conversa->ia_ativa = false;
        $conversa->precisa_humano = false;
        $conversa->assumida_por = $userId;
        $conversa->atendida = true;
        $conversa->nao_lidas = 0;
        $conversa->save();
    }

    /** A IA transferiu pro humano: entra na fila de atendimento com alerta/bip. */
    public function transferir(Conversa $conversa, ?string $motivo = null): void
    {
        $conversa->forceFill([
            'status' => 'aguardando',
            'ia_ativa' => false,
            'precisa_humano' => true,
            'transferida_motivo' => $motivo ? mb_substr($motivo, 0, 160) : null,
            'transferida_em' => now(),
            'atendida' => false,
        ])->save();
    }
}
