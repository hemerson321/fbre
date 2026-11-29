<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CaixaController;
use App\Http\Controllers\PrestacaoController;
use App\Http\Controllers\EncomendaController;
use App\Http\Controllers\ImpressaoController;
use App\Http\Controllers\Admin\EmpresaController;
use App\Http\Controllers\Admin\PagamentoController;
use App\Http\Controllers\Admin\LlmController;
use App\Http\Controllers\Admin\AgenteController;
use App\Http\Controllers\Admin\AgenteDemoController;
use App\Http\Controllers\Admin\CamaroteController;
use App\Http\Controllers\Admin\WhatsappController;
use App\Http\Controllers\Admin\CadastroController;
use App\Http\Controllers\Admin\UsuarioController;
use App\Http\Controllers\RelatorioController;
use App\Http\Controllers\ViagemController;
use App\Http\Controllers\Admin\RotaController;
use App\Http\Controllers\SyncController;
use App\Http\Controllers\PreCadastroController;
use App\Http\Controllers\WebhookController;
use App\Http\Controllers\CobrancaController;
use App\Http\Controllers\MpWebhookController;
use App\Http\Controllers\AtendimentoController;
use App\Http\Controllers\AcertoController;
use App\Http\Controllers\CapturaController;
use App\Http\Controllers\PreCadastroPublicController;
use Illuminate\Support\Facades\Route;

// ---------------- Pré-cadastro público (cliente via QR, sem login) ----------------
Route::get('/pre/{slug}', [PreCadastroPublicController::class, 'form'])->where('slug', '[a-z0-9-]+')->name('pre.form');
Route::post('/pre/{slug}', [PreCadastroPublicController::class, 'store'])->where('slug', '[a-z0-9-]+')->name('pre.store');

// Autoatendimento publico — cliente cadastra a propria passagem pelo link do WhatsApp (sem login)
Route::get('/cad/{token}', [\App\Http\Controllers\AutoatendimentoController::class, 'form'])->where('token', '[a-z0-9]+')->name('auto.form');
Route::post('/cad/{token}/poltronas', [\App\Http\Controllers\AutoatendimentoController::class, 'poltronas'])->where('token', '[a-z0-9]+')->name('auto.poltronas');
Route::post('/cad/{token}/finalizar', [\App\Http\Controllers\AutoatendimentoController::class, 'finalizar'])->where('token', '[a-z0-9]+')->name('auto.finalizar');
Route::get('/pre/{slug}/ok/{codigo}', [PreCadastroPublicController::class, 'ok'])->where('slug', '[a-z0-9-]+')->name('pre.ok');

// Webhook de WhatsApp (publico, sem login) — Evolution (nao oficial) e Meta Cloud (oficial)
Route::get('/wa/webhook/{conexao}', [WebhookController::class, 'verificar'])->where('conexao', '[0-9]+')->name('wa.webhook.verify');
Route::post('/wa/webhook/{conexao}', [WebhookController::class, 'receber'])->where('conexao', '[0-9]+')->name('wa.webhook');

// Webhook do Mercado Pago (publico) — confirma pagamento e da baixa
Route::match(['get', 'post'], '/mp/webhook/{api}', [MpWebhookController::class, 'receber'])->where('api', '[0-9]+')->name('mp.webhook');

// ---------------- Captura por foto (celular lê RG, sem login) ----------------
Route::get('/c', [CapturaController::class, 'mobile'])->name('captura.mobile');
Route::post('/c/enviar', [CapturaController::class, 'enviar'])->name('captura.enviar');

// ---------------- Autenticação ----------------
// Digital Signage — player público da TV (sem login; o token do link identifica a tela)
Route::get('/tv/{token}', [\App\Http\Controllers\SignagePlayerController::class, 'show'])->name('signage.player');
Route::get('/tv/{token}/dados', [\App\Http\Controllers\SignagePlayerController::class, 'dados'])->name('signage.dados');
// Áudio terminal — player público (sem login; o token identifica o terminal)
Route::get('/audio/{token}', [\App\Http\Controllers\MarketingPlayerController::class, 'show'])->name('audio.player');
Route::get('/audio/{token}/dados', [\App\Http\Controllers\MarketingPlayerController::class, 'dados'])->name('audio.dados');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'form'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);
});
Route::post('/logout', [AuthController::class, 'logout'])->name('logout')->middleware('auth');
Route::view('/bloqueado', 'auth.bloqueado')->middleware('auth')->name('bloqueado');

// Manifest dinamico do PWA: usa a logo da empresa como icone do app instalado
Route::get('/manifest.webmanifest', function () {
    // resolve a empresa pelo DOMINIO (o manifest e buscado sem sessao/login,
    // entao Tenant::empresa() viria vazio e cairia no padrao FBRE)
    $e = \App\Models\Empresa::where('dominio', request()->getHost())->first()
        ?: \App\Support\Tenant::empresa();
    $nome = $e?->nomeExibicao() ?: 'FBRE';
    $icones = $e ? $e->iconesPwa() : [];
    $i192 = $icones['192'] ?? ($e?->logo ?: 'img/icon.png');
    $i512 = $icones['512'] ?? ($e?->logo ?: 'img/icon.png');
    $v = $e?->updated_at?->timestamp ?? 1;
    $cor = $e?->cor_primaria ?: '#0b2a4a';
    return response()->json([
        'name' => $nome,
        'short_name' => \Illuminate\Support\Str::limit($nome, 15, ''),
        'start_url' => '/',
        'scope' => '/',
        'display' => 'standalone',
        'background_color' => '#ffffff',
        'theme_color' => $cor,
        'icons' => [
            ['src' => '/'.ltrim($i192, '/').'?v='.$v, 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => '/'.ltrim($i512, '/').'?v='.$v, 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => '/'.ltrim($i512, '/').'?v='.$v, 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
        ],
    ], 200, ['Content-Type' => 'application/manifest+json'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
})->name('manifest');

Route::middleware('auth')->group(function () {
    Route::get('/', [EncomendaController::class, 'inicio'])->name('inicio');

    // ---------------- Encomendas ----------------
    Route::get('/encomendas', [EncomendaController::class, 'index'])->name('encomendas.index')->middleware('perm:encomenda.ver');
    Route::get('/encomendas/nova', [EncomendaController::class, 'create'])->name('encomendas.create')->middleware('perm:cadastra');
    Route::post('/encomendas', [EncomendaController::class, 'store'])->name('encomendas.store')->middleware('perm:cadastra');
    Route::get('/encomendas/{encomenda}', [EncomendaController::class, 'show'])->name('encomendas.show');
    Route::post('/encomendas/{encomenda}/pagar', [EncomendaController::class, 'pagar'])->name('encomendas.pagar')->middleware('perm:baixa');
    Route::post('/encomendas/{encomenda}/entregar', [EncomendaController::class, 'entregar'])->name('encomendas.entregar')->middleware('perm:baixa');
    Route::post('/encomendas/{encomenda}/avisar-chegada', [EncomendaController::class, 'avisarChegada'])->name('encomendas.avisar-chegada')->middleware('perm:baixa');
    Route::post('/encomendas/{encomenda}/cancelar', [EncomendaController::class, 'cancelar'])->name('encomendas.cancelar')->middleware('perm:admin');
    Route::get('/pessoas/buscar', [EncomendaController::class, 'buscarPessoa'])->name('pessoas.buscar');

    // ---------- PASSAGEM ----------
    Route::get('/passagens', [\App\Http\Controllers\PassagemController::class, 'index'])->name('passagens.index')->middleware('perm:passagem.ver');
    Route::get('/passagens/nova', [\App\Http\Controllers\PassagemController::class, 'create'])->name('passagens.create')->middleware('perm:passagem');
    Route::post('/passagens', [\App\Http\Controllers\PassagemController::class, 'store'])->name('passagens.store')->middleware('perm:passagem');
    // Cliente faturado: busca + cadastro rapido direto da venda (JSON)
    Route::get('/passagens/clientes-faturado/buscar', [\App\Http\Controllers\Admin\ClienteFaturadoController::class, 'buscar'])->name('passagens.cliente-faturado.buscar')->middleware('perm:passagem');
    Route::post('/passagens/clientes-faturado', [\App\Http\Controllers\Admin\ClienteFaturadoController::class, 'criarRapido'])->name('passagens.cliente-faturado.criar')->middleware('perm:passagem');
    // Clientes faturado (a receber) — operador lista / cadastra / edita
    Route::get('/clientes-faturado', [\App\Http\Controllers\Admin\ClienteFaturadoController::class, 'index'])->name('clientes-faturado')->middleware('perm:passagem');
    Route::post('/clientes-faturado', [\App\Http\Controllers\Admin\ClienteFaturadoController::class, 'store'])->name('clientes-faturado.store')->middleware('perm:passagem');
    Route::post('/clientes-faturado/{cliente}', [\App\Http\Controllers\Admin\ClienteFaturadoController::class, 'update'])->name('clientes-faturado.update')->middleware('perm:passagem');
    Route::delete('/clientes-faturado/{cliente}', [\App\Http\Controllers\Admin\ClienteFaturadoController::class, 'destroy'])->name('clientes-faturado.destroy')->middleware('perm:passagem');
    // Financeiro: contas a receber (faturados) — gate de permissao no controller (perm_financeiro ou admin)
    Route::get('/financeiro/contas-receber', [\App\Http\Controllers\FinanceiroController::class, 'contasReceber'])->name('financeiro.contas-receber');
    Route::post('/financeiro/contas-receber/baixar', [\App\Http\Controllers\FinanceiroController::class, 'baixar'])->name('financeiro.baixar');
    Route::post('/financeiro/{passagem}/desfazer-baixa', [\App\Http\Controllers\FinanceiroController::class, 'desfazerBaixa'])->name('financeiro.desfazer-baixa');
    Route::get('/passagens/camarote', [\App\Http\Controllers\PassagemController::class, 'camaroteCreate'])->name('passagens.camarote.create')->middleware('perm:camarote');
    Route::post('/passagens/camarote', [\App\Http\Controllers\PassagemController::class, 'camaroteStore'])->name('passagens.camarote.store')->middleware('perm:camarote');
    Route::get('/passagens/camarotes', [\App\Http\Controllers\PassagemController::class, 'camarotesMapa'])->name('passagens.camarotes')->middleware('perm:camarote');
    Route::get('/passagens/camarote-lista', [\App\Http\Controllers\PassagemController::class, 'camaroteLista'])->name('passagens.camarote.lista')->middleware('perm:camarote');
    Route::get('/passagens/lista', [\App\Http\Controllers\PassagemController::class, 'manifesto'])->name('passagens.manifesto')->middleware('perm:passagem.ver');
    Route::get('/passagens/caixa-viagem', [\App\Http\Controllers\PassagemController::class, 'caixaViagem'])->name('passagens.caixa-viagem')->middleware('perm:passagem.ver');
    Route::get('/passagens/assentos', [\App\Http\Controllers\PassagemController::class, 'assentos'])->name('passagens.assentos')->middleware('perm:passagem.ver');
    // Transferencia GLOBAL de transporte (Fase 1) — antes das rotas /passagens/{passagem}
    Route::get('/passagens/transferencia', [\App\Http\Controllers\PassagemController::class, 'transferencia'])->name('passagens.transferencia')->middleware('perm:admin');
    Route::post('/passagens/transferencia', [\App\Http\Controllers\PassagemController::class, 'transferenciaProcessar'])->name('passagens.transferencia.processar')->middleware('perm:admin');
    // Ferramentas → importar manifesto em PDF do sistema antigo (sem IA)
    Route::get('/ferramentas/importar-pdf', [\App\Http\Controllers\ImportacaoController::class, 'index'])->name('importacao.index')->middleware('perm:admin');
    Route::post('/ferramentas/importar-pdf/analisar', [\App\Http\Controllers\ImportacaoController::class, 'analisar'])->name('importacao.analisar')->middleware('perm:admin');
    Route::post('/ferramentas/importar-pdf/importar', [\App\Http\Controllers\ImportacaoController::class, 'importar'])->name('importacao.importar')->middleware('perm:admin');
    Route::delete('/ferramentas/importar-pdf/{importacao}', [\App\Http\Controllers\ImportacaoController::class, 'excluir'])->name('importacao.excluir')->middleware('perm:admin');

    // Travar poltronas (não vendáveis) — antes das rotas /passagens/{passagem}
    Route::get('/passagens/travar-poltronas', [\App\Http\Controllers\PassagemController::class, 'bloqueios'])->name('passagens.bloqueios')->middleware('perm:passagem');
    Route::post('/passagens/travar-poltronas', [\App\Http\Controllers\PassagemController::class, 'bloquearPoltrona'])->name('passagens.bloquear')->middleware('perm:passagem');
    Route::post('/passagens/travar-poltronas/liberar', [\App\Http\Controllers\PassagemController::class, 'desbloquearPoltrona'])->name('passagens.desbloquear')->middleware('perm:passagem');
    Route::get('/passagens/gratuidade', [\App\Http\Controllers\PassagemController::class, 'gratuidade'])->name('passagens.gratuidade')->middleware('perm:passagem');
    Route::post('/passagens/poltrona-hold', [\App\Http\Controllers\PassagemController::class, 'poltronaHold'])->name('passagens.poltrona-hold')->middleware('perm:passagem');
    Route::post('/passagens/editar-massa', [\App\Http\Controllers\PassagemController::class, 'editarMassa'])->name('passagens.editar-massa')->middleware('perm:passagem.ver');
    Route::get('/passagens/{passagem}/editar-dados', [\App\Http\Controllers\PassagemController::class, 'editarDados'])->name('passagens.editar-dados')->middleware('perm:passagem.ver');
    Route::post('/passagens/{passagem}/atualizar', [\App\Http\Controllers\PassagemController::class, 'atualizar'])->name('passagens.atualizar')->middleware('perm:passagem.ver');
    Route::get('/passagens/{passagem}/editar', [\App\Http\Controllers\PassagemController::class, 'editar'])->name('passagens.editar')->middleware('perm:passagem.ver');

    Route::get('/passagens/minhas-vendas', [\App\Http\Controllers\PassagemController::class, 'minhasVendas'])->name('passagens.minhas-vendas')->middleware('perm:passagem.ver');
    Route::get('/passagens/minhas-vendas/exportar', [\App\Http\Controllers\PassagemController::class, 'minhasVendasExportar'])->name('passagens.minhas-vendas.exportar')->middleware('perm:passagem.ver');
    Route::get('/passagens/checkin', [\App\Http\Controllers\PassagemController::class, 'scanner'])->name('passagens.scanner')->middleware('perm:passagem.baixa');
    Route::get('/passagens/checkin/buscar', [\App\Http\Controllers\PassagemController::class, 'buscarCheckin'])->name('passagens.scanner.buscar')->middleware('perm:passagem.baixa');
    // Canal de atendimento (WhatsApp) — caixa de conversas
    Route::get('/passagens/atendimento', [AtendimentoController::class, 'index'])->name('atendimento.index')->middleware('perm:passagem.atendimento');
    Route::get('/passagens/atendimento-alertas', [AtendimentoController::class, 'alertas'])->name('atendimento.alertas')->middleware('perm:passagem.atendimento');
    Route::get('/passagens/atendimento-lista', [AtendimentoController::class, 'lista'])->name('atendimento.lista')->middleware('perm:passagem.atendimento');
    Route::get('/passagens/atendimento/{conversa}', [AtendimentoController::class, 'show'])->name('atendimento.show')->middleware('perm:passagem.atendimento');
    Route::get('/passagens/atendimento/{conversa}/mensagens', [AtendimentoController::class, 'mensagens'])->name('atendimento.mensagens')->middleware('perm:passagem.atendimento');
    Route::post('/passagens/atendimento/{conversa}/responder', [AtendimentoController::class, 'responder'])->name('atendimento.responder')->middleware('perm:passagem.atendimento');
    Route::post('/passagens/atendimento/{conversa}/assumir', [AtendimentoController::class, 'assumir'])->name('atendimento.assumir')->middleware('perm:passagem.atendimento');
    Route::post('/passagens/atendimento/{conversa}/auto-link', [\App\Http\Controllers\AutoatendimentoController::class, 'gerar'])->name('atendimento.autolink')->middleware('perm:passagem.atendimento');
    Route::post('/passagens/atendimento/{conversa}/fechar', [AtendimentoController::class, 'fechar'])->name('atendimento.fechar')->middleware('perm:passagem.atendimento');
    Route::post('/passagens/atendimento/{conversa}/enviar-bilhete/{passagem}', [AtendimentoController::class, 'enviarBilhete'])->name('atendimento.enviar-bilhete')->middleware('perm:passagem.atendimento');
    Route::get('/passagens/atendimento/{conversa}/prefill', [AtendimentoController::class, 'prefill'])->name('atendimento.prefill')->middleware('perm:passagem.atendimento');
    Route::get('/passagens/atendimento-vendas-busca', [AtendimentoController::class, 'vendasBusca'])->name('atendimento.vendas-busca')->middleware('perm:passagem.atendimento');
    Route::post('/passagens/atendimento-apagar-todas', [AtendimentoController::class, 'destroyConversasTodas'])->name('atendimento.conversas.destroy-todas')->middleware('perm:passagem.atendimento');
    Route::post('/passagens/atendimento/{conversa}/apagar', [AtendimentoController::class, 'destroyConversa'])->name('atendimento.conversa.destroy')->middleware('perm:passagem.atendimento');
    Route::post('/passagens/atendimento/{conversa}/vendas-apagar-todas', [AtendimentoController::class, 'destroyVendasTodas'])->name('atendimento.vendas.destroy-todas')->middleware('perm:passagem.atendimento');
    Route::post('/passagens/atendimento/{conversa}/venda/{passagem}/apagar', [AtendimentoController::class, 'destroyVenda'])->name('atendimento.venda.destroy')->middleware('perm:passagem.atendimento');
    Route::post('/passagens/atendimento/{conversa}/links-apagar-todos', [AtendimentoController::class, 'destroyLinksTodos'])->name('atendimento.links.destroy-todos')->middleware('perm:passagem.atendimento');
    Route::post('/passagens/atendimento/{conversa}/link/{autoLink}/apagar', [AtendimentoController::class, 'destroyLink'])->name('atendimento.link.destroy')->middleware('perm:passagem.atendimento');
    Route::post('/passagens/atendimento/{conversa}/reiniciar', [AtendimentoController::class, 'reiniciar'])->name('atendimento.reiniciar')->middleware('perm:passagem.atendimento');
    // Atendimento — telas de atendimento (cada tela = números de WhatsApp + quem atende); só administrador
    Route::get('/passagens/atendimento-telas', [\App\Http\Controllers\AtendTelaController::class, 'index'])->name('atendimento.telas')->middleware('perm:passagem.atendimento');
    Route::post('/passagens/atendimento-telas/{tela}/boas-vindas', [\App\Http\Controllers\AtendTelaController::class, 'boasVindas'])->whereNumber('tela')->name('atendimento.telas.boasvindas')->middleware('perm:passagem.atendimento');
    Route::post('/passagens/atendimento-telas/{tela?}', [\App\Http\Controllers\AtendTelaController::class, 'salvar'])->name('atendimento.telas.salvar')->middleware('perm:passagem.atendimento');
    Route::delete('/passagens/atendimento-telas/{tela}', [\App\Http\Controllers\AtendTelaController::class, 'excluir'])->name('atendimento.telas.excluir')->middleware('perm:passagem.atendimento');
    // Atendimento — custo da IA por conversa + simulação mensal (só administrador; o controller confere)
    Route::get('/passagens/atendimento-custos', [\App\Http\Controllers\AtendimentoCustoController::class, 'index'])->name('atendimento.custos')->middleware('perm:passagem.atendimento');
    Route::post('/passagens/atendimento-custos', [\App\Http\Controllers\AtendimentoCustoController::class, 'salvar'])->name('atendimento.custos.salvar')->middleware('perm:passagem.atendimento');
    Route::post('/passagens/atendimento-custos/zerar', [\App\Http\Controllers\AtendimentoCustoController::class, 'zerar'])->name('atendimento.custos.zerar')->middleware('perm:passagem.atendimento');
    // Atendimento — modo operador: CRM Kanban, etiquetas, respostas rápidas/funil, agendamento, envio em massa e status
    Route::middleware('perm:passagem.atendimento')->group(function () {
        Route::get('/passagens/atendimento-kanban', [\App\Http\Controllers\AtendimentoCrmController::class, 'kanban'])->name('atendimento.kanban');
        Route::get('/passagens/atendimento-ferramentas', [\App\Http\Controllers\AtendimentoCrmController::class, 'ferramentas'])->name('atendimento.ferramentas');
        Route::post('/passagens/atendimento/{conversa}/funil', [\App\Http\Controllers\AtendimentoCrmController::class, 'moverFunil'])->name('atendimento.funil');
        Route::post('/passagens/atendimento/{conversa}/etiqueta', [\App\Http\Controllers\AtendimentoCrmController::class, 'etiquetaToggle'])->name('atendimento.etiqueta.toggle');
        Route::post('/passagens/atendimento/{conversa}/agendar', [\App\Http\Controllers\AtendimentoCrmController::class, 'agendar'])->name('atendimento.agendar');
        Route::post('/passagens/atendimento/{conversa}/usar/{resposta}', [\App\Http\Controllers\AtendimentoCrmController::class, 'respostaUsar'])->name('atendimento.resposta.usar');
        Route::post('/passagens/atendimento-ferramentas/resposta/{resposta?}', [\App\Http\Controllers\AtendimentoCrmController::class, 'respostaSalvar'])->name('atendimento.resposta.salvar');
        Route::post('/passagens/atendimento-ferramentas/importar-respostas', [\App\Http\Controllers\AtendimentoCrmController::class, 'respostaImportar'])->name('atendimento.resposta.importar');
        Route::delete('/passagens/atendimento-ferramentas/resposta/{resposta}', [\App\Http\Controllers\AtendimentoCrmController::class, 'respostaExcluir'])->name('atendimento.resposta.excluir');
        Route::post('/passagens/atendimento-ferramentas/etiqueta/{etiqueta?}', [\App\Http\Controllers\AtendimentoCrmController::class, 'etiquetaSalvar'])->name('atendimento.etiqueta.salvar');
        Route::delete('/passagens/atendimento-ferramentas/etiqueta/{etiqueta}', [\App\Http\Controllers\AtendimentoCrmController::class, 'etiquetaExcluir'])->name('atendimento.etiqueta.excluir');
        Route::post('/passagens/atendimento-ferramentas/agendada/{agendada}/cancelar', [\App\Http\Controllers\AtendimentoCrmController::class, 'agendadaCancelar'])->name('atendimento.agendada.cancelar');
        Route::post('/passagens/atendimento-ferramentas/lote/cancelar', [\App\Http\Controllers\AtendimentoCrmController::class, 'loteCancelar'])->name('atendimento.lote.cancelar');
        Route::post('/passagens/atendimento-ferramentas/massa', [\App\Http\Controllers\AtendimentoCrmController::class, 'massa'])->name('atendimento.massa');
        Route::post('/passagens/atendimento-ferramentas/status', [\App\Http\Controllers\AtendimentoCrmController::class, 'status'])->name('atendimento.status');
    });
    Route::post('/passagens/captura/novo', [CapturaController::class, 'novo'])->name('captura.novo')->middleware('perm:passagem');
    Route::get('/passagens/captura/pendentes', [CapturaController::class, 'pendentes'])->name('captura.pendentes')->middleware('perm:passagem');
    Route::post('/passagens/captura/ocr', [CapturaController::class, 'ocrDireto'])->name('captura.ocr')->middleware('perm:passagem');
    Route::post('/passagens/captura/{captura}/usar', [CapturaController::class, 'usar'])->name('captura.usar')->middleware('perm:passagem');
    // Revendedor: filiados + acerto
    Route::get('/checkin/{passagem}', [\App\Http\Controllers\PassagemController::class, 'checkin'])->name('checkin')->middleware('perm:passagem.baixa');
    Route::get('/meus-filiados', [AcertoController::class, 'meus'])->name('filiados.meus');
    Route::post('/meus-filiados/salvar/{filiado?}', [AcertoController::class, 'salvarFiliado'])->name('filiados.salvar');
    Route::post('/meus-filiados/{filiado}/baixa', [AcertoController::class, 'baixaFiliado'])->name('filiados.baixa');
    Route::post('/meu/acertar-empresa', [AcertoController::class, 'pagarEmpresa'])->name('acertos.pagar-empresa');
    Route::post('/meu/acertar-dono/{embarcacao}', [AcertoController::class, 'pagarDono'])->name('acertos.pagar-dono');
    // Dono do transporte: area "Meu transporte"
    Route::get('/meu-transporte', [\App\Http\Controllers\MeuTransporteController::class, 'index'])->name('meu-transporte');
    Route::post('/meu-transporte/{embarcacao}/baixa-balcao', [\App\Http\Controllers\MeuTransporteController::class, 'baixaBalcao'])->name('meu-transporte.baixa-balcao');
    Route::post('/meu-transporte/{embarcacao}/baixa-agente/{agente}', [\App\Http\Controllers\MeuTransporteController::class, 'baixaAgente'])->name('meu-transporte.baixa-agente');
    Route::get('/meu-transporte/{embarcacao}/relatorio', [\App\Http\Controllers\MeuTransporteController::class, 'relatorio'])->name('meu-transporte.relatorio');
    Route::post('/meu-transporte/desfazer-acerto', [\App\Http\Controllers\MeuTransporteController::class, 'desfazerAcerto'])->name('meu-transporte.desfazer-acerto');

    // Acertos do agente externo (deve a empresa + deve aos donos)
    Route::get('/meus-acertos', [AcertoController::class, 'meuAgente'])->name('meus-acertos');
    // Simulacao (demo): entrar como usuario de cada papel para demonstrar ao cliente
    Route::get('/simulacao', [\App\Http\Controllers\SimulacaoController::class, 'index'])->name('simulacao');
    Route::post('/simulacao/entrar', [\App\Http\Controllers\SimulacaoController::class, 'entrar'])->name('simulacao.entrar');
    Route::post('/simulacao/sair', [\App\Http\Controllers\SimulacaoController::class, 'sair'])->name('simulacao.sair');
    Route::get('/simulacao/telas', [\App\Http\Controllers\SimulacaoController::class, 'telas'])->name('simulacao.telas');
    Route::get('/simulacao/tela/{user}', [\App\Http\Controllers\SimulacaoController::class, 'tela'])->name('simulacao.tela');
    Route::get('/passagens/{passagem}/comprovante', [\App\Http\Controllers\PassagemController::class, 'comprovante'])->name('passagens.comprovante')->middleware('perm:passagem.ver');
    Route::get('/passagens/{passagem}/recibo', [\App\Http\Controllers\PassagemController::class, 'recibo'])->name('passagens.recibo')->middleware('perm:passagem.ver');
    Route::get('/orcamentos', [\App\Http\Controllers\OrcamentoController::class, 'index'])->name('orcamentos.index')->middleware('perm:passagem');
    Route::get('/orcamentos/gerar', [\App\Http\Controllers\OrcamentoController::class, 'gerar'])->name('orcamentos.gerar')->middleware('perm:passagem');
    Route::post('/orcamentos/salvar', [\App\Http\Controllers\OrcamentoController::class, 'salvar'])->name('orcamentos.salvar')->middleware('perm:passagem');
    Route::get('/orcamentos/{orcamento}/editar', [\App\Http\Controllers\OrcamentoController::class, 'editar'])->name('orcamentos.editar')->middleware('perm:passagem');
    Route::post('/orcamentos/{orcamento}/excluir', [\App\Http\Controllers\OrcamentoController::class, 'excluir'])->name('orcamentos.excluir')->middleware('perm:passagem');
    Route::get('/passagens/{passagem}/etiqueta/{pax}', [\App\Http\Controllers\PassagemController::class, 'etiqueta'])->name('passagens.etiqueta')->middleware('perm:passagem.ver');
    Route::post('/passagens/{passagem}/etiqueta/{pax}/direto', [\App\Http\Controllers\PassagemController::class, 'etiquetaDireto'])->name('passagens.etiqueta-direto')->middleware('perm:passagem.ver');
    Route::post('/passagens/{passagem}/imprimir-direto', [\App\Http\Controllers\PassagemController::class, 'imprimirDireto'])->name('passagens.imprimir-direto')->middleware('perm:passagem.ver');
    Route::get('/passagens/{passagem}', [\App\Http\Controllers\PassagemController::class, 'show'])->name('passagens.show')->middleware('perm:passagem.ver');
    Route::post('/passagens/{passagem}/pagar', [\App\Http\Controllers\PassagemController::class, 'pagar'])->name('passagens.pagar')->middleware('perm:passagem.baixa');
    Route::get('/imprimir/pix-passagem/{passagem}', [\App\Http\Controllers\CobrancaController::class, 'pixPassagem'])->name('imprimir.pix.passagem')->middleware('perm:passagem.baixa');
    // PIX dinâmico avulso: gera e aguarda pagamento (pedido criado só depois de confirmar)
    Route::post('/cobranca/pix/gerar', [CobrancaController::class, 'gerarAvulso'])->name('cobranca.pix.gerar');
    Route::get('/cobranca/{cobranca}/status', [CobrancaController::class, 'status'])->name('cobranca.pix.status');
    Route::get('/cobranca/{cobranca}/imprimir', [CobrancaController::class, 'imprimir'])->name('cobranca.pix.imprimir');
    Route::post('/cobranca/{cobranca}/imprimir-direto', [CobrancaController::class, 'imprimirDireto'])->name('cobranca.pix.direto');
    Route::post('/cobranca/{cobranca}/cancelar', [CobrancaController::class, 'cancelar'])->name('cobranca.pix.cancelar');
    Route::post('/passagens/{passagem}/embarcar', [\App\Http\Controllers\PassagemController::class, 'embarcar'])->name('passagens.embarcar')->middleware('perm:passagem.baixa');
    Route::post('/passagens/{passagem}/pax/{pax}/obs', [\App\Http\Controllers\PassagemController::class, 'paxObs'])->name('passagens.pax-obs')->middleware('perm:passagem.ver');
    Route::post('/passagens/{passagem}/checkin-pax/{pax}', [\App\Http\Controllers\PassagemController::class, 'checkinPax'])->name('passagens.checkin-pax')->middleware('perm:passagem.baixa');
    Route::post('/passagens/{passagem}/cancelar', [\App\Http\Controllers\PassagemController::class, 'cancelar'])->name('passagens.cancelar')->middleware('perm:admin');
    Route::post('/passagens/{passagem}/excluir', [\App\Http\Controllers\PassagemController::class, 'excluir'])->name('passagens.excluir')->middleware('perm:passagem.ver');
    Route::post('/passagens/{passagem}/transferir', [\App\Http\Controllers\PassagemController::class, 'transferir'])->name('passagens.transferir')->middleware('perm:admin');
    Route::post('/passagens/{passagem}/trocar-viagem', [\App\Http\Controllers\PassagemController::class, 'trocarViagem'])->name('passagens.trocar-viagem')->middleware('perm:admin');

    // ---------- FRETE ----------
    Route::get('/fretes', [\App\Http\Controllers\FreteController::class, 'index'])->name('fretes.index')->middleware('perm:frete.ver');
    Route::get('/fretes/novo', [\App\Http\Controllers\FreteController::class, 'create'])->name('fretes.create')->middleware('perm:frete');
    Route::get('/frete/consultar-nf', [\App\Http\Controllers\FreteController::class, 'consultarNf'])->name('fretes.consultar-nf')->middleware('perm:frete');
    Route::post('/fretes', [\App\Http\Controllers\FreteController::class, 'store'])->name('fretes.store')->middleware('perm:frete');
    Route::get('/fretes/{frete}', [\App\Http\Controllers\FreteController::class, 'show'])->name('fretes.show')->middleware('perm:frete.ver');
    Route::post('/fretes/{frete}/pagar', [\App\Http\Controllers\FreteController::class, 'pagar'])->name('fretes.pagar')->middleware('perm:frete.baixa');
    Route::post('/fretes/{frete}/entregar', [\App\Http\Controllers\FreteController::class, 'entregar'])->name('fretes.entregar')->middleware('perm:frete.baixa');
    Route::post('/fretes/{frete}/cancelar', [\App\Http\Controllers\FreteController::class, 'cancelar'])->name('fretes.cancelar')->middleware('perm:admin');

    // ---------------- Pré-cadastros (operador) ----------------
    Route::middleware('perm:encomenda.precadastro')->group(function () {
        Route::get('/pre-cadastros', [PreCadastroController::class, 'index'])->name('pre.index');
        Route::get('/pre-cadastros/qr', [PreCadastroController::class, 'qr'])->name('pre.qr');
        Route::post('/pre-cadastros/{pre}/cancelar', [PreCadastroController::class, 'cancelar'])->name('pre.cancelar');
    });

    // ---------------- Impressão ----------------
    Route::middleware('perm:imprimir')->group(function () {
        Route::get('/imprimir/comprovante/{encomenda}', [ImpressaoController::class, 'comprovante'])->name('imprimir.comprovante');
        Route::get('/imprimir/pix/{encomenda}', [CobrancaController::class, 'pixEncomenda'])->name('imprimir.pix');
        Route::get('/imprimir/etiqueta/{encomenda}', [ImpressaoController::class, 'etiqueta'])->name('imprimir.etiqueta');
        Route::get('/imprimir/protocolo', [ImpressaoController::class, 'protocolo'])->name('imprimir.protocolo')->middleware('perm:filtro');
        Route::get('/imprimir/listagem', [ImpressaoController::class, 'listagem'])->name('imprimir.listagem')->middleware('perm:filtro');
        Route::post('/imprimir/direto/{encomenda}/{tipo}', [ImpressaoController::class, 'direto'])->name('imprimir.direto');
    });

    // ---------------- Offline / sincronização ----------------
    Route::get('/sync/bootstrap', [SyncController::class, 'bootstrap'])->name('sync.bootstrap');
    Route::post('/sync/encomenda', [SyncController::class, 'encomenda'])->name('sync.encomenda');
    Route::post('/sync/passagem', [SyncController::class, 'passagem'])->name('sync.passagem');
    Route::post('/sync/frete', [SyncController::class, 'frete'])->name('sync.frete');
    Route::post('/sync/baixa', [SyncController::class, 'baixa'])->name('sync.baixa');
    Route::view('/offline', 'offline')->name('offline')->withoutMiddleware('auth');

    // ---------------- Caixa / relatórios ----------------
    Route::get('/caixa', [CaixaController::class, 'index'])->name('caixa.index')->middleware('perm:caixa');
    Route::get('/sync/pulse', [CaixaController::class, 'pulse'])->name('sync.pulse');
    Route::get('/sync/vendas-recentes', [CaixaController::class, 'vendasRecentes'])->name('sync.vendas-recentes');
    Route::get('/sync/badges', [CaixaController::class, 'badges'])->name('sync.badges');
    Route::post('/caixa/avulso', [CaixaController::class, 'avulso'])->name('caixa.avulso')->middleware('perm:avulso');
    Route::post('/caixa/avulso/{avulso}/editar', [CaixaController::class, 'avulsoEditar'])->name('caixa.avulso.editar')->middleware('perm:avulso');
    Route::post('/caixa/avulso/{avulso}/excluir', [CaixaController::class, 'avulsoExcluir'])->name('caixa.avulso.excluir')->middleware('perm:avulso');
    // Prestação de contas com proprietário (balcão): fechar ciclo, baixar saldo, desfazer
    Route::post('/prestacoes/fechar/{embarcacao}', [PrestacaoController::class, 'fechar'])->name('prestacoes.fechar')->middleware('perm:caixa');
    Route::post('/prestacoes/{prestacao}/pagar', [PrestacaoController::class, 'pagar'])->name('prestacoes.pagar')->middleware('perm:caixa');
    Route::post('/prestacoes/{prestacao}/desfazer', [PrestacaoController::class, 'desfazer'])->name('prestacoes.desfazer')->middleware('perm:caixa');
    Route::post('/prestacoes/avulso/{pagamento}/editar', [PrestacaoController::class, 'avulsoEditar'])->name('prestacoes.avulso.editar')->middleware('perm:caixa');
    Route::post('/prestacoes/avulso/{pagamento}/excluir', [PrestacaoController::class, 'avulsoExcluir'])->name('prestacoes.avulso.excluir')->middleware('perm:caixa');
    Route::post('/prestacoes/{prestacao}/avulso', [PrestacaoController::class, 'avulso'])->name('prestacoes.avulso')->middleware('perm:caixa');
    Route::post('/prestacoes/{prestacao}/excluir', [PrestacaoController::class, 'excluir'])->name('prestacoes.excluir')->middleware('perm:caixa');
    Route::post('/prestacoes/desfazer-transporte/{embarcacao}', [PrestacaoController::class, 'desfazerTransporte'])->name('prestacoes.desfazer-transporte')->middleware('perm:caixa');
    Route::post('/prestacoes/operador/{operador}/fechar', [PrestacaoController::class, 'operadorFechar'])->name('prestacoes.operador.fechar')->middleware('perm:caixa');
    Route::post('/prestacoes/operador/{operador}/desfazer', [PrestacaoController::class, 'operadorDesfazer'])->name('prestacoes.operador.desfazer')->middleware('perm:caixa');
    Route::get('/prestacoes/pendentes/{embarcacao}', [PrestacaoController::class, 'pendentes'])->name('prestacoes.pendentes')->middleware('perm:caixa');
    Route::get('/prestacoes/{prestacao}', [PrestacaoController::class, 'detalhe'])->name('prestacoes.detalhe')->middleware('perm:caixa');
    Route::get('/meu-relatorio', [\App\Http\Controllers\CaixaController::class, 'relatorio'])->name('relatorio.meu')->middleware('perm:relatorio');
    Route::get('/meu-relatorio/exportar', [RelatorioController::class, 'exportar'])->name('relatorio.meu.exportar')->middleware('perm:relatorio');
    Route::get('/dashboard-viagens', [\App\Http\Controllers\DashboardViagensController::class, 'index'])->name('passagens.dashboard')->middleware('perm:relatorio');

    // ---------------- Viagens (módulo rotas) ----------------
    Route::get('/viagens', [ViagemController::class, 'index'])->name('viagens.index')->middleware('perm:filtro');
    Route::post('/viagens/{viagem}/status', [ViagemController::class, 'status'])->name('viagens.status')->middleware('perm:baixa');

    // ---------------- Admin da empresa ----------------
    Route::prefix('admin')->middleware('perm:admin')->name('admin.')->group(function () {
        Route::get('/dashboard', [\App\Http\Controllers\Admin\DashboardController::class, 'index'])->name('dashboard');
        // Backup / importar o banco inteiro (só super admin — checado no controller)
        Route::get('/backup', [\App\Http\Controllers\Admin\BackupController::class, 'index'])->name('backup');
        Route::post('/backup/exportar', [\App\Http\Controllers\Admin\BackupController::class, 'exportar'])->name('backup.exportar');
        Route::post('/backup/enviar', [\App\Http\Controllers\Admin\BackupController::class, 'enviar'])->name('backup.enviar');
        Route::post('/backup/importar', [\App\Http\Controllers\Admin\BackupController::class, 'importar'])->name('backup.importar');
        Route::get('/backup/baixar/{arquivo}', [\App\Http\Controllers\Admin\BackupController::class, 'baixar'])->name('backup.baixar')->where('arquivo', '[A-Za-z0-9._-]+');
        Route::delete('/backup/{arquivo}', [\App\Http\Controllers\Admin\BackupController::class, 'excluir'])->name('backup.excluir')->where('arquivo', '[A-Za-z0-9._-]+');
        Route::get('/empresa', [EmpresaController::class, 'editar'])->name('empresa');
        Route::post('/empresa', [EmpresaController::class, 'salvar']);
        Route::resource('usuarios', UsuarioController::class)->except(['show']);
        Route::get('/cadastros', [CadastroController::class, 'index'])->name('cadastros');
        Route::post('/cadastros/{tipo}', [CadastroController::class, 'store'])->name('cadastros.store');
        Route::delete('/cadastros/{tipo}/{id}', [CadastroController::class, 'destroy'])->name('cadastros.destroy');
        Route::get('/transportes', [CadastroController::class, 'transportes'])->name('transportes');
        Route::post('/transportes/importar', [CadastroController::class, 'importarTransportes'])->name('transportes.importar');
        Route::post('/embarcacoes/{embarcacao}', [CadastroController::class, 'salvarEmbarcacao'])->name('embarcacoes.salvar');
        Route::post('/tipos-passageiro', [CadastroController::class, 'salvarTiposPassageiro'])->name('tipos-passageiro.salvar');
        Route::post('/taxas-embarque', [CadastroController::class, 'salvarTaxasEmbarque'])->name('taxas-embarque.salvar');
        Route::post('/estacoes', [CadastroController::class, 'novaEstacao'])->name('estacoes.store');
        Route::post('/estacoes/{estacao}/renomear', [CadastroController::class, 'renomearEstacao'])->name('estacoes.renomear');
        Route::post('/estacoes/{estacao}/vincular', [CadastroController::class, 'estacaoVincular'])->name('estacoes.vincular');
        Route::post('/estacoes/{estacao}/desvincular', [CadastroController::class, 'estacaoDesvincular'])->name('estacoes.desvincular');
        Route::post('/zerar', [CadastroController::class, 'zerar'])->name('zerar');
        Route::post('/excluir-vendas', [CadastroController::class, 'excluirVendas'])->name('excluir-vendas');
        Route::get('/rotas', [RotaController::class, 'index'])->name('rotas');
        Route::post('/rotas', [RotaController::class, 'store'])->name('rotas.store');
        Route::post('/rotas/reordenar', [RotaController::class, 'reordenar'])->name('rotas.reordenar');
        Route::post('/rotas/importar', [RotaController::class, 'importar'])->name('rotas.importar');
        Route::get('/rotas/modelo-csv', [RotaController::class, 'modeloCsv'])->name('rotas.modelo-csv');
        Route::put('/rotas/{rota}', [RotaController::class, 'update'])->name('rotas.update');
        Route::post('/rotas/{rota}/toggle', [RotaController::class, 'toggle'])->name('rotas.toggle');
        Route::delete('/rotas/{rota}', [RotaController::class, 'excluir'])->name('rotas.excluir');
        Route::post('/rotas/{rota}/duplicar', [RotaController::class, 'duplicar'])->name('rotas.duplicar');
        // Suítes / Camarotes (catálogo + preços por trecho)
        Route::get('/camarotes', [CamaroteController::class, 'index'])->name('camarotes');
        Route::post('/camarotes/{camarote?}', [CamaroteController::class, 'salvar'])->name('camarotes.salvar');
        Route::delete('/camarotes/{camarote}', [CamaroteController::class, 'excluir'])->name('camarotes.excluir');
        Route::post('/camarotes/{camarote}/precos', [CamaroteController::class, 'salvarPrecos'])->name('camarotes.precos');
        // WhatsApp (conexoes oficiais e nao oficiais)
        Route::get('/whatsapp', [WhatsappController::class, 'index'])->name('whatsapp');
        Route::post('/whatsapp-servidor', [WhatsappController::class, 'servidor'])->name('whatsapp.servidor');
        Route::post('/whatsapp/{conexao?}', [WhatsappController::class, 'salvar'])->name('whatsapp.salvar');
        Route::delete('/whatsapp/{conexao}', [WhatsappController::class, 'excluir'])->name('whatsapp.excluir');
        Route::post('/whatsapp/{conexao}/testar', [WhatsappController::class, 'testar'])->name('whatsapp.testar');
        Route::post('/whatsapp/{conexao}/criar', [WhatsappController::class, 'criar'])->name('whatsapp.criar');
        Route::get('/whatsapp/{conexao}/conectar', [WhatsappController::class, 'conectar'])->name('whatsapp.conectar');
        Route::get('/whatsapp/{conexao}/status', [WhatsappController::class, 'status'])->name('whatsapp.status');
        Route::get('/whatsapp/{conexao}/diagnostico', [WhatsappController::class, 'diagnostico'])->name('whatsapp.diagnostico');
        Route::post('/whatsapp/{conexao}/reconfigurar', [WhatsappController::class, 'reconfigurar'])->name('whatsapp.reconfigurar');
        Route::post('/whatsapp/{conexao}/desconectar', [WhatsappController::class, 'desconectar'])->name('whatsapp.desconectar');
        // Pagamentos (APIs: Mercado Pago) — atrelado por módulo
        Route::get('/pagamentos', [PagamentoController::class, 'index'])->name('pagamentos');
        Route::post('/pagamentos/atribuir', [PagamentoController::class, 'atribuir'])->name('pagamentos.atribuir');
        Route::post('/pagamentos/{api?}', [PagamentoController::class, 'salvar'])->name('pagamentos.salvar');
        Route::delete('/pagamentos/{api}', [PagamentoController::class, 'excluir'])->name('pagamentos.excluir');
        Route::post('/pagamentos/{api}/testar', [PagamentoController::class, 'testar'])->name('pagamentos.testar');
        // Provedores de LLM (IA) — multi
        Route::get('/llm', [LlmController::class, 'index'])->name('llm');
        Route::post('/llm/{provedor?}', [LlmController::class, 'salvar'])->name('llm.salvar');
        Route::delete('/llm/{provedor}', [LlmController::class, 'excluir'])->name('llm.excluir');
        Route::post('/llm/{provedor}/testar', [LlmController::class, 'testar'])->name('llm.testar');
        // Relatório de entradas e saídas (cancelamentos, devoluções, transferências, avulsos)
        Route::get('/movimentos', [\App\Http\Controllers\Admin\MovimentoController::class, 'index'])->name('movimentos');
        Route::post('/movimentos/{pagamento}/editar', [\App\Http\Controllers\Admin\MovimentoController::class, 'editar'])->name('movimentos.editar');     // só avulso
        Route::post('/movimentos/{pagamento}/estornar', [\App\Http\Controllers\Admin\MovimentoController::class, 'estornar'])->name('movimentos.estornar'); // soft delete (estornado=true)
        // Agentes IA — multi
        Route::get('/agentes', [AgenteController::class, 'index'])->name('agentes');
        Route::post('/agentes/{agente?}', [AgenteController::class, 'salvar'])->name('agentes.salvar');
        Route::delete('/agentes/{agente}', [AgenteController::class, 'excluir'])->name('agentes.excluir');
        Route::post('/agentes/{agente}/testar', [AgenteController::class, 'testar'])->name('agentes.testar');
        Route::post('/agentes/{agente}/testar-audio', [AgenteController::class, 'testarAudio'])->name('agentes.testar-audio');
        // Demo / chat de teste do agente (sem WhatsApp real, sem cobranca real)
        Route::get('/agentes/{agente}/demo', [AgenteDemoController::class, 'chat'])->name('agentes.demo');
        Route::get('/agentes/{agente}/demo/mensagens', [AgenteDemoController::class, 'mensagens'])->name('agentes.demo.mensagens');
        Route::post('/agentes/{agente}/demo/enviar', [AgenteDemoController::class, 'enviar'])->name('agentes.demo.enviar');
        Route::post('/agentes/{agente}/demo/foto', [AgenteDemoController::class, 'foto'])->name('agentes.demo.foto');
        Route::post('/agentes/{agente}/demo/pagar', [AgenteDemoController::class, 'pagar'])->name('agentes.demo.pagar');
        Route::post('/agentes/{agente}/demo/reiniciar', [AgenteDemoController::class, 'reiniciar'])->name('agentes.demo.reiniciar');
    });

    // ---------------- Marketing / Mídia indoor (TV indoor + Áudio terminal) ----------------
    // Visível a quem tem perm_marketing (admin incluso). TV indoor = signage; Áudio indoor = áudio terminal.
    Route::prefix('marketing')->middleware('perm:marketing')->name('marketing.')->group(function () {
        // Áudio indoor (áudio terminal)
        Route::get('/', [\App\Http\Controllers\MarketingController::class, 'index'])->name('index');
        Route::post('/tts', [\App\Http\Controllers\MarketingController::class, 'ttsSalvar'])->name('tts.salvar');
        Route::post('/tts/testar', [\App\Http\Controllers\MarketingController::class, 'ttsTestar'])->name('tts.testar');
        Route::post('/audio-testar', [\App\Http\Controllers\MarketingController::class, 'audioTestar'])->name('audio.testar'); // ouvir a voz do formulário (antes de salvar) — path distinto pra não cair em /audio/{audio?}
        Route::post('/terminal/{terminal?}', [\App\Http\Controllers\MarketingController::class, 'terminalSalvar'])->name('terminal.salvar');
        Route::delete('/terminal/{terminal}', [\App\Http\Controllers\MarketingController::class, 'terminalExcluir'])->name('terminal.excluir');
        Route::post('/audio/{audio?}', [\App\Http\Controllers\MarketingController::class, 'audioSalvar'])->name('audio.salvar');
        Route::delete('/audio/{audio}', [\App\Http\Controllers\MarketingController::class, 'audioExcluir'])->name('audio.excluir');
        Route::post('/audio/{audio}/tocar', [\App\Http\Controllers\MarketingController::class, 'tocarAgora'])->name('audio.tocar');
        Route::post('/programacao/{programacao?}', [\App\Http\Controllers\MarketingController::class, 'programacaoSalvar'])->name('prog.salvar');
        Route::delete('/programacao/{programacao}', [\App\Http\Controllers\MarketingController::class, 'programacaoExcluir'])->name('prog.excluir');
        // TV indoor (Digital Signage) — movido do Administração pra cá
        Route::get('/signage', [\App\Http\Controllers\Admin\SignageController::class, 'index'])->name('signage');
        Route::post('/signage/tela/{tela?}', [\App\Http\Controllers\Admin\SignageController::class, 'telaSalvar'])->name('signage.tela.salvar');
        Route::delete('/signage/tela/{tela}', [\App\Http\Controllers\Admin\SignageController::class, 'telaExcluir'])->name('signage.tela.excluir');
        Route::post('/signage/tela/{tela}/midia/{midia?}', [\App\Http\Controllers\Admin\SignageController::class, 'midiaSalvar'])->name('signage.midia.salvar');
        Route::delete('/signage/midia/{midia}', [\App\Http\Controllers\Admin\SignageController::class, 'midiaExcluir'])->name('signage.midia.excluir');
        Route::post('/signage/midia/{midia}/ativar', [\App\Http\Controllers\Admin\SignageController::class, 'midiaAtivar'])->name('signage.midia.ativar');
        Route::post('/signage/tela/{tela}/ordenar', [\App\Http\Controllers\Admin\SignageController::class, 'midiaOrdenar'])->name('signage.midia.ordenar'); // arrastar pra reordenar a programação
    });

    // ---------------- Super-admin (GERATEC) ----------------
    // Acertos — acesso por permissao (podeAcerto), nao so admin. Gate feito no AcertoController.
    Route::prefix('admin')->name('admin.')->group(function () {
        Route::get('/acertos', [AcertoController::class, 'index'])->name('acertos');
        Route::post('/acertos/{revendedor}/baixa', [AcertoController::class, 'baixaEmpresa'])->name('acertos.baixa');
        Route::post('/acertos/operador/{operador}/baixa', [AcertoController::class, 'baixaOperador'])->name('acertos.baixa-operador');
        Route::post('/acertos/operadores/baixa-todos', [AcertoController::class, 'baixaOperadoresTodos'])->name('acertos.operadores.baixa-todos');
        Route::post('/acertos/agentes/baixa-todos', [AcertoController::class, 'baixaAgentesTodos'])->name('acertos.agentes.baixa-todos');
        Route::post('/acertos/dono/{embarcacao}/baixa', [AcertoController::class, 'baixaDono'])->name('acertos.baixa-dono');
        Route::get('/acertos/dono/{embarcacao}/relatorio', [AcertoController::class, 'donoRelatorio'])->name('acertos.dono-relatorio');
        Route::post('/acertos/dono/{embarcacao}/desfazer', [AcertoController::class, 'desfazerDono'])->name('acertos.desfazer-dono');
    });

    Route::prefix('super')->middleware('perm:super')->name('super.')->group(function () {
        if (config('fbre.single')) { return; }
        Route::get('/empresas', [EmpresaController::class, 'index'])->name('empresas');
        Route::post('/empresas', [EmpresaController::class, 'store'])->name('empresas.store');
        Route::post('/empresas/{empresa}/toggle', [EmpresaController::class, 'toggle'])->name('empresas.toggle');
        Route::post('/empresas/{empresa}/dominio', [EmpresaController::class, 'dominio'])->name('empresas.dominio');
        Route::post('/empresas/{empresa}/editar', [EmpresaController::class, 'editarSuper'])->name('empresas.editar');
        Route::post('/empresas/{empresa}/excluir', [EmpresaController::class, 'excluir'])->name('empresas.excluir');
        Route::post('/empresas/{empresa}/entrar', [EmpresaController::class, 'entrar'])->name('empresas.entrar');
        Route::post('/empresas/{empresa}/usuarios', [EmpresaController::class, 'entrarUsuarios'])->name('empresas.usuarios');
        Route::post('/empresas/sair', [EmpresaController::class, 'sair'])->name('empresas.sair');
    });
});

// Tela de login personalizada por empresa: fbre.com.br/{slug}  (fica por último para não engolir outras rotas)
Route::get('/{slug}', [AuthController::class, 'formEmpresa'])->where('slug', '[a-z0-9-]+')->middleware('guest')->name('login.empresa');
