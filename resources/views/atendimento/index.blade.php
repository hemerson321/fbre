@extends('layouts.app')
@section('titulo','Atendimento')
@section('conteudo')
@php
  $sel = $conversa;
  $respostas = $respostas ?? collect();
  $grupos = $respostas->groupBy(fn($r) => trim((string) $r->categoria) ?: 'Geral');
  $cats = $grupos->keys()->sort()->values();
@endphp

<style>
  .atd{--atd-h:calc(100vh - 10rem)}
  /* atendimento ocupa quase 100% da largura (2px de cada lado), sem mexer nas outras telas */
  main:has(.atd){max-width:none!important;padding-left:2px!important;padding-right:2px!important}
  @media(max-width:1023px){.atd{--atd-h:calc(100vh - 7.75rem)}}
  .atd-wall{background-color:#eae6df;background-image:radial-gradient(circle at 20% 15%,rgba(255,255,255,.55) 0,transparent 40%),radial-gradient(circle at 80% 70%,rgba(255,255,255,.4) 0,transparent 45%),url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='52' height='52' viewBox='0 0 52 52'%3E%3Cpath fill='%23d6cfc4' fill-opacity='.35' d='M26 6c2 0 3 1 3 3s-1 3-3 3-3-1-3-3 1-3 3-3zM10 24c2 0 3 1 3 3s-1 3-3 3-3-1-3-3 1-3 3-3zm32 0c2 0 3 1 3 3s-1 3-3 3-3-1-3-3 1-3 3-3zM26 42c2 0 3 1 3 3s-1 3-3 3-3-1-3-3 1-3 3-3z'/%3E%3C/svg%3E")}
  .atd-scroll::-webkit-scrollbar{width:7px;height:7px}
  .atd-scroll::-webkit-scrollbar-thumb{background:rgba(100,116,139,.35);border-radius:9px}
  .atd-scroll::-webkit-scrollbar-track{background:transparent}
  .atd-bub{box-shadow:0 1px 1px rgba(0,0,0,.08)}
  .atd-tab{transition:all .15s}
  .atd-tab[data-on="1"]{color:#fff}
  .atd-cat{transition:all .12s;cursor:pointer}
  .atd-card{transition:transform .1s, box-shadow .1s}
  .atd-card:hover{transform:translateY(-1px);box-shadow:0 6px 18px -8px rgba(2,6,23,.25)}
  .atd-drop.drag{border-color:var(--cor1);background:color-mix(in srgb,var(--cor1) 8%,white)}
  [x-cloak]{display:none!important}
  /* venda embutida: força empilhar em 1 coluna no painel estreito (os lg: reagem à largura da tela, não do painel) */
  .venda-inline{overflow-x:hidden}
  .venda-inline *{min-width:0}
  .venda-inline .lg\:grid-cols-12{grid-template-columns:minmax(0,1fr)!important}
  .venda-inline .lg\:col-span-3,.venda-inline .lg\:col-span-6{grid-column:auto!important}
  .venda-inline img,.venda-inline table{max-width:100%}
</style>
@include('passagens._form_venda_estilos')

<div class="atd h-[var(--atd-h)] flex gap-3">

  {{-- ================= INBOX (esquerda) ================= --}}
  <aside class="w-full lg:w-[320px] shrink-0 flex flex-col min-h-0 {{ $sel ? 'hidden lg:flex' : 'flex' }}">
    <div class="flex items-center justify-between mb-2">
      <h1 class="text-lg font-extrabold flex items-center gap-2">💬 Atendimento</h1>
      <div class="flex items-center gap-1.5">
        @if($aguardando)<span class="chip bg-amber-100 text-amber-700 text-xs font-bold">{{ $aguardando }} aguard.</span>@endif
        <span id="badgePrecisa" class="chip bg-rose-100 text-rose-700 text-xs font-bold" style="{{ ($precisaHumano ?? 0) ? '' : 'display:none' }}">🔔 {{ $precisaHumano ?? 0 }}</span>
      </div>
    </div>
    @php $telasAtd = \App\Models\AtendTela::doUsuario(auth()->user()); $telaAtual = \App\Models\AtendTela::atualId(auth()->user()); $admTelas = auth()->user()->isAdmin() || auth()->user()->isSuper(); @endphp
    @if(count($telasAtd) > 1 || $admTelas)
    <div class="flex items-center gap-1 mb-2 text-xs overflow-x-auto pb-0.5">
      @if(count($telasAtd) > 1)
        @foreach($telasAtd as $tid => $tnome)
          <a href="{{ route('atendimento.index', ['tela' => $tid]) }}" class="shrink-0 px-2.5 py-1 rounded-lg font-bold border {{ $telaAtual === $tid ? 'text-white border-transparent' : 'bg-white text-slate-600 border-slate-200' }}" @if($telaAtual === $tid) style="background:var(--cor1)" @endif>🖥️ {{ $tnome }}</a>
        @endforeach
      @endif
      @if($admTelas)<a href="{{ route('atendimento.telas') }}" class="shrink-0 px-2 py-1 rounded-lg font-bold border border-dashed border-slate-300 text-slate-500 hover:bg-slate-50" title="Criar e configurar telas de atendimento">⚙️ Telas</a>@endif
    </div>
    @endif
    <div class="flex gap-1.5 mb-2 text-xs">
      <a href="{{ route('atendimento.kanban') }}" class="flex-1 text-center rounded-lg border border-slate-200 bg-white px-2 py-1.5 font-bold text-slate-700 hover:bg-slate-50">📋 CRM</a>
      <a href="{{ route('atendimento.ferramentas') }}" class="flex-1 text-center rounded-lg border border-slate-200 bg-white px-2 py-1.5 font-bold text-slate-700 hover:bg-slate-50">🧰 Respostas · Etiquetas</a>
      @if(auth()->user()->podeCustoIa())<a href="{{ route('atendimento.custos') }}" title="Custo da IA por conversa" class="text-center rounded-lg border border-slate-200 bg-white px-2 py-1.5 font-bold text-slate-700 hover:bg-slate-50">🧮 Custo IA</a>@endif
    </div>
    <div class="flex gap-1 mb-2 text-xs">
      @foreach(['ativas'=>'Ativas','aguardando'=>'Aguardando','humano'=>'Comigo','fechadas'=>'Fechadas'] as $k=>$l)
        <a href="{{ route('atendimento.index',['status'=>$k]) }}" class="px-2.5 py-1 rounded-full font-semibold {{ $filtro===$k ? 'bg-slate-800 text-white' : 'bg-slate-100 text-slate-600' }}">{{ $l }}</a>
      @endforeach
    </div>
    @if(auth()->user()->isAdmin())
    <button type="button" onclick="atdApagarTodasConversas()" class="mb-2 text-[11px] text-rose-500 hover:text-rose-700 underline self-start">🗑️ apagar todas as conversas</button>
    @endif
    <div id="alertaAtend" class="mb-2 rounded-xl border border-rose-300 bg-rose-50 p-2" style="{{ ($precisaHumano ?? 0) ? '' : 'display:none' }}">
      <div class="text-xs font-bold text-rose-700 mb-1">🔔 <span data-n>{{ $precisaHumano ?? 0 }}</span> cliente(s) esperando atendente</div>
      <div data-lista class="space-y-0.5"></div>
    </div>
    <input id="buscaConv" type="search" autocomplete="off" class="input !min-h-[38px] py-1.5 text-sm mb-2" placeholder="🔎 Pesquisar conversa (nome ou número)">
    <div id="listaConversas" class="card flex-1 overflow-y-auto atd-scroll divide-y">
      @include('atendimento._lista', ['conversas' => $conversas, 'sel' => $sel])
    </div>
  </aside>

  {{-- ================= CONVERSA (centro) + PAINEL (direita) ================= --}}
  @if($sel)
  <div x-data="atd({{ $sel->id }}, {{ optional($sel->mensagens->last())->id ?? 0 }}, @js($vendaResumo))"
       class="flex-1 min-w-0 flex gap-3 {{ $sel ? 'flex' : 'hidden lg:flex' }}">

    {{-- ---------- CENTRO ---------- --}}
    <section class="flex-1 min-w-0 flex flex-col card overflow-hidden">
      {{-- header --}}
      @php $etqSel = array_map('intval', (array) $sel->etiquetas); @endphp
      <header class="flex items-center gap-3 px-3 py-2.5 border-b" style="background:linear-gradient(90deg,color-mix(in srgb,var(--cor1) 10%,white),#fff)">
        <a href="{{ route('atendimento.index') }}" class="lg:hidden text-slate-500 text-xl leading-none">←</a>
        <div class="w-10 h-10 rounded-full flex items-center justify-center font-extrabold text-white shrink-0" style="background:linear-gradient(135deg,var(--cor1),var(--cor2))">{{ mb_strtoupper(mb_substr($sel->nomeExibicao(),0,1)) }}</div>
        <div class="min-w-0 flex-1">
          <div class="font-extrabold truncate leading-tight">{{ $sel->nomeExibicao() }}</div>
          <div class="text-xs text-slate-500 truncate">{{ $sel->cliente_telefone }} · <span class="font-semibold text-{{ $sel->cor() }}-600">{{ $sel->statusLabel() }}</span>{{ $sel->atendente ? ' · '.$sel->atendente->name : '' }}</div>
        </div>
        <button type="button" @click="painel=!painel" class="lg:hidden btn btn-ghost btn-sm shrink-0" title="Ferramentas">🧰</button>
        @if($sel->status!=='humano')
        <form method="post" action="{{ route('atendimento.assumir',$sel) }}" class="shrink-0">@csrf<button class="btn btn-primary btn-sm">Assumir</button></form>
        @endif
        <form method="post" action="{{ route('atendimento.reiniciar',$sel) }}" onsubmit="return confirm('Reiniciar a sessão? O agente atende como novo.')" class="shrink-0">@csrf<button class="btn btn-ghost btn-sm" title="Agente esquece o histórico">🔄</button></form>
        <button type="button" @click="delConversa()" class="btn btn-ghost btn-sm shrink-0" title="Apagar esta conversa">🗑️</button>
        <form method="post" action="{{ route('atendimento.fechar',$sel) }}" onsubmit="return confirm('Finalizar o pedido? A conversa é encerrada.')" class="shrink-0">@csrf<button class="btn btn-primary btn-sm" style="background:var(--cor2)">✅ Finalizar</button></form>
      </header>

      {{-- venda ao vivo (faixa fina) --}}
      <div x-show="venda && (venda.origem || venda.destino || (venda.poltronas&&venda.poltronas.length))" x-cloak class="px-3 py-1.5 border-b bg-cyan-50/80 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-slate-700">
        <span class="text-[11px] font-bold text-cyan-800">🧾 Venda:</span>
        <span x-show="venda&&(venda.origem||venda.destino)" class="font-semibold" x-text="(venda.origem||'?')+' → '+(venda.destino||'?')"></span>
        <span x-show="venda&&venda.data">📅 <span x-text="venda.data"></span></span>
        <span x-show="venda&&venda.passageiros">👤 <span x-text="venda.passageiros+'x'"></span></span>
        <span x-show="venda&&venda.pref">🪑 <span x-text="venda.pref"></span></span>
        <span x-show="venda&&venda.poltronas&&venda.poltronas.length" class="font-bold text-cyan-700">💺 <span x-text="(venda.poltronas||[]).join(', ')"></span></span>
        <button type="button" @click="tab='vender'; painel=true; focarPassageiro()" class="ml-auto text-cyan-700 font-bold underline">abrir venda →</button>
      </div>

      {{-- mensagens --}}
      <div id="msgs" x-ref="msgs" class="flex-1 overflow-y-auto atd-scroll px-3 py-4 space-y-1.5 atd-wall">
        @foreach($sel->mensagens as $m)
          @php $mt = (array) ($m->meta ?? []); $arq = ! empty($mt['arquivo']) ? asset($mt['arquivo']) : null; $mm = (string) ($mt['mime'] ?? ''); @endphp
          <div class="flex {{ $m->direcao==='entrada' ? 'justify-start' : 'justify-end' }}">
            <div class="atd-bub max-w-[78%] rounded-2xl px-3 py-2 text-sm {{ $m->direcao==='entrada' ? 'bg-white' : ($m->origem==='ia' ? 'bg-cyan-600 text-white' : 'text-white') }}" @if($m->direcao!=='entrada' && $m->origem!=='ia') style="background:#128c4a" @endif>
              @if($m->direcao!=='entrada')<div class="text-[10px] opacity-80 font-semibold mb-0.5">{{ $m->origem==='ia' ? '🤖 Agente' : ($m->autor?->name ?? 'Atendente') }}</div>@endif
              @if($arq)
                @if(str_starts_with($mm, 'image/'))
                  <a href="{{ $arq }}" target="_blank"><img src="{{ $arq }}" class="rounded-lg max-h-56 mb-1" loading="lazy" alt=""></a>
                @elseif(str_starts_with($mm, 'video/'))
                  <video src="{{ $arq }}" controls preload="metadata" class="rounded-lg max-h-56 mb-1"></video>
                @elseif(str_starts_with($mm, 'audio/'))
                  <audio src="{{ $arq }}" controls class="mb-1 max-w-full"></audio>
                @else
                  <a href="{{ $arq }}" target="_blank" class="underline font-semibold block mb-1">📎 {{ $mt['nome'] ?? 'arquivo' }}</a>
                @endif
              @endif
              @if(! empty($mt['erro']))<div class="text-[10px] font-bold bg-white/90 text-rose-700 rounded px-1 mb-1">⚠ não enviou: {{ $mt['erro'] }}</div>@endif
              <div class="whitespace-pre-wrap break-words">{{ $m->texto }}</div>
              <div class="text-[10px] opacity-60 text-right mt-0.5">{{ $m->created_at?->format('H:i') }}</div>
            </div>
          </div>
        @endforeach
      </div>

      {{-- composer --}}
      <div class="border-t bg-white p-2.5">
        <div x-show="arqNome" x-cloak class="flex items-center gap-2 mb-1.5 text-xs bg-slate-100 rounded-lg px-2 py-1">
          <span class="truncate flex-1">📎 <span x-text="arqNome"></span> <span class="text-slate-400">— o texto vai como legenda</span></span>
          <button type="button" @click="limparArq()" class="text-rose-600 font-bold">✕</button>
        </div>
        <form @submit.prevent="enviar()" class="flex items-end gap-1.5">
          <div class="flex items-center">
            <label class="btn btn-ghost btn-sm cursor-pointer !px-2" title="Foto"><span>📷</span><input type="file" x-ref="img" accept="image/*" class="hidden" @change="pegarArq($event)"></label>
            <label class="btn btn-ghost btn-sm cursor-pointer !px-2" title="Vídeo"><span>🎥</span><input type="file" x-ref="vid" accept="video/*" class="hidden" @change="pegarArq($event)"></label>
            <label class="btn btn-ghost btn-sm cursor-pointer !px-2" title="Arquivo"><span>📎</span><input type="file" x-ref="doc" class="hidden" @change="pegarArq($event)"></label>
            <button type="button" class="btn btn-ghost btn-sm !px-2" title="Respostas rápidas" @click="tab='rapidas'; painel=true">⚡</button>
            <button type="button" class="btn btn-ghost btn-sm !px-2" title="Mandar link de cadastro (autoatendimento)" @click="gerarLink()">🔗</button>
          </div>
          <textarea x-ref="txt" x-model="texto" rows="1" @keydown.enter.exact.prevent="enviar()" @input="autoGrow()" class="input flex-1 !min-h-[42px] max-h-32 resize-none py-2.5" placeholder="Escreva uma mensagem…  (Enter envia)"></textarea>
          <button type="submit" :disabled="sending" class="btn btn-primary shrink-0 !px-4"><span x-show="!sending">Enviar</span><span x-show="sending" x-cloak>…</span></button>
        </form>
      </div>
    </section>

    {{-- ---------- PAINEL DIREITO (abas) ---------- --}}
    <aside class="w-[470px] shrink-0 flex-col card overflow-hidden hidden lg:flex"
           :class="painel ? '!flex fixed lg:static inset-0 z-40 lg:z-auto w-full lg:w-[470px] rounded-none lg:rounded-2xl' : ''">
      {{-- abas --}}
      <div class="flex items-center gap-1 p-1.5 border-b bg-slate-50">
        <button type="button" class="atd-tab flex-1 rounded-lg px-2 py-2 text-sm font-bold text-slate-600" :data-on="tab==='rapidas'?1:0" :style="tab==='rapidas' ? 'background:var(--cor1)' : ''" @click="tab='rapidas'">⚡ Rápidas</button>
        <button type="button" class="atd-tab flex-1 rounded-lg px-2 py-2 text-sm font-bold text-slate-600" :data-on="(tab==='cliente'||tab==='vender')?1:0" :style="(tab==='cliente'||tab==='vender') ? 'background:#334155' : ''" @click="tab='cliente'">📋 Vendas</button>
        <button type="button" @click="painel=false" class="lg:hidden btn btn-ghost btn-sm">✕</button>
      </div>

      {{-- ===== ABA RÁPIDAS ===== --}}
      <div x-show="tab==='rapidas'" class="flex-1 min-h-0 flex flex-col">
        {{-- busca + mídia, numa linha só (compacto) --}}
        <div class="flex items-center gap-1.5 px-2 pt-2 pb-1.5">
          <input x-model="busca" class="input flex-1 !min-h-[36px] py-1.5 text-sm" placeholder="🔎 Buscar resposta…">
          <label class="shrink-0 w-9 h-9 flex items-center justify-center rounded-lg border border-slate-200 bg-white cursor-pointer hover:bg-slate-50 text-lg" title="Enviar imagem ou vídeo">📷<input type="file" accept="image/*,video/*" class="hidden" @change="pegarArqEnviar($event)"></label>
        </div>
        {{-- categorias em SANFONA (uma embaixo da outra): clica na categoria e abre as respostas dela. Buscando, abre tudo que casar. --}}
        <div class="flex-1 overflow-y-auto atd-scroll px-1.5 pb-2 space-y-1">
          @forelse($cats as $cat)
            @php
              $lista = $grupos[$cat];
              $catBus = \Illuminate\Support\Str::lower($cat.' '.$lista->map(fn ($r) => $r->titulo.' '.(((array) $r->passos)[0]['texto'] ?? ''))->implode(' '));
            @endphp
            <div x-show="busca==='' || @js($catBus).includes(busca.toLowerCase())">
              <button type="button" @click="catSel = (catSel===@js($cat) ? '' : @js($cat))"
                      class="w-full flex items-center justify-between gap-2 rounded-lg px-2.5 py-2 text-left text-[12.5px] font-bold border transition"
                      :class="catSel===@js($cat) ? 'bg-slate-800 text-white border-slate-800' : 'bg-slate-100 text-slate-700 border-slate-200 hover:bg-slate-200'">
                <span class="min-w-0 truncate">📁 {{ $cat }}</span>
                <span class="shrink-0 flex items-center gap-1.5"><span class="rounded-full px-1.5 text-[10px]" :class="catSel===@js($cat) ? 'bg-white/20' : 'bg-white text-slate-500'">{{ $lista->count() }}</span><span x-text="(catSel===@js($cat) || busca!=='') ? '▾' : '▸'"></span></span>
              </button>
              <div x-show="catSel===@js($cat) || busca!==''" x-cloak class="pl-1.5 pt-1 border-l-2 border-slate-200 ml-2 mt-1">
                @foreach($lista as $rz)
                  @php
                    $rp = (array) $rz->passos;
                    $prev = \Illuminate\Support\Str::limit((string) ($rp[0]['texto'] ?? ''), 70) ?: ('📎 '.($rp[0]['nome'] ?? 'arquivo'));
                    $temMidia = !empty($rp[0]['arquivo']);
                    $busStr = \Illuminate\Support\Str::lower($rz->titulo.' '.$cat.' '.($rp[0]['texto'] ?? ''));
                  @endphp
                  <button type="button" @click="enviarResposta({{ $rz->id }}, $el)"
                       x-show="busca==='' || @js($busStr).includes(busca.toLowerCase())"
                       class="atd-row group w-full text-left flex items-center gap-2 rounded-lg px-2 py-1.5 border border-transparent hover:bg-emerald-50 hover:border-emerald-200 transition">
                    <span class="shrink-0 text-base leading-none">{{ count($rp) > 1 ? '🔀' : '⚡' }}</span>
                    <span class="min-w-0 flex-1">
                      <span class="block font-semibold text-[13px] truncate leading-tight">{{ $rz->titulo }}@if($temMidia)<span class="text-sky-500 ml-1 text-[11px]">📎</span>@endif @if(count($rp) > 1)<span class="text-violet-500 text-[10px] ml-1 font-bold">{{ count($rp) }}×</span>@endif</span>
                      <span class="block text-[11px] text-slate-400 truncate leading-tight">{{ $prev }}</span>
                    </span>
                    <span class="shrink-0 text-emerald-500 opacity-0 group-hover:opacity-100 transition font-bold">➤</span>
                  </button>
                @endforeach
              </div>
            </div>
          @empty
            <div class="p-5 text-center text-sm text-slate-500">Nenhuma resposta ainda.<br><a href="{{ route('atendimento.ferramentas') }}" class="underline font-semibold">Criar respostas e funis</a></div>
          @endforelse
        </div>
        <a href="{{ route('atendimento.ferramentas') }}" class="block text-center text-[11px] text-slate-400 underline py-1.5 border-t shrink-0">＋ gerenciar respostas e categorias</a>
      </div>

      {{-- ===== ABA VENDER ===== --}}
      <div x-show="tab==='vender'" x-cloak class="flex-1 min-h-0 flex flex-col">
        <div class="flex items-center justify-between px-3 py-2 border-b bg-slate-50">
          <div class="text-sm font-bold flex items-center gap-2"><button type="button" @click="tab='cliente'" class="text-slate-500 hover:text-slate-800 font-bold" title="Voltar pra lista de vendas">←</button> 🎫 Vender para {{ $sel->nomeExibicao() }}</div>
          <a :href="vendaUrl()" target="_blank" class="text-xs text-slate-500 underline">tela cheia ↗</a>
        </div>
        <div class="flex-1 min-h-0 overflow-y-auto atd-scroll p-2 bg-slate-50">
          @if($vendaInlineOk ?? false)
            <div class="venda-inline">@include('passagens._form_venda')</div>
          @else
            <div class="p-6 text-center text-sm text-slate-400">Não consegui carregar a venda aqui. Use <b>tela cheia ↗</b>.</div>
          @endif
        </div>
      </div>

      {{-- ===== ABA CLIENTE ===== --}}
      <div x-show="tab==='cliente'" x-cloak class="flex-1 min-h-0 overflow-y-auto atd-scroll p-3 space-y-3">
        <input type="search" x-model="buscaVenda" @input.debounce.350ms="buscarVendas()" autocomplete="off" class="input !min-h-[38px] py-1.5 text-sm" placeholder="🔎 Pesquisar venda (nome, passageiro, nº ou telefone)">
        {{-- resultado da pesquisa (todas as vendas) --}}
        <div x-show="buscaVenda.trim().length >= 2" x-cloak>
          <div class="label mb-1">Resultado da pesquisa <span x-show="buscandoVenda" class="text-slate-400 font-normal">· buscando…</span></div>
          <template x-for="v in vendasAchadas" :key="v.id">
            <a :href="v.editar" target="_blank" class="block rounded-xl border px-3 py-2 mb-1.5 hover:shadow" :class="v.cancelada ? 'bg-slate-100 border-slate-200' : (v.pago ? 'bg-emerald-50 border-emerald-200' : 'bg-amber-50 border-amber-200')" title="Abrir a venda pra conferir/atualizar (trocar lancha, data…)">
              <div class="flex items-center justify-between gap-2"><span class="font-bold text-[13px]" x-text="'nº '+v.numero"></span><span class="text-[11px] text-slate-500" x-text="v.status"></span></div>
              <div class="text-[12px] text-slate-600 mt-0.5" x-text="v.trecho+(v.data?(' · '+v.data):'')+' · R$ '+v.total"></div>
              <div class="text-[12px] text-slate-700 mt-0.5" x-show="v.passageiros.length" x-text="'👤 '+v.passageiros.join(', ')"></div>
            </a>
          </template>
          <div x-show="!buscandoVenda && !vendasAchadas.length" class="text-[12px] text-slate-400 px-1">Nenhuma venda encontrada.</div>
        </div>
        <div x-show="buscaVenda.trim().length < 2" class="space-y-3">
        {{-- venda do link esperando o operador finalizar --}}
        @if(($histLinks ?? collect())->contains(fn ($a) => in_array($a->status, ['aguardando','cadastro']) && ! empty($a->dados['passageiros'] ?? [])))
        <button type="button" @click="tab='vender'; focarPassageiro()" class="w-full rounded-xl border-2 border-emerald-400 bg-emerald-50 px-3 py-2.5 text-left">
          <div class="font-bold text-[13px] text-emerald-800">🧾 Venda do link pra finalizar</div>
          <div class="text-[12px] text-emerald-700">O cliente já preencheu o cadastro. Toque pra abrir a venda preenchida →</div>
        </button>
        @endif
        {{-- histórico do cliente: vendas + links (mais recente primeiro) --}}
        <div>
          <div class="flex items-center justify-between mb-1">
            <div class="label !mb-0">🎫 Vendas deste cliente ({{ ($histVendas ?? collect())->count() }})</div>
            @if(auth()->user()->isAdmin() && ($histVendas ?? collect())->isNotEmpty())<button type="button" @click="delVendasTodas()" class="text-[11px] text-rose-500 hover:text-rose-700 underline">🗑️ apagar todas</button>@endif
          </div>
          @forelse(($histVendas ?? collect()) as $v)
          @php $vcls = $v->cancelada ? 'bg-slate-100 border-slate-200' : (($v->status_pagamento ?? '')==='pago' ? 'bg-emerald-50 border-emerald-200' : 'bg-amber-50 border-amber-200'); @endphp
          <div class="rounded-xl border px-3 py-2 mb-1.5 {{ $vcls }}">
            <a href="{{ route('passagens.editar',$v) }}" target="_blank" class="block" title="Abrir a venda pra conferir/atualizar (trocar lancha, data…)">
            <div class="flex items-center justify-between gap-2">
              <span class="font-bold text-[13px]">nº {{ $v->numeroFormatado() }}</span>
              <span class="text-[11px] text-slate-500">{{ $v->statusTexto() }}</span>
            </div>
            <div class="text-[12px] text-slate-600 mt-0.5">{{ $v->origem }} → {{ $v->destino }}@if($v->data_viagem) · {{ $v->data_viagem->format('d/m/Y') }}@endif · R$ {{ number_format((float)$v->total,2,',','.') }}</div>
            @php $nomesPax = $v->passageiros->map(fn ($p) => trim(($p->nome ?? '').($p->poltrona ? ' ('.$p->poltrona.')' : '')))->filter()->implode(', '); @endphp
            @if($nomesPax !== '')<div class="text-[12px] text-slate-700 mt-0.5">👤 {{ $nomesPax }}</div>@endif
            </a>
            <div class="flex gap-2 mt-1.5">
              @unless($v->cancelada)<a href="{{ route('passagens.editar',$v) }}" target="_blank" class="btn btn-primary btn-sm">✏️ Atualizar dados</a>@endunless
              <a href="{{ route('passagens.comprovante',$v) }}" target="_blank" class="btn btn-ghost btn-sm">Ver comprovante</a>
              <button type="button" @click="delVenda('{{ route('atendimento.venda.destroy',[$sel,$v]) }}')" class="btn btn-ghost btn-sm !text-rose-500" title="Apagar esta venda">🗑️</button>
            </div>
          </div>
          @empty
          <div class="text-[12px] text-slate-400 px-1 pb-1">Nenhuma venda ainda para este número.</div>
          @endforelse
        </div>
        <div>
          <div class="flex items-center justify-between mb-1">
            <div class="label !mb-0">🔗 Links / pré-cadastros ({{ ($histLinks ?? collect())->count() }})</div>
            @if(auth()->user()->isAdmin() && ($histLinks ?? collect())->isNotEmpty())<button type="button" @click="delLinksTodos()" class="text-[11px] text-rose-500 hover:text-rose-700 underline">🗑️ apagar todos</button>@endif
          </div>
          @forelse(($histLinks ?? collect()) as $al)
          @php $ad = $al->dados ?? []; $acls = $al->status==='pago' ? 'bg-emerald-50 border-emerald-200' : (in_array($al->status,['aguardando']) ? 'bg-amber-50 border-amber-200' : ($al->status==='expirado' ? 'bg-slate-100 border-slate-200' : 'bg-sky-50 border-sky-200'));
            $adet = trim(($ad['origem'] ?? '').' → '.($ad['destino'] ?? ''));
            if(!empty($ad['data'])) { $adet .= ' · '.\Illuminate\Support\Carbon::parse($ad['data'])->format('d/m/Y'); }
            $adet .= ' · '.count($ad['passageiros'] ?? []).' pax'; @endphp
          <div class="rounded-xl border px-3 py-2 mb-1.5 {{ $acls }}">
            <div class="flex items-center justify-between gap-2">
              <span class="font-bold text-[13px]">{{ $al->statusLabel() }}</span>
              <span class="text-[11px] text-slate-400">{{ $al->created_at->format('d/m H:i') }}</span>
            </div>
            @if($ad)<div class="text-[12px] text-slate-600 mt-0.5">{{ $adet }}</div>@endif
            <div class="flex flex-wrap gap-1.5 mt-1.5">
              @if(in_array($al->status, ['aguardando','cadastro']))<button type="button" @click="tab='vender'; focarPassageiro()" class="btn btn-primary btn-sm">Finalizar →</button>@endif
              <a href="{{ route('auto.form', ['token' => $al->token]) }}" target="_blank" class="btn btn-ghost btn-sm">Ver link</a>
              <button type="button" @click="delLink('{{ route('atendimento.link.destroy',[$sel,$al]) }}')" class="btn btn-ghost btn-sm !text-rose-500" title="Apagar este link">🗑️</button>
            </div>
          </div>
          @empty
          <div class="text-[12px] text-slate-400 px-1">Nenhum link gerado para este número.</div>
          @endforelse
        </div>
        </div>{{-- /lista sem pesquisa --}}
        {{-- contexto da venda --}}
        @if(!empty($sel->contexto['pref_poltrona']) || !empty($sel->contexto['poltronas_agente']))
        <div class="rounded-xl bg-sky-50 border border-sky-200 p-2.5 text-xs text-sky-800">
          🪑 Prefere <b>{{ ucfirst($sel->contexto['pref_poltrona'] ?? '—') }}</b>@if(!empty($sel->contexto['poltronas_agente'])) · poltrona(s) <b>{{ implode(', ', (array) $sel->contexto['poltronas_agente']) }}</b>@endif
        </div>
        @endif
        {{-- funil --}}
        <div>
          <div class="label mb-1">Etapa do funil</div>
          <form method="post" action="{{ route('atendimento.funil', $sel) }}">@csrf
            <select name="funil" onchange="this.form.submit()" class="input !min-h-[40px] py-2 font-bold text-indigo-700">
              @foreach(\App\Models\Conversa::FUNIL as $fk => $fn)
                <option value="{{ $fk }}" @selected(($sel->funil ?: 'novo') === $fk)>{{ $fn }}</option>
              @endforeach
            </select>
          </form>
        </div>
        {{-- etiquetas --}}
        <div>
          <div class="label mb-1">Etiquetas</div>
          <div class="flex flex-wrap gap-1.5">
            @foreach(($etiquetasTodas ?? collect()) as $e)
              @php $on = in_array((int) $e->id, $etqSel, true); @endphp
              <form method="post" action="{{ route('atendimento.etiqueta.toggle', $sel) }}">@csrf
                <input type="hidden" name="etiqueta_id" value="{{ $e->id }}">
                <button class="rounded-full px-2.5 py-1 text-xs font-bold border" title="{{ $on ? 'Tirar' : 'Marcar' }}"
                  style="{{ $on ? 'background:'.$e->cor.';color:#fff;border-color:'.$e->cor : 'background:#fff;color:'.$e->cor.';border-color:color-mix(in srgb, '.$e->cor.' 35%, white)' }}">{{ $on ? '✓ ' : '' }}{{ $e->nome }}</button>
              </form>
            @endforeach
            @if(($etiquetasTodas ?? collect())->isEmpty())
              <a href="{{ route('atendimento.ferramentas') }}#etiquetas" class="text-slate-400 underline text-xs">criar etiquetas</a>
            @endif
          </div>
        </div>
        {{-- agendadas --}}
        @if(($agendadasConv ?? collect())->isNotEmpty())
        <div>
          <div class="label mb-1">Agendadas</div>
          <div class="space-y-1">
            @foreach($agendadasConv as $ag)
              <div class="flex items-center gap-2 text-xs bg-amber-50 border border-amber-200 rounded-lg px-2 py-1.5">
                <span class="font-bold text-amber-800 shrink-0">🕒 {{ $ag->enviar_em->format('d/m H:i') }}</span>
                <span class="truncate flex-1 text-slate-600">{{ \Illuminate\Support\Str::limit($ag->texto, 40) ?: '📎 arquivo' }}</span>
                <form method="post" action="{{ route('atendimento.agendada.cancelar', $ag) }}">@csrf<button class="text-rose-600 font-bold">✕</button></form>
              </div>
            @endforeach
          </div>
        </div>
        @endif
        {{-- agendar nova --}}
        <details class="rounded-xl border border-slate-200 bg-white">
          <summary class="cursor-pointer px-3 py-2 text-sm font-bold text-slate-700">🕒 Agendar mensagem</summary>
          <form method="post" action="{{ route('atendimento.agendar', $sel) }}" enctype="multipart/form-data" class="p-3 pt-1 space-y-2">@csrf
            <textarea name="texto" rows="2" maxlength="4000" class="input !min-h-[60px] py-2 text-sm" placeholder="Ex.: Bom dia! Seu embarque é amanhã às 05:00."></textarea>
            <div><label class="label">Enviar em</label><input type="datetime-local" name="enviar_em" required class="input !min-h-[40px]" value="{{ now()->addHour()->format('Y-m-d\TH:i') }}"></div>
            <div><label class="label">Arquivo (opcional)</label><input type="file" name="arquivo" class="input py-1.5 text-sm"></div>
            <button class="btn btn-sm btn-primary w-full">Agendar</button>
          </form>
        </details>
      </div>
    </aside>
  </div>
  @else
  <div class="flex-1 hidden lg:flex items-center justify-center text-slate-400 text-sm card">
    <div class="text-center"><div class="text-5xl mb-3">💬</div>Selecione uma conversa para começar</div>
  </div>
  @endif
</div>

@if($sel)
<script>
function atd(id, ultimoId, vendaIni){
  return {
    ultimo: ultimoId,
    venda: vendaIni || null,
    texto: '',
    arqFile: null,
    arqNome: '',
    sending: false,
    tab: 'rapidas',
    painel: false,
    catSel: '',
    busca: '',
    vendaSrc: '',
    buscaVenda: '',
    vendasAchadas: [],
    buscandoVenda: false,
    podeVender: @js((bool) ($podeVender ?? true)),
    histOpen: false,

    init(){ this.rolar(); this.timer = setInterval(()=>this.puxar(), 4000); },

    autoGrow(){ var t=this.$refs.txt; if(!t) return; t.style.height='auto'; t.style.height=Math.min(128, t.scrollHeight)+'px'; },
    rolar(){ this.$nextTick(()=>{ var m=this.$refs.msgs; if(m) m.scrollTop=m.scrollHeight; }); },

    pegarArq(ev){ var f=(ev.target.files||[])[0]; if(f){ this.arqFile=f; this.arqNome=f.name; } ev.target.value=''; },
    pegarArqEnviar(ev){ var f=(ev.target.files||[])[0]; if(f){ this.arqFile=f; this.arqNome=f.name; this.enviar(); } ev.target.value=''; },
    soltarArq(ev){ ev.currentTarget.classList.remove('drag'); var f=(ev.dataTransfer.files||[])[0]; if(f){ this.arqFile=f; this.arqNome=f.name; this.enviar(); } },
    limparArq(){ this.arqFile=null; this.arqNome=''; },

    async enviar(){
      if(this.sending) return;
      var txt=(this.texto||'').trim();
      if(!txt && !this.arqFile) return;
      this.sending=true;
      var fd=new FormData();
      fd.append('_token','{{ csrf_token() }}');
      fd.append('texto', txt);
      if(this.arqFile) fd.append('arquivo', this.arqFile);
      try{
        var r=await fetch('{{ route('atendimento.responder',$sel) }}', {method:'POST', headers:{'X-Requested-With':'fetch','Accept':'application/json'}, body:fd});
        var d=await r.json().catch(()=>({ok:r.ok}));
        if(d && d.ok===false){ alert(d.erro||'Não enviou.'); }
        else { this.texto=''; this.limparArq(); this.autoGrow(); await this.puxar(); }
      }catch(e){ alert('Falha de conexão ao enviar.'); }
      this.sending=false;
    },

    async gerarLink(tipo){
      if(this.sending) return; this.sending=true;
      try{
        var fd=new FormData(); fd.append('_token','{{ csrf_token() }}'); if(tipo) fd.append('pix', tipo);
        var r=await fetch('{{ route('atendimento.autolink',$sel) }}', {method:'POST', headers:{'X-Requested-With':'fetch','Accept':'application/json'}, body:fd});
        var d=await r.json().catch(()=>({ok:false}));
        if(d && d.ok){ await this.puxar(); } else { alert(d.erro||'Não consegui gerar o link.'); }
      }catch(e){ alert('Falha ao gerar o link.'); }
      this.sending=false;
    },

    async enviarResposta(rid, el){
      if(el){ if(el.dataset.busy) return; el.dataset.busy='1'; el.classList.add('opacity-40','pointer-events-none'); }
      try{
        var r=await fetch('{{ url('/passagens/atendimento') }}/'+id+'/usar/'+rid, {method:'POST', headers:{'X-Requested-With':'fetch','Accept':'application/json','Content-Type':'application/x-www-form-urlencoded'}, body:'_token={{ csrf_token() }}'});
        var d=await r.json().catch(()=>({ok:r.ok}));
        if(d && d.ok===false) alert(d.erro||'Não enviou.');
        else { await this.puxar(); this.painel=false; }
      }catch(e){ alert('Falha de conexão.'); }
      if(el){ el.classList.remove('opacity-40','pointer-events-none'); delete el.dataset.busy; }
    },

    vendaUrl(){
      @php $preAuto = ($autoLinks ?? collect())->first(fn($a)=>in_array($a->status,['aguardando','cadastro'])); @endphp
      @if($preAuto)
      // tem pré-cadastro do link pendente: abre a venda já preenchida (passageiros, poltrona e valor)
      return '{{ route('passagens.create') }}?pre={{ $preAuto->id }}&embed=1';
      @endif
      var v=this.venda||{}; var q=new URLSearchParams(); if(v.origem)q.set('origem',v.origem); if(v.destino)q.set('destino',v.destino); if(v.data)q.set('data',v.data); if(v.poltronas&&v.poltronas.length)q.set('poltrona',v.poltronas[0]); if(v.cliente)q.set('nome',v.cliente); q.set('tel','{{ $sel->cliente_telefone }}'); q.set('embed','1'); return '{{ route('passagens.create') }}?'+q.toString();
    },
    abrirVenda(){ if(!this.vendaSrc) this.vendaSrc=this.vendaUrl(); },
    async buscarVendas(){
      const t=(this.buscaVenda||'').trim(); if(t.length<2){ this.vendasAchadas=[]; return; }
      this.buscandoVenda=true;
      try{ const r=await fetch('{{ route('atendimento.vendas-busca') }}?q='+encodeURIComponent(t),{headers:{'Accept':'application/json','X-Requested-With':'fetch'},credentials:'same-origin'}); const j=await r.json(); if((this.buscaVenda||'').trim()===t) this.vendasAchadas=(j&&j.itens)||[]; }catch(e){}
      this.buscandoVenda=false;
    },
    async atualizarPrefill(){
      try{
        const r = await fetch('{{ route('atendimento.prefill',$sel) }}',{headers:{'Accept':'application/json','X-Requested-With':'fetch'},credentials:'same-origin'});
        const j = await r.json(); const pf = j && j.prefill; if(!pf) return;
        const f = document.querySelector('.venda-inline form'); const c = f && f._x_dataStack && f._x_dataStack[0];
        if(!c || typeof c.aplicarPrefill!=='function') return;
        if(c._preAplicado===pf.auto_link_id) return;
        const temNome=(c.passageiros||[]).some(p=>(p.nome||'').trim());
        if(temNome && window.FBRE_PREFILL && window.FBRE_PREFILL.auto_link_id===pf.auto_link_id){ c._preAplicado=pf.auto_link_id; return; }
        window.FBRE_PREFILL=pf; c._preAplicado=pf.auto_link_id; c.aplicarPrefill();
      }catch(e){}
    },
    focarPassageiro(){ this.atualizarPrefill(); this.$nextTick(()=>{ setTimeout(()=>{ var e=document.getElementById('secPassageiros'); if(e&&e.scrollIntoView){ try{ e.scrollIntoView({behavior:'smooth',block:'start'}); }catch(_){ e.scrollIntoView(); } } }, 90); }); },
    _del(url){ return fetch(url,{method:'POST',headers:{'X-CSRF-TOKEN':FBRE.csrf,'Accept':'application/json'},credentials:'same-origin'}).catch(()=>{}); },
    async delConversa(){ if(!confirm('Apagar esta conversa e todas as mensagens? Não dá pra desfazer.')) return; await this._del('{{ route('atendimento.conversa.destroy',$sel) }}'); window.location.href='{{ route('atendimento.index') }}'; },
    async delConversasTodas(){ if(!confirm('APAGAR TODAS as conversas do atendimento? Remove tudo e não dá pra desfazer.')) return; if(!confirm('Tem certeza mesmo? Isso apaga TODAS as conversas.')) return; await this._del('{{ route('atendimento.conversas.destroy-todas') }}'); window.location.href='{{ route('atendimento.index') }}'; },
    async delVenda(url){ if(!confirm('Apagar esta venda? Remove a passagem e os pagamentos dela. Não dá pra desfazer.')) return; await this._del(url); window.location.reload(); },
    async delVendasTodas(){ if(!confirm('APAGAR TODAS as vendas deste número? Remove as passagens e os pagamentos. Não dá pra desfazer.')) return; await this._del('{{ route('atendimento.vendas.destroy-todas',$sel) }}'); window.location.reload(); },
    async delLink(url){ if(!confirm('Apagar este link / pré-cadastro?')) return; await this._del(url); window.location.reload(); },
    async delLinksTodos(){ if(!confirm('APAGAR TODOS os links deste número?')) return; await this._del('{{ route('atendimento.links.destroy-todos',$sel) }}'); window.location.reload(); },

    async puxar(){
      try{
        var r = await fetch('{{ url('/passagens/atendimento') }}/'+id+'/mensagens?desde='+this.ultimo, {headers:{'X-Requested-With':'fetch'}});
        if(!r.ok) return;
        var d = await r.json();
        if(d.venda) this.venda = d.venda;
        if(d.mensagens && d.mensagens.length){
          var box = this.$refs.msgs;
          d.mensagens.forEach(function(m){
            this.ultimo = m.id;
            var ent = m.direcao==='entrada';
            var cls = ent ? 'bg-white' : (m.origem==='ia' ? 'bg-cyan-600 text-white' : 'text-white');
            var sty = (!ent && m.origem!=='ia') ? ' style="background:#128c4a"' : '';
            var autor = !ent ? ('<div class="text-[10px] opacity-80 font-semibold mb-0.5">'+(m.origem==='ia'?'🤖 Agente':(m.autor||'Atendente'))+'</div>') : '';
            var html = '<div class="flex '+(ent?'justify-start':'justify-end')+'"><div class="atd-bub max-w-[78%] rounded-2xl px-3 py-2 text-sm '+cls+'"'+sty+'>'+autor+'<div class="whitespace-pre-wrap break-words"></div><div class="text-[10px] opacity-60 text-right mt-0.5">'+(m.hora||'')+'</div></div></div>';
            var tmp=document.createElement('div'); tmp.innerHTML=html;
            tmp.querySelector('.whitespace-pre-wrap').textContent = m.texto || '';
            if (m.arquivo) {
              var mime = m.mime || '', el;
              if (mime.indexOf('image/') === 0) { el = document.createElement('img'); el.src = m.arquivo; el.className = 'rounded-lg max-h-56 mb-1'; }
              else if (mime.indexOf('video/') === 0) { el = document.createElement('video'); el.src = m.arquivo; el.controls = true; el.className = 'rounded-lg max-h-56 mb-1'; }
              else if (mime.indexOf('audio/') === 0) { el = document.createElement('audio'); el.src = m.arquivo; el.controls = true; el.className = 'mb-1 max-w-full'; }
              else { el = document.createElement('a'); el.href = m.arquivo; el.target = '_blank'; el.className = 'underline font-semibold block mb-1'; el.textContent = '📎 ' + (m.nome || 'arquivo'); }
              var alvo = tmp.querySelector('.whitespace-pre-wrap'); alvo.parentNode.insertBefore(el, alvo);
            }
            box.appendChild(tmp.firstChild);
          }.bind(this));
          this.rolar();
        }
      }catch(e){}
    }
  }
}
</script>
@if($vendaInlineOk ?? false)
<script>window.FBRE_ATEND = { conversaId: {{ $sel->id }}, enviarBase: '{{ url('/passagens/atendimento/'.$sel->id.'/enviar-bilhete') }}/' };</script>
@include('passagens._form_venda_scripts')
@endif
@endif
<script>
window.atdApagarTodasConversas = function(){
  if(!confirm('APAGAR TODAS as conversas do atendimento? Remove tudo e não dá pra desfazer.')) return;
  if(!confirm('Tem certeza mesmo? Isso apaga TODAS as conversas.')) return;
  fetch('{{ route('atendimento.conversas.destroy-todas') }}',{method:'POST',headers:{'X-CSRF-TOKEN':(window.FBRE&&FBRE.csrf)||'','Accept':'application/json'},credentials:'same-origin'}).catch(function(){}).finally(function(){ window.location.href='{{ route('atendimento.index') }}'; });
};
(function(){
  var last = null, lastHash = null;
  var banner = document.getElementById('alertaAtend');
  var listaUrl = '{{ route('atendimento.lista') }}';
  var curFiltro = @json($filtro);
  var curSel = {{ $sel->id ?? 'null' }};
  async function refreshLista(){
    try{
      var bq = (document.getElementById('buscaConv')||{}).value||'';
      var r = await fetch(listaUrl+'?status='+encodeURIComponent(curFiltro)+'&sel='+(curSel||'')+'&q='+encodeURIComponent(bq.trim()), {headers:{'X-Requested-With':'fetch'}});
      if(!r.ok) return; var d = await r.json();
      var box = document.getElementById('listaConversas'); if(box && typeof d.html==='string') box.innerHTML = d.html;
      if(d.hash) lastHash = d.hash;
    }catch(e){}
  }
  function beep(){ try{ var a=new (window.AudioContext||window.webkitAudioContext)(); var o=a.createOscillator(); var g=a.createGain(); o.connect(g); g.connect(a.destination); o.type='sine'; o.frequency.value=880; g.gain.value=0.12; o.start(); setTimeout(function(){o.frequency.value=660;},150); setTimeout(function(){o.stop();a.close();},340);}catch(e){} }
  function notif(n){ try{ if(window.Notification && Notification.permission==='granted'){ new Notification('WhatsApp — novo atendimento', {body:n+' cliente(s) esperando atendente'}); } }catch(e){} }
  async function poll(){
    try{
      var r = await fetch('{{ route('atendimento.alertas') }}', {headers:{'X-Requested-With':'fetch'}});
      if(!r.ok) return;
      var d = await r.json(); var n = d.precisa||0;
      var b=document.getElementById('badgePrecisa'); if(b){ b.textContent='🔔 '+n; b.style.display = n>0?'':'none'; }
      if(banner){
        if(n>0){ banner.style.display=''; var cn=banner.querySelector('[data-n]'); if(cn) cn.textContent=n;
          var ul=banner.querySelector('[data-lista]'); ul.innerHTML='';
          (d.itens||[]).forEach(function(it){ var a=document.createElement('a'); a.href='/passagens/atendimento/'+it.id; a.className='block text-sm font-semibold text-rose-700 hover:underline'; a.textContent='🔔 '+it.nome+(it.motivo?(' — '+it.motivo):''); ul.appendChild(a); });
        } else banner.style.display='none';
      }
      if(last!==null && n>last){ beep(); notif(n); }
      last=n;
      if(d.hash){ if(lastHash===null){ lastHash=d.hash; } else if(d.hash!==lastHash){ refreshLista(); } }
    }catch(e){}
  }
  try{ if(window.Notification && Notification.permission==='default'){ Notification.requestPermission(); } }catch(e){}
  (function(){ var bi=document.getElementById('buscaConv'), tm=null; if(!bi) return; bi.addEventListener('input', function(){ clearTimeout(tm); tm=setTimeout(refreshLista, 300); }); })();
  poll(); setInterval(poll, 5000);
})();
</script>
@endsection
