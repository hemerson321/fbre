@extends('layouts.app')
@section('titulo','Backup / Importar banco')
@section('conteudo')
<div class="max-w-5xl mx-auto space-y-4">

  <div class="rounded-2xl px-4 py-3 text-white flex items-center gap-3" style="background:#334155">
    <span class="text-2xl">💾</span>
    <div><div class="font-bold">Backup / Importar banco</div><div class="text-[11px] opacity-80">Exporta o banco inteiro ou só uma empresa, e importa tudo ou só o que você escolher</div></div>
  </div>

  @if(session('ok'))<div class="rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 px-3 py-2 text-sm">✅ {{ session('ok') }}</div>@endif
  @if(session('erro'))<div class="rounded-xl bg-rose-50 border border-rose-200 text-rose-800 px-3 py-2 text-sm">⚠️ {{ session('erro') }}</div>@endif
  @if($errors->any())<div class="rounded-xl bg-rose-50 border border-rose-200 text-rose-800 px-3 py-2 text-sm">⚠️ {{ $errors->first() }}</div>@endif

  <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
    {{-- EXPORTAR --}}
    <form method="post" action="{{ route('admin.backup.exportar') }}" class="card p-4 space-y-3" x-data="{ gerando:false }" @submit="gerando=true; setTimeout(()=>gerando=false, 15000)">
      @csrf
      <div class="font-semibold">⬇️ Exportar</div>
      <div class="text-xs text-slate-500">Gera um .zip com as tabelas: empresas, configurações, usuários, transportes, rotas, passagens, encomendas, caixa, atendimento… O arquivo fica guardado aqui embaixo e já baixa.</div>
      <label class="block text-sm">
        <span class="text-xs text-slate-500">O que exportar</span>
        <select name="empresa_id" class="input w-full">
          <option value="">🌐 Tudo (todas as empresas)</option>
          @foreach($empresas as $e)
            <option value="{{ $e->id }}">🏢 Só a empresa: {{ $e->nome }}</option>
          @endforeach
        </select>
      </label>
      <div class="text-[11px] text-slate-500">Exportando só uma empresa, vai tudo que é dela: passagens, encomendas, transportes, rotas, caixa, usuários, logomarca e configurações — e, ao importar em outro servidor, substitui só os dados dessa empresa, sem mexer nas outras.</div>
      <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="com_arquivos" value="1" checked> Incluir arquivos (logos, fotos, comprovantes, mídias)</label>
      <button class="btn btn-primary" :disabled="gerando" x-text="gerando ? 'Gerando… (pode demorar)' : '💾 Gerar e baixar backup'"></button>
    </form>

    {{-- IMPORTAR: passo 1 --}}
    <form method="post" action="{{ route('admin.backup.enviar') }}" enctype="multipart/form-data" class="card p-4 space-y-3">
      @csrf
      <div class="font-semibold">⬆️ Importar</div>
      <div class="text-xs text-slate-500">Envie um .zip gerado por esta ferramenta (aqui ou em outro servidor). Depois você escolhe se importa tudo ou só uma parte.</div>
      <input type="file" name="arquivo" accept=".zip,.gz" class="input w-full" required>
      <button class="btn bg-slate-700 text-white">Enviar e ver o conteúdo →</button>
    </form>
  </div>

  {{-- IMPORTAR: passo 2 --}}
  @if($escolhido)
  @php
    $soUsuarios = collect($escolhido['grupos']['Usuários'] ?? [])->pluck('nome')->values();
    $soEmpresa = collect($escolhido['grupos']['Empresa e configurações'] ?? [])->pluck('nome')->values();
  @endphp
  <form method="post" action="{{ route('admin.backup.importar') }}" class="card p-4 space-y-3 border-2 border-amber-300"
        x-data="{ modo:'tudo', marcados: [], conf:'', arq:false }">
    @csrf
    <input type="hidden" name="arquivo" value="{{ $escolhido['nome'] }}">
    <div class="font-semibold">📦 {{ $escolhido['nome'] }}</div>
    <div class="text-xs text-slate-500">{{ $escolhido['cabecalho'] }} · {{ count($escolhido['tabelas']) }} tabelas · {{ $escolhido['arquivos'] }} arquivo(s) de mídia</div>
    @if($escolhido['empresa'] ?? null)
      <div class="rounded-xl bg-sky-50 border border-sky-200 text-sky-900 text-xs px-3 py-2">🏢 Backup <b>só da empresa {{ \Illuminate\Support\Str::after($escolhido['empresa'], ' ') }}</b>: importar substitui apenas os dados dessa empresa, sem mexer nas outras.</div>
    @endif

    <div class="flex flex-wrap gap-2">
      <button type="button" class="btn btn-sm" :class="modo==='tudo' ? 'bg-emerald-600 text-white' : 'bg-slate-100'" @click="modo='tudo'">🌐 Tudo (dados, empresa, layout, usuários, arquivos)</button>
      <button type="button" class="btn btn-sm" :class="modo==='parte' ? 'bg-sky-600 text-white' : 'bg-slate-100'" @click="modo='parte'">☑️ Escolher o que importar</button>
      <input type="hidden" name="modo" :value="modo">
    </div>

    <div x-show="modo==='parte'" class="space-y-2">
      @foreach($escolhido['grupos'] as $grupo => $tabs)
        @php $ids = collect($tabs)->pluck('nome')->values(); $tot = collect($tabs)->sum('linhas'); @endphp
        <div class="rounded-xl border p-2" x-data="{ abre:false, tabs: {{ \Illuminate\Support\Js::from($ids) }} }">
          <div class="flex items-center gap-2 text-sm">
            <input type="checkbox" :checked="tabs.every(t => marcados.includes(t))"
                   @change="$event.target.checked ? tabs.forEach(t => { if(!marcados.includes(t)) marcados.push(t) }) : marcados = marcados.filter(t => !tabs.includes(t))">
            <b>{{ $grupo }}</b> <span class="text-xs text-slate-500">{{ count($tabs) }} tabela(s) · {{ number_format($tot, 0, ',', '.') }} registro(s)</span>
            <button type="button" class="ml-auto text-xs text-sky-700" @click="abre=!abre" x-text="abre ? 'ocultar' : 'ver tabelas'"></button>
          </div>
          <div x-show="abre" class="grid grid-cols-2 sm:grid-cols-3 gap-1 mt-2 text-xs">
            @foreach($tabs as $t)
              <label class="flex items-center gap-1"><input type="checkbox" name="tabelas[]" value="{{ $t['nome'] }}" x-model="marcados"> {{ $t['nome'] }} <span class="text-slate-400">({{ number_format($t['linhas'], 0, ',', '.') }})</span></label>
            @endforeach
          </div>
        </div>
      @endforeach
      @if($escolhido['arquivos'] > 0)
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="com_arquivos" value="1" x-model="arq"> Arquivos de mídia (logos, fotos…) — {{ $escolhido['arquivos'] }}</label>
      @endif
      <div class="flex flex-wrap gap-2 text-xs">
        <span class="text-slate-500">Atalhos:</span>
        <button type="button" class="px-2 py-0.5 rounded-full bg-slate-100" @click="marcados = @js($soUsuarios)">Só usuários</button>
        <button type="button" class="px-2 py-0.5 rounded-full bg-slate-100" @click="marcados = @js($soEmpresa)">Só empresa e configurações</button>
        <button type="button" class="px-2 py-0.5 rounded-full bg-slate-100" @click="marcados = []">Limpar</button>
      </div>
    </div>

    <div class="rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-xs px-3 py-2">
      @if($escolhido['empresa'] ?? null)
        ⚠️ Em cada tabela marcada, os dados <b>dessa empresa</b> são substituídos pelos do arquivo (some o que não estiver nele; as outras empresas ficam como estão). Antes de importar, o sistema salva sozinho um backup completo do estado atual ("antes-de-importar-…"), que aparece na lista abaixo pra voltar se precisar.
      @else
        ⚠️ Cada tabela importada <b>substitui</b> a que está no sistema agora (some o que não estiver no arquivo). Antes de importar, o sistema salva sozinho um backup do estado atual ("antes-de-importar-…"), que aparece na lista abaixo pra voltar se precisar. Depois de importar, rode <code>php artisan migrate --force</code> se o backup for de uma versão mais antiga.
      @endif
    </div>
    <div class="flex flex-wrap items-center gap-2">
      <input name="confirmar" x-model="conf" class="input w-56" placeholder="Digite IMPORTAR">
      <button class="btn bg-rose-600 text-white" :disabled="conf.trim().toUpperCase()!=='IMPORTAR' || (modo==='parte' && !marcados.length && !arq)"
              x-text="modo==='tudo' ? 'Importar TUDO' : ('Importar ' + marcados.length + ' tabela(s)')"></button>
      <a href="{{ route('admin.backup') }}" class="btn btn-sm">Cancelar</a>
    </div>
  </form>
  @endif

  {{-- LISTA DE BACKUPS --}}
  <div class="card p-3">
    <div class="font-semibold mb-2">🗂️ Backups guardados no servidor</div>
    @forelse($arquivos as $a)
      <div class="flex flex-wrap items-center gap-2 border-t py-2 text-sm" x-data="{conf:false}">
        <div class="flex-1 min-w-0"><div class="font-medium truncate">{{ $a['nome'] }}</div><div class="text-[11px] text-slate-500">{{ $a['data'] }} · {{ number_format($a['tamanho'] / 1048576, 2, ',', '.') }} MB</div></div>
        <a class="btn btn-sm" href="{{ route('admin.backup.baixar', $a['nome']) }}">⬇️ Baixar</a>
        <a class="btn btn-sm bg-amber-50 text-amber-800" href="{{ route('admin.backup', ['arquivo' => $a['nome']]) }}">⬆️ Importar</a>
        <button type="button" class="btn btn-sm bg-rose-50 text-rose-700" x-show="!conf" @click="conf=true">🗑️</button>
        <form method="post" action="{{ route('admin.backup.excluir', $a['nome']) }}" x-show="conf" class="flex items-center gap-1">
          @csrf @method('DELETE')
          <button class="btn btn-sm bg-rose-600 text-white">Apagar</button><button type="button" class="btn btn-sm" @click="conf=false">Não</button>
        </form>
      </div>
    @empty
      <div class="text-sm text-slate-500">Nenhum backup ainda.</div>
    @endforelse
  </div>
</div>
@endsection
