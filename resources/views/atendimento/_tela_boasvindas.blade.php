@php $bv = (array) ($bvs[(string) $tid] ?? $bvs[$tid] ?? []); $bvOn = ! empty($bv['ativo']); @endphp
<form method="post" action="{{ route('atendimento.telas.boasvindas', $tid) }}" enctype="multipart/form-data" class="rounded-xl border border-amber-200 bg-amber-50/60 p-3 space-y-2" x-data="{ on: {{ $bvOn ? 'true' : 'false' }} }">
  @csrf
  <label class="flex items-start gap-2 cursor-pointer">
    <input type="checkbox" name="ativo" value="1" x-model="on" @checked($bvOn) class="w-5 h-5 rounded mt-0.5 shrink-0">
    <span><b>👋 Mensagem de boas-vindas</b>
      <span class="block text-xs text-slate-500">Quando o cliente chama nesta tela, recebe a imagem + o texto. Sai <b>só quando quem atende são os operadores</b> — se o agente de IA estiver respondendo naquele horário, não manda. No texto: <b>{saudacao}</b> vira Bom dia / Boa tarde / Boa noite e <b>{nome}</b> o 1º nome do cliente.</span></span>
  </label>
  <div x-show="on" x-cloak class="space-y-2">
    <div>
      <label class="label text-xs">Imagem (opcional)</label>
      @if(! empty($bv['imagem']))
        <div class="flex items-end gap-3 mb-1.5">
          <img src="/{{ $bv['imagem'] }}" alt="" class="h-28 rounded-lg border object-contain bg-white">
          <label class="text-xs text-rose-600 flex items-center gap-1 cursor-pointer"><input type="checkbox" name="remover_imagem" value="1"> remover imagem</label>
        </div>
      @endif
      <input type="file" name="imagem" accept="image/*" class="input !min-h-[40px] py-1.5 text-sm">
    </div>
    <div>
      <label class="label text-xs">Texto (vai junto da imagem)</label>
      <textarea name="texto" rows="8" maxlength="3000" class="input !min-h-[170px] py-2 text-sm">{{ ($bv['texto'] ?? '') ?: \App\Services\Atendimento::BOASVINDAS_PADRAO }}</textarea>
    </div>
    <div class="max-w-xs">
      <label class="label text-xs">Mandar de novo se o cliente sumir por (horas)</label>
      <input type="number" name="horas" min="1" max="168" class="input !min-h-[40px]" value="{{ $bv['horas'] ?? 12 }}">
    </div>
  </div>
  <div class="flex justify-end"><button class="btn btn-primary btn-sm">Salvar boas-vindas</button></div>
</form>
