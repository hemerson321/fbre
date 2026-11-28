<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>Cadastrar passagem · {{ $empresa->nomeExibicao() }}</title>
@php $cor = $empresa->cor_primaria ?: '#0b1a33'; @endphp
<style>
  :root{--nav:{{ $cor }};--ac:#0e9f6e;--ac2:#0b7d57;--line:#e5e7eb}
  *{box-sizing:border-box;-webkit-tap-highlight-color:transparent}
  body{margin:0;background:#f7f9fc;font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#111}
  .wrap{max-width:460px;margin:0 auto;min-height:100vh;background:#f7f9fc}
  .hd{background:var(--nav);color:#fff;padding:16px 16px calc(14px + env(safe-area-inset-top,0px));display:flex;align-items:center;gap:11px;position:sticky;top:0;z-index:5}
  .logo{width:44px;height:44px;border-radius:11px;background:#fff;color:var(--nav);font-weight:900;font-size:15px;display:flex;align-items:center;justify-content:center;flex:none;overflow:hidden}
  .logo img{width:100%;height:100%;object-fit:contain}
  .emp{font-weight:800;font-size:16px;line-height:1.1}.hd .t{font-size:12.5px;opacity:.85;margin-top:2px}
  .steps{display:flex;gap:6px;padding:10px 16px 0;background:var(--nav)}
  .steps div{flex:1;height:4px;border-radius:3px;background:#ffffff33}.steps div.on{background:var(--ac)}
  .body{padding:16px 16px calc(24px + env(safe-area-inset-bottom,0px))}
  .lbl{font-size:12px;font-weight:700;color:#445;margin:14px 0 5px;text-transform:uppercase;letter-spacing:.03em}
  .fld{width:100%;padding:13px 12px;border:1.5px solid var(--line);border-radius:12px;font-size:16px;background:#fff;color:#111}
  .fld:disabled{background:#eef2f6;color:#99a}
  .fld:focus{outline:none;border-color:var(--ac)}
  .note{font-size:13px;color:#475;background:#ecfdf5;border:1px solid #bbf7d0;border-radius:12px;padding:11px;margin-top:12px;line-height:1.4}
  .pax{border:1.5px solid var(--line);border-radius:14px;padding:12px;margin-top:12px;background:#fff}
  .pax .ph{display:flex;justify-content:space-between;align-items:center;margin-bottom:8px}
  .pax .ph b{font-size:14px;color:var(--nav)}
  .pax .rm{border:0;background:#fee2e2;color:#991b1b;border-radius:8px;font-size:12px;font-weight:700;padding:4px 9px;cursor:pointer}
  .gap{height:9px}
  .seatbtn{width:100%;padding:13px 12px;border:1.5px dashed var(--ac);border-radius:12px;font-size:15px;background:#ecfdf5;color:var(--ac2);font-weight:700;cursor:pointer;text-align:center}
  .seatbtn.has{border-style:solid;background:var(--ac);color:#fff}
  .add{width:100%;margin-top:12px;padding:13px;border:1.5px dashed #94a3b8;border-radius:12px;background:#fff;color:#334;font-weight:700;font-size:15px;cursor:pointer}
  .btn{width:100%;margin-top:16px;padding:15px;border:0;border-radius:14px;background:var(--ac);color:#fff;font-weight:800;font-size:16px;cursor:pointer}
  .btn:disabled{opacity:.5}
  .btn.ghost{background:#fff;color:var(--nav);border:1.5px solid var(--line)}
  .resumo{background:#fff;border:1.5px solid var(--line);border-radius:14px;padding:14px;margin-top:4px}
  .resumo .r{display:flex;justify-content:space-between;font-size:14px;padding:4px 0;border-bottom:1px dashed #eceff3}.resumo .r:last-child{border:0}
  .tot{display:flex;justify-content:space-between;font-weight:800;font-size:18px;margin-top:8px;color:var(--nav)}
  .ov{position:fixed;inset:0;background:#0007;display:none;align-items:flex-end;z-index:30}.ov.show{display:flex}
  .sheet{background:#fff;width:100%;max-width:460px;margin:0 auto;border-radius:18px 18px 0 0;padding:14px 14px calc(20px + env(safe-area-inset-bottom,0px));max-height:88%;overflow:auto}
  .legend{display:flex;flex-wrap:wrap;gap:12px;font-size:11.5px;color:#556;margin:8px 0 12px}
  .legend i{width:14px;height:14px;border-radius:4px;display:inline-block;vertical-align:-2px;margin-right:4px}
  .srow{display:flex;justify-content:center;gap:16px;margin:6px 0}
  .sblk{display:flex;gap:6px}
  .st{width:42px;padding:9px 0;border-radius:9px;font-size:12px;font-weight:700;text-align:center;border:1.5px solid var(--line);background:#fff;cursor:pointer}
  .st.free{border-color:#bbf7d0;background:#f0fdf4;color:#166534}
  .st.taken{background:#f1f5f9;color:#aab;cursor:not-allowed;text-decoration:line-through}
  .st.mine{background:var(--ac);color:#fff;border-color:var(--ac)}
  .st.other{background:#fef9c3;color:#854d0e;border-color:#fde68a;cursor:not-allowed}
  .qr{width:210px;height:210px;margin:14px auto;display:block;border:6px solid var(--nav);border-radius:12px}
  .qrsm{width:140px;height:140px;margin:8px auto 0;display:block;border:4px solid var(--nav);border-radius:10px}
  .copia{word-break:break-all;background:#f1f5f9;border:1px solid var(--line);border-radius:10px;padding:10px;font-size:12px;margin-top:8px}
  .center{text-align:center}.muted{color:#667;font-size:12.5px}
  .err{background:#fee2e2;color:#991b1b;border-radius:10px;padding:10px;font-size:13px;margin-top:10px;display:none}
  .cal{background:#fff;border:1.5px solid var(--line);border-radius:14px;padding:10px 10px 12px;margin-top:6px}
  .cal-h{display:flex;align-items:center;justify-content:space-between;margin-bottom:8px}
  .cal-h b{font-size:15px;color:var(--nav);text-transform:capitalize}
  .cal-nav{border:0;background:#f1f5f9;width:34px;height:34px;border-radius:10px;font-size:18px;line-height:1;cursor:pointer;color:var(--nav)}
  .cal-nav:disabled{opacity:.3;cursor:default}
  .cal-wd{display:grid;grid-template-columns:repeat(7,1fr);gap:4px;margin-bottom:4px}
  .cal-wd span{text-align:center;font-size:10px;color:#889;font-weight:700;text-transform:uppercase}
  .cal-g{display:grid;grid-template-columns:repeat(7,1fr);gap:4px}
  .cal-d{aspect-ratio:1;display:flex;align-items:center;justify-content:center;font-size:13.5px;border-radius:10px;color:#cbd5e1}
  .cal-d.on{background:#ecfdf5;color:#166534;font-weight:800;cursor:pointer;border:1.5px solid #bbf7d0}
  .cal-d.on:active{transform:scale(.94)}
  .cal-d.sel{background:var(--ac);color:#fff;border-color:var(--ac);box-shadow:0 2px 6px #0e9f6e66}
  .cal-d.empty{visibility:hidden}
  .docmsg{font-size:11.5px;margin-top:4px;min-height:14px}
  .minilbl{font-size:11px;color:#667;font-weight:600;display:block;margin-bottom:3px}
  .linkbtn{background:none;border:0;padding:4px 0 0;color:var(--ac2);font-size:13px;font-weight:700;text-decoration:underline;cursor:pointer}
  .boat{max-width:330px;margin:4px auto 0}
  .proa{text-align:center;font-size:11px;font-weight:800;color:#9aa4b2;letter-spacing:.04em}
  .hull{border:2px solid var(--nav);border-radius:42px 42px 16px 16px;padding:12px 10px;margin:3px 0;background:linear-gradient(180deg,#eef3f7,#f7f9fc)}
  .brow{display:flex;justify-content:center;align-items:center;gap:20px;margin:6px 0}
  .bblk{display:flex;gap:7px}
  .seat{position:relative;width:40px;height:42px;border-radius:12px 12px 5px 5px;border:2px solid #cbd5e1;background:#fff;color:#475569;font-size:12px;font-weight:800;display:flex;align-items:center;justify-content:center;cursor:pointer;padding:0}
  .seat::before{content:"";position:absolute;top:4px;left:5px;right:5px;height:5px;border-radius:4px;background:currentColor;opacity:.16}
  .seat::after{content:"";position:absolute;bottom:4px;left:-3px;right:-3px;height:15px;border-left:4px solid currentColor;border-right:4px solid currentColor;border-radius:4px;opacity:.18}
  .seat.free{border-color:#86efac;color:#166534;background:#f0fdf4}
  .seat.mine{background:var(--ac);border-color:var(--ac);color:#fff}
  .seat.taken{background:#fee2e2;border-color:#fecaca;color:#dc2626;cursor:not-allowed}
  .seat.other{background:#fef3c7;border-color:#fde68a;color:#92400e;cursor:not-allowed}
  .seat.wide{width:auto;padding:0 8px}
</style>
</head>
<body>
<div class="wrap">
  <div class="hd">
    <div class="logo">@if($empresa->logo)<img src="/{{ $empresa->logo }}" alt="">@else{{ mb_strtoupper(mb_substr($empresa->nomeExibicao(),0,2)) }}@endif</div>
    <div><div class="emp">{{ $empresa->nomeExibicao() }}</div><div class="t">Cadastre sua passagem</div></div>
  </div>
  <div class="steps"><div id="s1" class="on"></div><div id="s2"></div><div id="s3"></div></div>
  <div class="body" id="view"></div>
</div>

<div class="ov" id="ov"><div class="sheet">
  <h3 style="margin:4px 0 2px">Escolha a poltrona</h3>
  <div class="legend">
    <span><i style="background:#f0fdf4;border:1.5px solid #bbf7d0"></i>Livre</span>
    <span><i style="background:{{ $cor }}"></i>Sua</span>
    <span><i style="background:#fef9c3;border:1.5px solid #fde68a"></i>Outro passageiro</span>
    <span><i style="background:#fee2e2;border:1.5px solid #fecaca"></i>Ocupada</span>
  </div>
  <div id="grid" class="center muted">carregando…</div>
  <button class="btn ghost" onclick="closeSeat()">Fechar</button>
</div></div>

<script>
const TOKEN=@json($link->token), PIXTIPO=@json($link->pix_tipo);
const TRECHOS=@json($trechos);
const URL_POL=@json(route('auto.poltronas',['token'=>$link->token]));
const URL_FIN=@json(route('auto.finalizar',['token'=>$link->token]));
const RETOMAR=@json($retomar ?? null);
const LINK_EXPIRA=@json($expira_em ?? null);
const CSRF=document.querySelector('meta[name=csrf-token]').content;
const CLIENTE_POL=@json((bool) $empresa->config('autoatend_cliente_poltrona', true));
function soDig(x){return (x||'').replace(/\D/g,'');}
function fmtDoc(v){const d=soDig(v);
  if(d.length<=11){let x=d.slice(0,11),o=x;
    if(x.length>9)o=x.slice(0,3)+'.'+x.slice(3,6)+'.'+x.slice(6,9)+'-'+x.slice(9);
    else if(x.length>6)o=x.slice(0,3)+'.'+x.slice(3,6)+'.'+x.slice(6);
    else if(x.length>3)o=x.slice(0,3)+'.'+x.slice(3);
    return o;}
  return v;}
function cpfValido(v){const c=soDig(v);if(c.length!==11||/^(\d)\1{10}$/.test(c))return false;
  let s=0;for(let i=0;i<9;i++)s+=+c[i]*(10-i);let r=(s*10)%11;if(r===10)r=0;if(r!==+c[9])return false;
  s=0;for(let i=0;i<10;i++)s+=+c[i]*(11-i);r=(s*10)%11;if(r===10)r=0;return r===+c[10];}
function docOk(v,tipo){if((tipo||'CPF')==='CPF'){return cpfValido(v);}return String(v||'').trim().length>=3;}
function fmtData(v){const d=soDig(v).slice(0,8);if(d.length>4)return d.slice(0,2)+'/'+d.slice(2,4)+'/'+d.slice(4);if(d.length>2)return d.slice(0,2)+'/'+d.slice(2);return d;}
function dataBrOk(v){const m=/^(\d{2})\/(\d{2})\/(\d{4})$/.exec((v||'').trim());if(!m)return false;const dd=+m[1],mm=+m[2],yy=+m[3];if(mm<1||mm>12||dd<1||dd>31||yy<1900||yy>2100)return false;const dt=new Date(yy,mm-1,dd);return dt.getFullYear()===yy&&dt.getMonth()===mm-1&&dt.getDate()===dd;}
function brToIso(v){const m=/^(\d{2})\/(\d{2})\/(\d{4})$/.exec((v||'').trim());return m?(m[3]+'-'+m[2]+'-'+m[1]):'';}
function toast(msg){let t=document.getElementById('toast');if(!t){t=document.createElement('div');t.id='toast';t.style.cssText='position:fixed;left:50%;bottom:24px;transform:translateX(-50%);background:#111;color:#fff;padding:10px 16px;border-radius:12px;font-size:13px;font-weight:700;z-index:99;opacity:0;transition:.2s';document.body.appendChild(t);}t.textContent=msg;t.style.opacity='1';clearTimeout(window._tt);window._tt=setTimeout(()=>{t.style.opacity='0';},1800);}
function copiarPix(){var el=document.getElementById('cc');var t=((el||{}).textContent||'').trim();if(!t)return;function fb(){try{var r=document.createRange();r.selectNode(el);var sx=getSelection();sx.removeAllRanges();sx.addRange(r);document.execCommand('copy');sx.removeAllRanges();toast('✅ Código PIX copiado!');}catch(e){toast('Selecione e copie o código.');}}if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(t).then(()=>toast('✅ Código PIX copiado!')).catch(fb);}else fb();}
function markDoc(i,inp){const m=document.getElementById('dm'+i);if(!m)return;const v=pax[i].cpf;const tipo=pax[i].doc||'CPF';
  if(!v){m.innerHTML='';return;}
  if(tipo==='CPF'){m.innerHTML=cpfValido(v)?'<span style="color:#166534">✓ CPF válido</span>':'<span style="color:#dc2626">✗ CPF inválido</span>';}
  else{m.innerHTML=String(v).trim().length>=3?'<span style="color:#667">documento registrado</span>':'<span style="color:#dc2626">documento muito curto</span>';}}
let step=1, pickFor=0, mapa=null, calMonth=null;
let sel={origem:'',destino:'',transporte:null,data:''};
let pax=[{nome:'',doc:'CPF',cpf:'',nasc:'',sexo:'',seat:''}];

const el=id=>document.getElementById(id);
function setStep(n){step=n;['s1','s2','s3'].forEach((id,i)=>el(id).classList.toggle('on',i<n));render();window.scrollTo(0,0);}
function origens(){return [...new Set(TRECHOS.map(t=>t.origem))];}
function destinos(o){return [...new Set(TRECHOS.filter(t=>t.origem===o).map(t=>t.destino))];}
function transportes(o,d){const t=TRECHOS.find(x=>x.origem===o&&x.destino===d);return t?t.transportes:[];}
function brl(v){return 'R$ '+Number(v||0).toLocaleString('pt-BR',{minimumFractionDigits:2});}

function render(){
  if(step===1) return render1();
  if(step===2) return render2();
  return render3();
}

function datasDoTrecho(o,d){
  const m=new Map();
  transportes(o,d).forEach(t=>t.datas.forEach(dt=>{ if(!m.has(dt.iso)) m.set(dt.iso,dt.label); }));
  return [...m.entries()].sort((a,b)=>a[0]<b[0]?-1:1).map(e=>({iso:e[0],label:e[1]}));
}
function transportesNaData(o,d,iso){ return transportes(o,d).filter(t=>t.datas.some(x=>x.iso===iso)); }
function render1(){
  const os=origens();
  const dts = sel.destino ? datasDoTrecho(sel.origem,sel.destino) : [];
  const vset = new Set(dts.map(d=>d.iso));
  const opts = (sel.destino&&sel.data) ? transportesNaData(sel.origem,sel.destino,sel.data) : [];
  el('view').innerHTML=`
    <div class="lbl">De onde você sai?</div>
    <select class="fld" id="fo"><option value="">Selecione…</option>${os.map(o=>`<option ${o===sel.origem?'selected':''}>${o}</option>`).join('')}</select>
    <div class="lbl">Para onde vai?</div>
    <select class="fld" id="fd" ${sel.origem?'':'disabled'}><option value="">${sel.origem?'Selecione…':'Escolha a origem primeiro'}</option>${sel.origem?destinos(sel.origem).map(d=>`<option ${d===sel.destino?'selected':''}>${d}</option>`).join(''):''}</select>
    <div class="lbl">Data da viagem</div>
    ${sel.destino ? (dts.length ? `<div id="calBox"></div>` : `<div class="note" style="background:#fff7ed;border-color:#fed7aa;color:#9a3412">Sem datas de viagem para esse trecho.</div>`) : `<div class="note">Escolha origem e destino para ver as datas disponíveis.</div>`}
    <div id="transpBox"></div>`;
  el('fo').onchange=e=>{sel.origem=e.target.value;sel.destino='';sel.data='';sel.transporte=null;calMonth=null;render1();};
  el('fd').onchange=e=>{sel.destino=e.target.value;sel.data='';sel.transporte=null;calMonth=null;render1();};
  if(sel.destino && dts.length){ el('calBox').innerHTML=renderCal(vset); }
  const tb=el('transpBox');
  if(sel.data && opts.length){
    if(opts.length===1){ sel.transporte=opts[0];
      tb.innerHTML=`<div class="note">🚤 <b>${opts[0].nome}</b>${opts[0].hora?(' · saída '+opts[0].hora):''} · ${opts[0].poltrona?'poltrona numerada':'sem marcação'} · ${brl(opts[0].preco)} por adulto</div>`;
    } else {
      tb.innerHTML=`<div class="lbl">Transporte (mais de um nessa data)</div><select class="fld" id="ft2"><option value="">Selecione…</option>${opts.map((t,i)=>`<option value="${i}" ${sel.transporte&&t.nome===sel.transporte.nome?'selected':''}>${t.nome}${t.hora?(' · '+t.hora):''} — ${brl(t.preco)}</option>`).join('')}</select>`;
      el('ft2').onchange=e=>{sel.transporte=e.target.value!==''?opts[+e.target.value]:null; if(sel.transporte) go2();};
    }
  } else if(sel.data){ tb.innerHTML=`<div class="note" style="background:#fff7ed;border-color:#fed7aa;color:#9a3412">Nenhum transporte nessa data.</div>`; }
}
function renderCal(vset){
  const today=new Date(); today.setHours(0,0,0,0);
  const sorted=[...vset].sort();
  if(!calMonth){ const base=sorted.length?new Date(sorted[0]+'T00:00:00'):today; calMonth=new Date(base.getFullYear(),base.getMonth(),1); }
  const y=calMonth.getFullYear(), m=calMonth.getMonth();
  const MN=['Janeiro','Fevereiro','Março','Abril','Maio','Junho','Julho','Agosto','Setembro','Outubro','Novembro','Dezembro'];
  const firstDow=new Date(y,m,1).getDay(), days=new Date(y,m+1,0).getDate();
  const curK=`${y}-${String(m+1).padStart(2,'0')}`;
  const minK=sorted.length?sorted[0].slice(0,7):curK, maxK=sorted.length?sorted[sorted.length-1].slice(0,7):curK;
  let cells='';
  for(let i=0;i<firstDow;i++) cells+=`<div class="cal-d empty"></div>`;
  for(let dd=1;dd<=days;dd++){
    const iso=`${y}-${String(m+1).padStart(2,'0')}-${String(dd).padStart(2,'0')}`;
    if(vset.has(iso)) cells+=`<div class="cal-d on${sel.data===iso?' sel':''}" onclick="pickData('${iso}')">${dd}</div>`;
    else cells+=`<div class="cal-d">${dd}</div>`;
  }
  return `<div class="cal"><div class="cal-h">
    <button class="cal-nav" ${curK<=minK?'disabled':''} onclick="calStep(-1)">‹</button>
    <b>${MN[m]} ${y}</b>
    <button class="cal-nav" ${curK>=maxK?'disabled':''} onclick="calStep(1)">›</button></div>
    <div class="cal-wd"><span>Dom</span><span>Seg</span><span>Ter</span><span>Qua</span><span>Qui</span><span>Sex</span><span>Sáb</span></div>
    <div class="cal-g">${cells}</div>
    <div class="muted" style="text-align:center;margin-top:7px;font-size:11.5px">Toque numa data em verde</div></div>`;
}
function calStep(n){ calMonth=new Date(calMonth.getFullYear(),calMonth.getMonth()+n,1); render1(); }
function pickData(iso){ sel.data=iso; sel.transporte=null;
  const opts=transportesNaData(sel.origem,sel.destino,iso);
  if(opts.length===1){ sel.transporte=opts[0]; go2(); return; }
  render1();
}
function go2(){ if(!sel.transporte.poltrona){pax.forEach(p=>p.seat='');} setStep(2); }

function render2(){
  const pol=sel.transporte.poltrona;
  el('view').innerHTML=`
    <div class="lbl">Passageiros</div>
    ${pax.map((p,i)=>`<div class="pax">
      <div class="ph"><b>Passageiro ${i+1}</b>${pax.length>1?`<button class="rm" onclick="delPax(${i})">remover</button>`:''}</div>
      <input class="fld" placeholder="Nome completo" value="${p.nome}" oninput="pax[${i}].nome=this.value">
      <div class="gap"></div>
      ${(p.doc||'CPF')==='CPF' ? `
      <label class="minilbl">CPF</label>
      <input class="fld" inputmode="numeric" placeholder="000.000.000-00" value="${p.cpf}" oninput="pax[${i}].cpf=this.value=fmtDoc(this.value); markDoc(${i})" onblur="markDoc(${i})">
      <div class="docmsg" id="dm${i}"></div>
      <button type="button" class="linkbtn" onclick="pax[${i}].doc='RG'; pax[${i}].cpf=''; render2()">Não tem CPF? Usar outro documento</button>
      ` : `
      <label class="minilbl">Qual documento?</label>
      <select class="fld" onchange="pax[${i}].doc=this.value; render2()">
        ${['RG','CNH','Certidão','Passaporte'].map(o=>`<option ${p.doc===o?'selected':''}>${o}</option>`).join('')}
      </select>
      <div class="gap"></div>
      <input class="fld" placeholder="Número do ${p.doc}" value="${p.cpf}" oninput="pax[${i}].cpf=this.value; markDoc(${i})" onblur="markDoc(${i})">
      <div class="docmsg" id="dm${i}"></div>
      <button type="button" class="linkbtn" onclick="pax[${i}].doc='CPF'; pax[${i}].cpf=''; render2()">← Voltar para CPF</button>
      `}
      <div class="gap"></div>
      <label class="minilbl">Data de nascimento</label>
      <input class="fld" inputmode="numeric" maxlength="10" placeholder="dd/mm/aaaa" value="${p.nasc}" oninput="pax[${i}].nasc=this.value=fmtData(this.value); markTipo(${i})">
      <div class="docmsg" id="tp${i}">${dataBrOk(p.nasc)?('<span style="color:#166534;font-weight:700">'+tipoDoPax(p).nome+' · '+brl(tipoDoPax(p).valor)+'</span>'):''}</div>
      <div class="gap"></div>
      <label class="minilbl">Sexo</label>
      <select class="fld" onchange="pax[${i}].sexo=this.value"><option value="">Selecione…</option><option value="M" ${p.sexo==='M'?'selected':''}>Masculino</option><option value="F" ${p.sexo==='F'?'selected':''}>Feminino</option></select>
      ${(pol&&CLIENTE_POL)?`<div class="gap"></div><button class="seatbtn ${p.seat?'has':''}" onclick="openSeat(${i})">${p.seat?('Poltrona '+p.seat+' ✓'):'Escolher poltrona'}</button>`:''}
    </div>`).join('')}
    <button class="add" onclick="addPax()">+ Adicionar passageiro</button>
    <div class="err" id="erro2"></div>
    <button class="btn" onclick="go3()">Continuar →</button>
    <button class="btn ghost" onclick="setStep(1)">← Voltar</button>`;
}
function idadeDe(br){const m=/^(\d{2})\/(\d{2})\/(\d{4})$/.exec((br||'').trim());if(!m)return null;const d=new Date(+m[3],+m[2]-1,+m[1]);if(isNaN(d.getTime()))return null;const h=new Date();let a=h.getFullYear()-d.getFullYear();const mm=h.getMonth()-d.getMonth();if(mm<0||(mm===0&&h.getDate()<d.getDate()))a--;return a>=0?a:null;}
function tipoDoPax(p){const t=sel.transporte||{};const n=t.normal||{nome:'Adulto',valor:t.preco};const a=idadeDe(p.nasc);if(a===null)return n;let best=null,span=1e9;(t.tipos||[]).forEach(b=>{if(b.min==null&&b.max==null)return;if((b.min==null||a>=b.min)&&(b.max==null||a<=b.max)){const s=(b.max==null?120:b.max)-(b.min==null?0:b.min);if(s<span){span=s;best=b;}}});return best||n;}
function totalPax(){return Math.round(pax.reduce((s,p)=>s+Number(tipoDoPax(p).valor||0),0)*100)/100;}
function markTipo(i){const e=document.getElementById('tp'+i);if(!e)return;if(!dataBrOk(pax[i].nasc)){e.innerHTML='';return;}const t=tipoDoPax(pax[i]);e.innerHTML='<span style="color:#166534;font-weight:700">'+t.nome+' · '+brl(t.valor)+'</span>';}
function addPax(){pax.push({nome:'',doc:'CPF',cpf:'',nasc:'',sexo:'',seat:''});render2();}
function delPax(i){pax.splice(i,1);render2();}
function go3(){
  for(const p of pax){
    if(!p.nome.trim()) return showErr('erro2','Preencha o nome de todos os passageiros.');
    if(!docOk(p.cpf,p.doc)) return showErr('erro2', (p.doc||'CPF')==='CPF' ? 'CPF inválido. Confira o número.' : 'Preencha o número do documento.');
    if(!dataBrOk(p.nasc)) return showErr('erro2','Data de nascimento inválida. Use dd/mm/aaaa.');
    if(!p.sexo) return showErr('erro2','Selecione o sexo de todos os passageiros.');
  }
  if(sel.transporte.poltrona && CLIENTE_POL){ for(const p of pax){ if(!p.seat){return showErr('erro2','Escolha a poltrona de cada passageiro.');} } }
  setStep(3);
}
function showErr(id,msg){const e=el(id);if(e){e.textContent=msg;e.style.display='block';}}

async function openSeat(i){
  pickFor=i; el('ov').classList.add('show'); el('grid').innerHTML='<div class="center muted">carregando…</div>';
  try{
    const r=await fetch(URL_POL,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-TOKEN':CSRF},body:JSON.stringify({origem:sel.origem,destino:sel.destino,data:sel.data,lancha:sel.transporte.nome})});
    const j=await r.json(); mapa=(j.ok&&j.mapa)?j.mapa:null; drawSeats();
  }catch(e){ el('grid').innerHTML='<div class="center muted">Não consegui carregar o mapa.</div>'; }
}
function closeSeat(){el('ov').classList.remove('show');}
function drawSeats(){
  if(!mapa){el('grid').innerHTML='<div class="center muted">Essa lancha não tem mapa de poltronas.</div>';return;}
  const oc=(mapa.ocupadas||[]).map(s=>String(s).toLowerCase());
  const mine=pax[pickFor].seat, others=pax.filter((p,j)=>j!==pickFor).map(p=>p.seat).filter(Boolean);
  const cell=id=>{const low=String(id).toLowerCase();let c='seat free',dis='';
    if(oc.includes(low)){c='seat taken';dis='disabled';}
    else if(others.includes(id)){c='seat other';dis='disabled';}
    else if(mine===id){c='seat mine';}
    const w=String(id).length>4?' wide':'';
    return `<button class="${c}${w}" ${dis} onclick="chooseSeat('${id}')">${id}</button>`;};
  const rows=(mapa.linhas||[]).map(row=>`<div class="brow"><div class="bblk">${(row[0]||[]).map(cell).join('')}</div><div class="bblk">${(row[1]||[]).map(cell).join('')}</div></div>`).join('');
  el('grid').innerHTML=`<div class="boat"><div class="proa">⬆ PROA (frente)</div><div class="hull">${rows}</div><div class="proa" style="margin-top:3px">POPA (fundo) ⬇</div></div>`;
}
function chooseSeat(id){pax[pickFor].seat=id;closeSeat();render2();}

function render3(){
  el('view').innerHTML=`
    <div class="lbl">Resumo</div>
    <div class="resumo">
      <div class="r"><span>Trecho</span><span>${sel.origem} → ${sel.destino}</span></div>
      <div class="r"><span>Transporte</span><span>${sel.transporte.nome}</span></div>
      <div class="r"><span>Data</span><span>${(sel.transporte.datas.find(d=>d.iso===sel.data)||{}).label||sel.data}</span></div>
      ${pax.map((p,i)=>{const tp=tipoDoPax(p);return `<div class="r"><span>${p.nome||('Passageiro '+(i+1))} <small style="color:#667">· ${tp.nome}</small>${p.seat?(' · '+p.seat):''}</span><span>${brl(tp.valor)}</span></div>`;}).join('')}
      <div class="tot"><span>Total</span><span>${brl(totalPax())}</span></div>
    </div>
    <div class="err" id="erro3"></div>
    <button class="btn" id="bfin" onclick="finalizar()">Finalizar e gerar PIX</button>
    <button class="btn ghost" onclick="setStep(2)">← Voltar</button>
    <div id="resultado"></div>`;
}
async function finalizar(){
  const b=el('bfin'); b.disabled=true; b.textContent='Gerando…';
  try{
    const body={origem:sel.origem,destino:sel.destino,data:sel.data,lancha:sel.transporte.nome,
      passageiros:pax.map(p=>({nome:p.nome,doc_tipo:p.doc,cpf:p.cpf,nascimento:brToIso(p.nasc),sexo:p.sexo,poltrona:p.seat}))};
    const r=await fetch(URL_FIN,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-TOKEN':CSRF},body:JSON.stringify(body)});
    const j=await r.json();
    if(!j.ok){ b.disabled=false; b.textContent='Finalizar e gerar PIX'; return showErr('erro3',j.erro||'Não consegui finalizar.'); }
    b.style.display='none';
    renderPagamento(j, el('resultado'));
  }catch(e){ b.disabled=false; b.textContent='Finalizar e gerar PIX'; showErr('erro3','Erro de conexão. Tente de novo.'); }
}
function renderPagamento(j,res){
  const npax = j.resumo ? (j.resumo.pax||1) : pax.length;
  const qrImg = j.qr_base64 ? ('data:image/png;base64,'+j.qr_base64) : (j.qr||'');
  const pagar = j.copia_cola
    ? `<div class="copia" id="cc">${j.copia_cola}</div>
       <button class="btn" onclick="copiarPix()">📋 Copiar código PIX</button>
       ${qrImg?`<div class="muted" style="margin-top:12px">ou leia o QR Code:</div><img class="qrsm" src="${qrImg}">`:''}`
    : (j.pix?`<div class="copia">Chave PIX: ${j.pix}</div>${qrImg?`<img class="qrsm" src="${qrImg}">`:''}`:'');
  const aviso = (j.modo==='dinamico')
    ? `<div class="note wa" style="margin-top:12px">✅ Assim que o pagamento cair, sua passagem chega automaticamente no seu WhatsApp${npax>1?' (um PDF por passageiro)':''}.</div>`
    : `<div class="note wa" style="margin-top:12px">📲 <b>Faça o pagamento</b> pelo PIX e volte ao <b>WhatsApp do atendimento</b> para enviar o <b>comprovante</b>. Um atendente confirma sua passagem.</div>${j.minutos?`<div class="note" style="background:#fff7ed;border-color:#fed7aa;color:#9a3412;margin-top:8px">⏳ Sua poltrona fica reservada por ${j.minutos} min.</div>`:''}`;
  window.PAG_TOTAL = j.total||0;
  res.innerHTML=`<div class="center" style="margin-top:14px">
    <div class="muted" style="font-weight:700;font-size:15px;color:#111;margin-bottom:6px">${j.total>0?('PIX • '+brl(j.total)):'Pague com PIX'}</div>
    ${pagar}
    <button class="btn ghost" style="margin-top:10px" onclick="compartilharLink()">📤 Compartilhar para outra pessoa pagar</button>
    ${aviso}
  </div>`;
}
function compartilharLink(){
  var url=location.href.split('#')[0];
  var t=window.PAG_TOTAL||0;
  var txt='Link para pagar a passagem'+(t>0?(' ('+brl(t)+')'):'')+':';
  if(navigator.share){ navigator.share({title:'Pagamento da passagem',text:txt,url:url}).catch(function(){}); return; }
  var full=txt+' '+url;
  if(navigator.clipboard&&navigator.clipboard.writeText){ navigator.clipboard.writeText(full).then(function(){toast('✅ Link copiado! Mande para quem vai pagar.');}).catch(function(){toast('Copie o link da barra do navegador.');}); }
  else toast('Copie o link da barra do navegador.');
}
function fmtResumoData(iso){ if(!iso) return ''; const m=/^(\d{4})-(\d{2})-(\d{2})/.exec(iso); return m?(m[3]+'/'+m[2]+'/'+m[1]):iso; }
function mostrarRetomada(j){
  step=3; ['s1','s2','s3'].forEach((id,i)=>el(id).classList.toggle('on',i<3));
  const r=j.resumo||{};
  el('view').innerHTML=`
    <div class="note" style="background:#eff6ff;border-color:#bfdbfe;color:#1e40af">Seu cadastro já foi feito 👍 É só pagar aqui embaixo.</div>
    <div class="lbl">Resumo</div>
    <div class="resumo">
      <div class="r"><span>Trecho</span><span>${r.origem||''} → ${r.destino||''}</span></div>
      <div class="r"><span>Transporte</span><span>${r.lancha||''}</span></div>
      <div class="r"><span>Data</span><span>${fmtResumoData(r.data)}</span></div>
      <div class="r"><span>Passageiros</span><span>${r.pax||1}${(r.poltronas&&r.poltronas.length)?(' · '+r.poltronas.join(', ')):''}</span></div>
      <div class="tot"><span>Total</span><span>${brl(j.total)}</span></div>
    </div>
    <div id="resultado"></div>`;
  renderPagamento(j, el('resultado'));
  window.scrollTo(0,0);
}
function startCountdown(iso){
  const alvo=new Date(iso).getTime(); if(!alvo) return;
  let c=document.getElementById('cd'); if(!c){ c=document.createElement('div'); c.id='cd'; c.style.cssText='position:fixed;left:0;right:0;bottom:0;text-align:center;font-size:11px;color:#8a94a6;padding:4px 8px calc(4px + env(safe-area-inset-bottom,0px));background:#f7f9fc;border-top:1px solid #eef2f7;z-index:20'; document.body.appendChild(c); document.body.style.paddingBottom='30px'; }
  function tick(){ const sec=Math.floor((alvo-Date.now())/1000); if(sec<=0){ c.textContent='⏳ Este link expirou'; clearInterval(window._cd); return; } const h=Math.floor(sec/3600),m=Math.floor((sec%3600)/60),ss=sec%60; c.textContent='⏳ este link expira em '+(h>0?h+'h ':'')+String(m).padStart(2,'0')+':'+String(ss).padStart(2,'0'); }
  tick(); clearInterval(window._cd); window._cd=setInterval(tick,1000);
}

if(RETOMAR){ mostrarRetomada(RETOMAR); } else { render(); }
if(LINK_EXPIRA){ startCountdown(LINK_EXPIRA); }
</script>
</body>
</html>
