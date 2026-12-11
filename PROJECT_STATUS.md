# 📘 FBRE — Status do Projeto e Fases do Trabalho

> Documento vivo. **Toda tarefa concluída por um agente (Claude ou outro LLM) deve ser registrada aqui**,
> na seção [Fases do trabalho](#-fases-do-trabalho), com a lista de arquivos alterados.
> Regras de código ficam no [`CLAUDE.md`](CLAUDE.md); o documento-mestre de negócio é o [`README.md`](README.md).

| Item | Valor |
|---|---|
| Repositório | https://github.com/hemerson321/fbre (branch `main`) |
| Dono | GERATEC Soluções |
| Versão atual do app | `v2026.11.29.787` (`app/Support/Versao.php`) |
| Última análise | 11/12/2026 |

---

## 1. Visão geral

**FBRE** é um sistema SaaS (multiempresa) da GERATEC para **transportadoras fluviais** da Amazônia.
Começou como módulo de **Encomendas + Caixa** e hoje cobre também:

- 📦 **Encomendas** — cadastro, volumes, comprovante e etiqueta térmica, baixa de pagamento e entrega
- 🎫 **Passagens** — venda, mapa de poltronas, camarotes, check-in por QR, manifesto e listas (federal, por trecho, por poltrona)
- 🚚 **Fretes** — com itens e nota fiscal
- 🛳️ **Viagens / Rotas** — calendário de paradas; a viagem é criada automaticamente
- 💰 **Caixa, Financeiro, Prestação de contas, Acertos**
- 💳 **PIX / Mercado Pago** — cobrança e webhook de confirmação
- 💬 **Atendimento via WhatsApp** — bot com IA (`AgenteBot`, `LLM`), CRM, orçamentos em PDF
- 📺 **Marketing / Signage** — players de áudio e telas
- 📥 **Importação** — manifesto em PDF do sistema antigo; backup/importação por empresa

---

## 2. Stack identificada

| Camada | Tecnologia |
|---|---|
| Backend | **Laravel 13** · **PHP 8.3** |
| Banco | **MariaDB/MySQL** (sessão, cache e fila também no banco) |
| Frontend | Blade + **Tailwind (CDN)** + **Alpine.js**, PWA com service worker (`public/sw.js`) |
| PDF | **dompdf 3.1** (`dompdf/dompdf`) + **chillerlan/php-qrcode** para QR |
| Impressão térmica | Página 80 mm via navegador (`window.print()`) **e** FBRE Print Agent (Python/Windows, ESC/POS) |
| Container | `Dockerfile` (php-fpm-alpine + nginx + supervisor) |
| Deploy | Push na `main` → GitHub Action `deploy.yml` chama o webhook do EasyPanel |
| CI extra | `build-agent.yml` gera o instalador `.exe` do agente de impressão (Releases `agente-latest`) |
| Testes | PHPUnit (só os testes de exemplo do Laravel) |

> ⚠️ O usuário informou que o sistema roda numa **instância EC2 (AWS, sa-east-1)**; o `README.md` fala em
> **EasyPanel**. Provavelmente o EasyPanel está instalado nessa EC2 — confirmar.

---

## 3. Estrutura de pastas principal

```
app/
  Http/Controllers/        32 controllers (Encomenda, Passagem, Frete, Caixa, Impressao, Atendimento…)
  Http/Controllers/Admin/  15 controllers de administração
  Http/Controllers/Api/    PrintAgentController (API do agente de impressão)
  Models/                  55 models — todos com a trait PertenceEmpresa (escopo por empresa_id)
  Services/                regras de negócio: PdfComprovante, PdfOrcamento, PassagemService, WhatsApp, MercadoPago…
  Support/                 Tenant, Versao, Recibo, ManifestoCaixa, Modulos…
config/                    inclui config/fbre.php (modo empresa única: FBRE_SINGLE / FBRE_EMPRESA)
database/migrations/       137 migrations
resources/views/           telas Blade por módulo
  impressao/               impressos 80 mm de encomenda (comprovante, etiqueta, protocolo, listagem, pix)
  pdf/                     templates renderizados pelo dompdf (passagem, orcamento)
  passagens/               telas + impressos de passagem (comprovante, etiqueta, manifesto, listas)
routes/web.php             ~450 linhas de rotas web
routes/api.php             /api/print/* (agente de impressão)
print-agent/               agente de impressão Windows (Python + Inno Setup)
docker/                    nginx.conf, php.ini, supervisord.conf, entrypoint.sh
*.py, *.patch (na raiz)    scripts/patches avulsos usados em edições antigas (não fazem parte do app)
```

---

## 4. Mapa de PDF e impressão

| O quê | Onde | Como |
|---|---|---|
| Bilhete da passagem em PDF (WhatsApp) | `app/Services/PdfComprovante.php` + `resources/views/pdf/passagem.blade.php` | dompdf, papel 80 mm, altura testada de 240→460 mm até caber 1 bilhete por página |
| Orçamento em PDF (WhatsApp) | `app/Services/PdfOrcamento.php` + `resources/views/pdf/orcamento.blade.php` | dompdf |
| Quem chama os PDFs | `ConfirmaPagamento.php`, `AgenteBot.php`, `AtendimentoController.php` | — |
| Comprovante/etiqueta de encomenda | `ImpressaoController` + `resources/views/impressao/*` (base em `_base.blade.php`) | navegador, `@page 80mm auto` + `window.print()` |
| Comprovante/etiqueta/manifesto de passagem | `resources/views/passagens/{comprovante,etiqueta,manifesto,lista_*}.blade.php` | navegador |
| Relatórios imprimíveis | `relatorio/prestacao`, `caixa/*`, `acertos/dono-pdf`, `admin/movimentos` | navegador |
| Impressão direta (sem diálogo) | `POST /imprimir/direto/{encomenda}/{tipo}` → fila `FilaImpressao` → `/api/print/next` → `print-agent/` | ESC/POS |
| Importar manifesto PDF antigo | `ImportacaoController` (`/ferramentas/importar-pdf`) | leitura de PDF |

---

## 5. Estado atual da análise (11/12/2026)

- ✅ Código lido a partir do GitHub (repositório público).
- ✅ Stack, estrutura e fluxo de PDF/impressão mapeados (seções acima).
- ℹ️ Sem acesso ao servidor (EC2/EasyPanel), ao banco ou aos logs de produção — as mudanças são feitas
  no código e entram no ar pelo deploy automático da `main`.
- ⚠️ Pontos de atenção encontrados:
  1. O webhook de deploy do EasyPanel estava **escrito no `.github/workflows/deploy.yml`** num repositório público.
     ✅ Corrigido na fase 1: agora o workflow usa só o secret `EASYPANEL_DEPLOY_URL`.
     ⚠️ O link antigo continua no histórico do Git: **gere um novo token de deploy no EasyPanel** e salve no secret.
  2. `.env.example` traz `SEED_ADMIN_PASSWORD=mudar123` — garantir que produção usa outra senha.
  3. Raiz do repo tem muitos `*.py` e `*.patch` soltos de edições antigas; podem ir para uma pasta `_legado/`.
  4. Não há testes automatizados reais — mudanças são validadas manualmente após o deploy.

---

## 6. Como trabalhar neste repositório (para agentes)

1. Leia `CLAUDE.md` (regras) e `README.md` (negócio).
2. Crie uma branch, faça a mudança e abra um PR para a `main`. **Merge na `main` = deploy em produção.**
3. Suba a versão em `app/Support/Versao.php` (`ATUAL`) — ela também versiona o service worker do PWA.
4. Registre a tarefa na tabela abaixo, com os arquivos alterados.

---

## 🧭 Fases do trabalho

| # | Data | Fase / tarefa | Status | Arquivos alterados | PR |
|---|---|---|---|---|---|
| 1 | 11/12/2026 | Análise inicial, criação deste documento e proteção do webhook de deploy | ✅ Concluído | `PROJECT_STATUS.md` (novo), `CLAUDE.md` (link para este documento), `.github/workflows/deploy.yml` (webhook só via secret) | PR #3 |
| 2 | — | *(próxima tarefa — ex.: ajustar impressão do PDF)* | ⏳ Aguardando pedido | — | — |
