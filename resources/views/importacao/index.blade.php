@extends('layouts.app')
@section('titulo','Importar manifesto (PDF)')
@section('conteudo')
<div class="max-w-6xl mx-auto space-y-4" x-data="impTool()">

  <div class="rounded-2xl px-4 py-3 text-white flex items-center gap-3" style="background:#4c1d95">
    <span class="text-2xl">📥</span>
    <div><div class="font-bold">Importar manifesto (PDF)</div><div class="text-[11px] opacity-80">Lista de passageiros do sistema antigo · entra em aberto, fora do caixa, até a prestação de contas</div></div>
  </div>

  @if(session('ok'))<div class="rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 px-3 py-2 text-sm">✅ {{ session('ok') }}</div>@endif

  <div class="card p-3 grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
    <div class="sm:col-span-1">
      <label class="label">Arquivo PDF do manifesto</label>
      <input type="file" accept="application/pdf,.pdf" class="input w-full" @change="lerArquivo($event)">
    </div>
    <div>
      <label class="label">Transporte (lancha)</label>
      <select class="input w-full" x-model="embarcacao_id" @change="analisar()">
        <option value="">— escolha —</option>
        @foreach($embarcacoes as $e)<option value="{{ $e->id }}">🚤 {{ $e->nome }}</option>@endforeach
      </select>
    </div>
    <div class="text-xs text-slate-500" x-show="titulo" x-text="'📄 ' + titulo"></div>
    <div class="sm:col-span-3">
      <label class="label">Lançar como pago (prestação de contas)?</label>
      <div class="flex flex-wrap gap-2">
        <button type="button" class="btn btn-sm" :class="modo==='pago' ? 'bg-emerald-600 text-white' : 'bg-slate-100'" @click="modo='pago'">✅ Sim — pago, vai pra prestação de contas</button>
        <button type="button" class="btn btn-sm" :class="modo==='aberto' ? 'bg-amber-500 text-white' : 'bg-slate-100'" @click="modo='aberto'">⏳ Não — deixar em aberto</button>
      </div>
      <div class="text-[11px] text-slate-500 mt-1" x-text="modo==='pago' ? 'Lança o recebimento com a forma do PDF, sem entrar em caixa nenhum. As passagens ficam pagas e aparecem na Prestação de contas do transporte.' : 'Sem pagamento: só entram na prestação depois que alguém der baixa em cada passagem.'"></div>
    </div>
  </div>

  <div class="card p-3 text-sm" x-show="carregando">⏳ <span x-text="carregando"></span></div>
  <div class="rounded-xl bg-rose-50 border border-rose-200 text-rose-800 px-3 py-2 text-sm" x-show="erro" x-text="erro"></div>

  <template x-if="res">
    <div class="space-y-3">
      <div class="grid grid-cols-2 sm:grid-cols-5 gap-2">
        <div class="card p-3"><div class="text-[11px] text-slate-500">Lidas do PDF</div><div class="text-xl font-bold" x-text="res.linhas.length"></div><div class="text-[10px] text-slate-400" x-show="totalPax" x-text="'PDF diz ' + totalPax + ' passageiros'"></div></div>
        <div class="card p-3"><div class="text-[11px] text-slate-500">Vão entrar</div><div class="text-xl font-bold text-emerald-700" x-text="res.resumo.importar"></div><div class="text-[10px] text-slate-400" x-text="res.resumo.pax + ' passageiro(s) c/ colo'"></div></div>
        <div class="card p-3"><div class="text-[11px] text-slate-500">Puladas</div><div class="text-xl font-bold text-slate-600" x-text="res.resumo.pular"></div><div class="text-[10px] text-slate-400">canceladas / já importadas</div></div>
        <div class="card p-3"><div class="text-[11px] text-slate-500">Com problema</div><div class="text-xl font-bold" :class="res.resumo.erros ? 'text-rose-600' : 'text-slate-400'" x-text="res.resumo.erros"></div></div>
        <div class="card p-3"><div class="text-[11px] text-slate-500" x-text="modo==='pago' ? 'Total (pago → prestação)' : 'Total em aberto'"></div><div class="text-xl font-bold" x-text="brl(res.resumo.total)"></div></div>
      </div>

      <div class="card p-3 text-xs flex flex-wrap gap-2" x-show="Object.keys(res.resumo.por_forma||{}).length">
        <span class="text-slate-500">Por forma (fica só como anotação):</span>
        <template x-for="(v,f) in res.resumo.por_forma" :key="f"><span class="px-2 py-0.5 rounded-full bg-slate-100" x-text="f + ': ' + brl(v)"></span></template>
      </div>

      <div class="card p-3 space-y-2" x-show="res.cidades_faltando.length || res.vendedores_faltando.length">
        <div class="font-semibold text-sm">🔗 Ligar nomes do PDF com o cadastro</div>
        <template x-for="c in res.cidades_faltando" :key="'c'+c">
          <div class="flex items-center gap-2 text-sm"><span class="w-48 truncate">🏙️ <b x-text="c"></b></span>
            <select class="input flex-1" x-model="mapaCid[c]" @change="analisar()"><option value="">— qual cidade é? —</option><template x-for="l in res.localidades" :key="l"><option :value="l" x-text="l"></option></template></select></div>
        </template>
        <template x-for="v in res.vendedores_faltando" :key="'v'+v">
          <div class="flex items-center gap-2 text-sm"><span class="w-48 truncate">👤 <b x-text="v"></b></span>
            <select class="input flex-1" x-model="mapaVend[v]" @change="analisar()"><option value="">— fica no meu nome —</option><template x-for="u in res.usuarios" :key="u.id"><option :value="u.id" x-text="u.nome"></option></template></select></div>
        </template>
      </div>

      <div class="card p-0 overflow-x-auto max-h-[55vh]">
        <table class="w-full text-xs">
          <thead class="bg-slate-50 sticky top-0"><tr class="text-left"><th class="p-2">Ticket</th><th class="p-2">Viagem</th><th class="p-2">Trecho</th><th class="p-2">Passageiro</th><th class="p-2">Tipo</th><th class="p-2">Lugar</th><th class="p-2 text-right">Valor</th><th class="p-2">Status / forma</th><th class="p-2">Vendedor</th><th class="p-2">Resultado</th></tr></thead>
          <tbody>
            <template x-for="l in filtradas" :key="l.i">
              <tr class="border-t" :class="l.acao==='erro' ? 'bg-rose-50' : (l.acao==='pular' ? 'text-slate-400' : '')">
                <td class="p-2 font-mono" x-text="l.ticket"></td>
                <td class="p-2" x-text="l.data"></td>
                <td class="p-2"><span x-text="l.origem && l.destino ? (l.origem + ' → ' + l.destino) : l.trecho"></span></td>
                <td class="p-2"><span x-text="l.nome"></span><div class="text-[10px] text-sky-700" x-show="l.colo" x-text="'👶 colo: ' + l.colo"></div></td>
                <td class="p-2" x-text="l.tipo"></td>
                <td class="p-2" x-text="l.lugar || 'livre'"></td>
                <td class="p-2 text-right" x-text="brl(l.valor)"></td>
                <td class="p-2" x-text="l.status + ' · ' + l.forma"></td>
                <td class="p-2" x-text="l.vendedor"></td>
                <td class="p-2"><span x-text="l.acao==='importar' ? '✅ entra' : (l.acao==='pular' ? '⏭️ ' + l.motivo : '⚠️ ' + l.motivo)"></span><div class="text-[10px] text-amber-700" x-show="l.avisos.length" x-text="l.avisos.join(' · ')"></div></td>
              </tr>
            </template>
          </tbody>
        </table>
      </div>
      <div class="flex flex-wrap items-center gap-2 text-xs">
        <label class="flex items-center gap-1"><input type="checkbox" x-model="soProblemas"> mostrar só com problema</label>
        <span class="ml-auto text-slate-500" x-show="res.resumo.erros">As linhas com problema ficam de fora (dá pra importar o resto).</span>
        <button class="btn btn-primary" :disabled="importando || !res.resumo.importar" @click="importar()" x-text="importando ? 'Importando…' : ('📥 Importar ' + res.resumo.importar + ' passagem(ns) ' + (modo==='pago' ? 'como pagas' : 'em aberto'))"></button>
      </div>
    </div>
  </template>

  <div class="rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 px-3 py-2 text-sm" x-show="feito" x-text="feito"></div>

  {{-- LISTA DE IMPORTAÇÕES --}}
  <div class="card p-3">
    <div class="font-semibold mb-2">🗂️ Importações feitas</div>
    @forelse($importacoes as $imp)
      <div class="flex flex-wrap items-center gap-2 border-t py-2 text-sm" x-data="{conf:false}">
        <div class="flex-1 min-w-0">
          <div class="font-medium truncate">#{{ $imp->id }} · {{ $imp->titulo ?: $imp->arquivo }}</div>
          <div class="text-[11px] text-slate-500">{{ $imp->created_at->format('d/m/Y H:i') }} · {{ $imp->usuario->name ?? '—' }} · 🚤 {{ $imp->embarcacao->nome ?? '—' }} · {{ $imp->qtd_passagens }} passagem(ns) · {{ $imp->qtd_passageiros }} pax · R$ {{ number_format((float) $imp->total, 2, ',', '.') }} · {{ ($imp->resumo['modo'] ?? 'aberto') === 'pago' ? '✅ pago (prestação)' : '⏳ em aberto' }}</div>
        </div>
        <button type="button" class="btn btn-sm bg-rose-50 text-rose-700" x-show="!conf" @click="conf=true">🗑️ Apagar importação</button>
        <form method="post" action="{{ route('importacao.excluir', $imp) }}" x-show="conf" class="flex items-center gap-2">
          @csrf @method('DELETE')
          <span class="text-xs text-rose-700">Apaga as {{ $imp->qtd_passagens }} passagens dessa importação (e pagamentos lançados nelas). Confirma?</span>
          <button class="btn btn-sm bg-rose-600 text-white">Sim, apagar</button>
          <button type="button" class="btn btn-sm" @click="conf=false">Não</button>
        </form>
      </div>
    @empty
      <div class="text-sm text-slate-500">Nenhuma importação ainda.</div>
    @endforelse
  </div>
</div>
@endsection

@push('scripts')
@php $embJs = $embarcacoes->map(fn ($e) => ['id' => $e->id, 'nome' => $e->nome])->values(); @endphp
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js"></script>
<script>
if (window.pdfjsLib) pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';
window.FbreManifesto = (function () {
  const COLS = [ ['nr',0], ['ticket',70], ['dt',110], ['nome',220], ['compra',356], ['vend',434], ['vs',472], ['fpag',548], ['cli',624], ['ag',686], ['lugar',768] ];
  function col(x) { let c = 'nr'; for (const [k, x0] of COLS) if (x >= x0 - 1) c = k; return c; }
  function palavras(it) {
    const s = it.str || '', out = []; const re = /\S+/g; let m;
    const w = it.width || 0, n = s.length || 1;
    while ((m = re.exec(s))) out.push({ t: m[0], x: it.x + w * (m.index / n), y: it.y });
    return out;
  }
  function junta(ws) { ws.sort((a, b) => (Math.abs(a.y - b.y) > 2 ? a.y - b.y : a.x - b.x)); return ws.map(w => w.t).join(' ').replace(/\s+/g, ' ').trim(); }
  const num = s => { s = String(s || '').replace(/\s/g, ''); if (/,\d{2}$/.test(s)) s = s.replace(/\./g, '').replace(',', '.'); return parseFloat(s) || 0; };

  async function ler(arrayBuffer) {
    const doc = await pdfjsLib.getDocument({ data: arrayBuffer }).promise;
    let titulo = '', linhas = [], resumo = {}, totalPax = null;
    for (let p = 1; p <= doc.numPages; p++) {
      const pg = await doc.getPage(p), vp = pg.getViewport({ scale: 1 }), tc = await pg.getTextContent();
      const items = tc.items.filter(i => (i.str || '').trim() !== '').map(i => ({ str: i.str, x: i.transform[4], y: vp.height - i.transform[5], width: i.width }));
      items.forEach(i => { if (/Viagens a partir de/i.test(i.str) && !titulo) titulo = i.str.trim(); });
      // rodapé (resumo por forma)
      items.forEach(i => {
        const m = i.str.match(/Total Geral de Passageiros:\s*(\d+)/i); if (m) totalPax = +m[1];
      });
      const ancoras = items.filter(i => /^\d{6}$/.test(i.str.trim()) && i.x >= 65 && i.x < 112).map(i => ({ y: i.y, ws: [] }));
      if (!ancoras.length) continue;
      for (const it of items) {
        if (it.y < ancoras[0].y - 12) continue;              // cabeçalho/título
        let best = null, bd = 99;
        for (const a of ancoras) { const d = Math.abs(a.y - it.y); if (d < bd) { bd = d; best = a; } }
        if (!best || bd > 13) continue;
        best.ws.push(...palavras(it));
      }
      for (const a of ancoras) {
        const b = {}; for (const w of a.ws) { const c = col(w.x); (b[c] = b[c] || []).push(w); }
        const g = k => junta(b[k] || []);
        const dt = g('dt'), md = dt.match(/\d{2}\/\d{2}\/\d{4}/), mDt = md ? [null, md[0], dt.replace(md[0], ' ').replace(/\s+/g, ' ')] : null;
        const vs = g('vs'), mVs = vs.match(/(-?[\d.,]+)\s*([A-Z])?\s*(.*)/);
        let nomeFull = g('nome'), colo = null;
        const ic = nomeFull.search(/Colo:/i);
        if (ic >= 0) { colo = nomeFull.slice(ic).replace(/^Colo:\s*/i, '').trim(); nomeFull = nomeFull.slice(0, ic).trim(); }
        const trecho = mDt ? mDt[2].trim().replace(/\s*\/\s*/g, '/') : '';
        const [orig, dest] = trecho.includes('/') && trecho !== './.' ? trecho.split('/').map(s => s.trim()) : ['', ''];
        const lugar = g('lugar');
        linhas.push({
          pagina: p, nr: g('nr'), ticket: g('ticket'), data_viagem: mDt ? mDt[1] : '', trecho, origem: orig, destino: dest,
          nome: nomeFull, colo, data_compra: (g('compra').match(/\d{2}\/\d{2}\/\d{4}/) || [''])[0], vendedor: g('vend'),
          valor: mVs ? num(mVs[1]) : 0, p: mVs ? (mVs[2] || '') : '', status: mVs ? mVs[3].trim() : vs,
          forma: g('fpag'), cliente: g('cli'), agencia: g('ag'), lugar: /livre/i.test(lugar) ? '' : lugar.replace(/\s+/g, ''),
        });
      }
    }
    return { titulo, lancha: (titulo.match(/^\s*(?:LANCHA|BARCO|NAVIO|N\/M|B\/M)?\s*(.*?)\s*-\s*Viagens/i) || [, ''])[1], linhas, totalPax };
  }
  return { ler };
})();
function impTool() {
  const EMB = @json($embJs);
  const csrf = document.querySelector('meta[name=csrf-token]').content;
  const k = s => String(s || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '');
  return {
    embarcacao_id: '', titulo: '', arquivo: '', linhas: [], totalPax: null, res: null, erro: '', carregando: '', importando: false, feito: '',
    mapaCid: {}, mapaVend: {}, soProblemas: false, modo: 'pago',
    get filtradas() { return this.res ? (this.soProblemas ? this.res.linhas.filter(l => l.acao === 'erro') : this.res.linhas) : []; },
    brl(v) { return 'R$ ' + Number(v || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
    async lerArquivo(ev) {
      const f = ev.target.files[0]; if (!f) return;
      this.erro = ''; this.res = null; this.feito = ''; this.arquivo = f.name; this.carregando = 'Lendo o PDF…';
      try {
        if (!window.pdfjsLib) throw new Error('Leitor de PDF não carregou (internet?). Recarregue a página.');
        const r = await window.FbreManifesto.ler(new Uint8Array(await f.arrayBuffer()));
        if (!r.linhas.length) throw new Error('Não achei linhas de passageiro nesse PDF. É o manifesto "Viagens a partir de" do sistema antigo?');
        this.linhas = r.linhas; this.titulo = r.titulo; this.totalPax = r.totalPax;
        if (!this.embarcacao_id && r.lancha) {
          const kl = k(r.lancha);
          const e = EMB.find(e => k(e.nome) === kl) || EMB.find(e => k(e.nome).includes(kl) || kl.includes(k(e.nome)));
          if (e) this.embarcacao_id = String(e.id);
        }
        await this.analisar();
      } catch (e) { this.erro = e.message || String(e); }
      this.carregando = '';
    },
    corpo() { return { linhas: this.linhas, embarcacao_id: this.embarcacao_id, mapa_cidades: this.mapaCid, mapa_vendedores: this.mapaVend, arquivo: this.arquivo, titulo: this.titulo, modo: this.modo }; },
    async post(url) {
      const r = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(this.corpo()) });
      let j = {}; try { j = await r.json(); } catch (e) { j = { erro: 'Erro ' + r.status + ' no servidor.' }; }
      if (!r.ok && !j.erro) j.erro = j.message || ('Erro ' + r.status);
      return j;
    },
    async analisar() {
      if (!this.linhas.length) return;
      if (!this.embarcacao_id) { this.erro = 'Escolha o transporte (lancha) do manifesto.'; return; }
      this.erro = ''; this.carregando = 'Conferindo com o cadastro…';
      const j = await this.post(@json(route('importacao.analisar')));
      this.carregando = '';
      if (j.erro) { this.erro = j.erro; return; }
      this.res = j;
    },
    async importar() {
      this.importando = true; this.erro = '';
      const j = await this.post(@json(route('importacao.importar')));
      this.importando = false;
      if (j.erro) { this.erro = j.erro; return; }
      this.feito = '✅ ' + j.criadas + ' passagem(ns) importada(s) ' + (this.modo === 'pago' ? 'como pagas (prestação de contas).' : 'em aberto.') + ' Atualizando a lista…';
      this.res = null; this.linhas = [];
      setTimeout(() => location.reload(), 1200);
    },
  };
}
</script>
@endpush
