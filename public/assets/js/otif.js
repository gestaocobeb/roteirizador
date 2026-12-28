// Painel OTIF (aba OTIF do Roteirizador). Regras de cálculo: docs/README.md, seção OTIF.
(() => {
'use strict';
const $ = id => document.getElementById(id);
const fmtPct = v => isFinite(v) ? (v * 100).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '%' : '–';
const fmtInt = v => (v || 0).toLocaleString('pt-BR');
const fmtData = iso => iso ? iso.slice(8, 10) + '/' + iso.slice(5, 7) + '/' + iso.slice(0, 4) : '';
const esc = s => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const css = n => getComputedStyle(document.documentElement).getPropertyValue(n).trim();
const aviso = (tipo, html) => { $('msg').innerHTML = html ? `<div class="aviso ${tipo}">${html}</div>` : ''; };

// ---------- tema ----------
// Endereços do servidor. Servidor local (servidor-local.ps1): padrão abaixo. Dentro do Roteirizador a página define window.OTIF_CFG.
const CFG = Object.assign({ arquivos: 'api/arquivos', rmd: 'api/rmd', metas: 'api/metas', importar: 'api/importar', arquivo: '', base: '', csrf: '' }, window.OTIF_CFG || {});
const urlArquivo = nome => CFG.arquivo ? CFG.arquivo + '?nome=' + encodeURIComponent(nome) : encodeURIComponent(nome);
const hdrPost = (extra = {}) => Object.assign(CFG.csrf ? { 'X-CSRF-TOKEN': CFG.csrf, 'X-Requested-With': 'fetch' } : {}, extra);
try { const t = localStorage.getItem('otif-tema'); if (t) document.documentElement.dataset.theme = t; } catch (e) {}
$('btnTema').onclick = () => {
  const a = document.documentElement.dataset.theme || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
  const n = a === 'dark' ? 'light' : 'dark';
  document.documentElement.dataset.theme = n;
  try { localStorage.setItem('otif-tema', n); } catch (e) {}
  if (visitas) renderAtual();
};

// ---------- leitura ----------
function splitLinha(l) {
  if (!l.includes('"')) return l.split(';');
  const out = []; let cur = '', q = false;
  for (let i = 0; i < l.length; i++) {
    const c = l[i];
    if (q) { if (c === '"') { if (l[i + 1] === '"') { cur += '"'; i++; } else q = false; } else cur += c; }
    else if (c === '"') q = true;
    else if (c === ';') { out.push(cur); cur = ''; }
    else cur += c;
  }
  out.push(cur); return out;
}
const normMun = s => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toUpperCase().replace(/\s+/g, ' ').trim();
const numBR = v => parseFloat(String(v || '').replace(/\./g, '').replace(',', '.')) || 0;
const dataIso = v => { const m = /^(\d{2})\/(\d{2})\/(\d{4})/.exec(v || ''); return m ? `${m[3]}-${m[2]}-${m[1]}` : null; };
function decodificar(buf) {
  let txt = new TextDecoder('utf-8').decode(buf);
  if (txt.includes('�')) txt = new TextDecoder('windows-1252').decode(buf);
  return txt.replace(/^﻿/, '');
}

const OBRIG = ['Cód. unidade venda', 'Data entrega', 'Número pedido', 'Tipo pedido', 'Situação pedido',
  'Cód. cliente', 'Idade', 'Tipo buffer', 'Data entrada', 'Itinerário', 'Cód. produto'];
const IGNORAR_SITUACAO = new Set(['CANCELADO', 'FATURADO_NF_CANCELADA', 'REJEITADO']);
const CONCLUIDAS = new Set(['ENTREGUE', 'FATURADO_NF_DEVOLVIDA']);
// On Time SKU: pedidos com estas situações na coluna I (Situação atend. pedido) ficam fora da conta
const IGNORAR_SKU_ATEND = new Set(['FALTA', 'ANULADO', 'ATENDIDO_PARCIAL', 'AGUARDANDO_ALOCACAO']);

// Indicadores: cada aba mede um campo (noPrazo = On Time, inFull = In Full) em visitas (PDV) ou SKUs
const MET = {
  ontime:    { campo: 'noPrazo', sku: false, fam: 'ontime', nome: 'On Time', meta: 'fMeta' },
  sku:       { campo: 'noPrazo', sku: true,  fam: 'ontime', nome: 'On Time SKU', meta: 'fMetaSku' },
  infull:    { campo: 'inFull',  sku: false, fam: 'infull', nome: 'In Full', meta: 'fMetaIF' },
  infullsku: { campo: 'inFull',  sku: true,  fam: 'infull', nome: 'In Full SKU', meta: 'fMetaIFSku' },
  otif:      { campo: 'otif',    sku: false, fam: 'otif',   nome: 'OTIF', meta: 'fMetaOTIF' },
  otifsku:   { campo: 'otif',    sku: true,  fam: 'otif',   nome: 'OTIF SKU', meta: 'fMetaOTIFSku' }
};
const PAL = {
  ontime: { base: 'On Time', okW: 'no prazo', foraW: 'fora do prazo', ForaW: 'Fora do prazo', okVis: 'Visitas no prazo', okSku: 'SKUs no prazo',
    foraSkuT: 'SKUs fora do prazo', foraSkuDet: 'de pedidos que passaram pelo buffer', skFora: 'SKUs fora',
    foraHint: 'Visitas concluídas com algum pedido que passou pelo buffer.' },
  infull: { base: 'In Full', okW: 'sem falta', foraW: 'com falta', ForaW: 'Com falta', okVis: 'Visitas completas', okSku: 'SKUs completos',
    foraSkuT: 'SKUs com falta', foraSkuDet: 'FALTA/ANULADO (coluna BT) ou pedido não entregue', skFora: 'SKUs com falta',
    foraHint: 'Visitas com algum pedido ATENDIDO_PARCIAL (coluna I) ou não entregue (cancelado, rejeitado, devolvido ou vencido sem entrega).' },
  otif: { base: 'OTIF', okW: 'no prazo e completas', foraW: 'com falha', ForaW: 'Com falha', okVis: 'Visitas OTIF', okSku: 'SKUs OTIF',
    foraSkuT: 'SKUs com falha', foraSkuDet: 'fora do prazo e/ou com falta', skFora: 'SKUs com falha',
    foraHint: 'Visitas fora do prazo e/ou com falta (pedido parcial ou não entregue).' }
};
let ctxForcado = null;   // permite calcular outro indicador (ex.: On Time dentro da aba OTIF)
const ctx = () => ctxForcado ? MET[ctxForcado] : (MET[viewAtual()] || (viewAtual() === 'clusters' ? MET.otif : MET.ontime));
const comCtx = (k, fn) => { const a = ctxForcado; ctxForcado = k; try { return fn(); } finally { ctxForcado = a; } };
// Na aba OTIF: resultado do On Time e do In Full no mesmo filtro, com suas metas e série por dia
function componentesOTIF(sku) {
  if (ctx().fam !== 'otif') return [];
  return (sku ? ['sku', 'infullsku'] : ['ontime', 'infull']).map((k, j) => comCtx(k, () => {
    const lista = sku ? skusFiltrados() : filtradas(), I = sku ? indicadoresSku(lista) : indicadores(lista), M = sku ? metaSku() : meta();
    const dias = (sku ? agruparSku(skusFiltrados(true), s => s.ent) : agrupar(filtradas(true), v => v.ent)).sort((a, b) => a.chave.localeCompare(b.chave));
    return { nome: MET[k].nome, I, M, dias, cor: j === 0 ? '#d69e00' : '#2a9d6f' };
  }));
}
const cardsComp = (comps, un) => comps.map(c => `<div class="card kpi" style="border-top-color:${c.cor}"><div class="lbl">${c.nome}</div><div class="val">${fmtPct(c.I.p)}</div>
  <div class="det">${fmtInt(c.I.ok)} de ${fmtInt(c.I.n)} ${un} · meta ${fmtPct(c.M)} · ${isFinite(c.I.p) ? (c.I.p >= c.M ? '<span class="status ok">▲ na meta</span>' : '<span class="status bad">▼ abaixo da meta</span>') : ''}</div></div>`).join('');
const pal = () => PAL[ctx().fam];
const campo = () => ctx().campo;
const cf = () => ctx().campo === 'noPrazo' ? 'concluida' : 'concIF';  // In Full conta também os não entregues vencidos
const famPdv = () => MET[ctx().fam];
const famSku = () => MET[{ ontime: 'sku', infull: 'infullsku', otif: 'otifsku' }[ctx().fam]];
// colunas de detalhe da visita com falha, conforme o indicador
const colsDetVis = c => c === 'noPrazo' ? [['Buffer', v => [...v.buffers].join(' + ')], ['Idade máx.', v => v.idadeMax, 1]]
  : c === 'inFull' ? [['Situação atend.', v => [...v.atend].join(' + ')], ['Pedidos parciais', v => v.pedParc, 1], ['Não entregues', v => v.cancelados.join(', ')]]
  : [['Falha', v => [!v.noPrazo && 'Prazo', !v.inFull && 'Falta'].filter(Boolean).join(' + ')], ['Buffer', v => [...v.buffers].join(' + ')],
     ['Situação atend.', v => [...v.atend].join(' + ')], ['Não entregues', v => v.cancelados.join(', ')]];

let ignoradosSku = null;
let visitas = null, skus = null, ignorados = null, nomeArquivo = '';
let arquivosBase = []; // [{ nome, txt, ordem, tamanho, usados }] do mais recente para o mais antigo
// Base compacta do servidor (todos os relatórios já somados, ver OtifArquivos::base); os itens
// de arquivosBase vindos do servidor ficam sem txt, só com os dados para a lista de relatórios.
let baseServidor = null;
// Expurgos (tabela otif_expurgos): "unidade|cliente|data entrega" -> expurgo; os pedidos
// do cliente nesse dia ficam fora de todos os indicadores (contados em ex.pedidos).
let expurgos = [], expurgoMapa = new Map(), expurgosErro = '';
const chaveExpurgo = (unidade, cliente, data) => `${unidade}|${parseInt(cliente, 10) || cliente}|${data}`;
async function carregarExpurgos() {
  expurgosErro = '';
  try {
    const r = await fetch(CFG.expurgos, { cache: 'no-store' });
    if (!r.ok) throw new Error(String(r.status));
    expurgos = await r.json();
  } catch (e) { expurgos = []; expurgosErro = 'Não foi possível carregar os expurgos: o resultado está sem eles.'; }
  expurgoMapa = new Map(expurgos.map(x => [chaveExpurgo(x.unidade, x.cliente_codigo, x.data_entrega), x]));
}

function indiceCab(txt, nome) {
  const fim = txt.indexOf('\n');
  const cab = splitLinha(txt.slice(0, fim < 0 ? txt.length : fim).replace(/\r$/, '')).map(s => s.trim());
  const ix = {}; cab.forEach((n, i) => { if (!(n in ix)) ix[n] = i; });
  const falt = OBRIG.filter(n => !(n in ix));
  if (falt.length) throw new Error(`colunas ausentes em ${nome}: ` + falt.join(', '));
  return ix;
}
// Data/hora da exportação: tirada do nome (…_ddmmaaaa-hhmmss….csv) ou da data em que o arquivo foi salvo
function ordemArquivo(nome, alterado) {
  const m = /_(\d{2})(\d{2})(\d{4})-(\d{6})\d*\.csv$/i.exec(nome);
  if (m) return `${m[3]}-${m[2]}-${m[1]} ${m[4].slice(0, 2)}:${m[4].slice(2, 4)}:${m[4].slice(4, 6)}`;
  return (alterado || '').replace('T', ' ');
}

// Junta todos os relatórios (mais recente primeiro) e monta as visitas com a regra do On Time.
// Se o mesmo pedido está em mais de um relatório, vale o do mais recente.
function processar(arquivos) {
  const donos = new Map(); // chave do pedido -> índice do relatório que manda nele
  let fi = -1, g = null;

  const pedidosVistos = new Map(); // chave do pedido -> null (ignorado) ou { noPrazo, concluida, v }
  const skuMap = new Map();
  const ignSku = {}; IGNORAR_SKU_ATEND.forEach(s => ignSku[s] = 0);
  const motivoTexto = r => { const T = g(r, 'Motivo cancelamento'), U = g(r, 'Detalhes do Cancelamento');
    return T ? T + (U && !/não informado/i.test(U) ? ' — ' + U : '') : ''; };
  const motivoItem = (r, ped) => ped.naoEntregue ? ped.motivo
    : g(r, 'Situação atend. item') === 'FALTA' ? ['Falta de produto', 'FALTA no item (corte)']
    : ['Item anulado', motivoTexto(r) || 'ANULADO no item, sem motivo informado'];
  const parciais = [];
  const addSku = (r, chave, ped) => {
    if (ped.fat && g(r, 'Situação atend. item') === 'ATENDIDO') { ped.vRef.receita += numBR(g(r, 'Valor líquido item')); ped.vRef.hl += numBR(g(r, 'Volume hectolitro')); }
    const cod = g(r, 'Cód. produto') || '?';
    const k = chave + '|' + cod;
    const itemOk = !ped.naoEntregue && g(r, 'Situação atend. item') === 'ATENDIDO';   // In Full SKU: coluna BT; cancelado = falta
    if (skuMap.has(k)) {                       // mesmo produto repetido no pedido conta uma vez
      const s = skuMap.get(k); if (!itemOk && s.inFull) { s.inFull = false; s.motivo = motivoItem(r, ped); ped.vRef.itensFalta++; }
      return;
    }
    if (!itemOk) ped.vRef.itensFalta++;
    skuMap.set(k, { cod, desc: g(r, 'Desc. produto'), noPrazo: ped.noPrazo, inFull: itemOk, motivo: itemOk ? null : motivoItem(r, ped), pk: chave, pedido: ped.numero, buffer: ped.buffer, ignOT: ped.ignSku || ped.cancelado, concluida: ped.concluida, concIF: ped.concIF, vk: ped.v.chave,
      cliente: ped.v.cliente, clienteNome: ped.v.clienteNome, municipio: ped.v.municipio,
      ent: ped.v.ent, vendedor: ped.v.vendedor, unidade: ped.v.unidade, unidadeNome: ped.v.unidadeNome });
  };
  const ign = { 'REPOSICAO (coluna G)': 0, 'Setor 12 ou acima de 600 (coluna AO)': 0, 'Tipo movimento fora de VENDA/BONIFICACAO (coluna AI)': 0 };
  IGNORAR_SITUACAO.forEach(s => ign[s + ' (coluna H)'] = 0);
  const IGN_EXPURGO = 'Expurgados (cliente no dia)';
  if (expurgoMapa.size) ign[IGN_EXPURGO] = 0;
  for (const x of expurgoMapa.values()) { x.pedidos = 0; x.nome = ''; }
  const mapa = new Map();
  const usadosPorRelatorio = {};   // base do servidor: pedidos que vieram de cada relatório

  for (const arq of arquivos) {
  fi++; arq.usados = 0;
  const dataArquivo = (arq.ordem || '').slice(0, 10) || new Date().toISOString().slice(0, 10);
  const ix = indiceCab(arq.txt, arq.nome);
  g = (r, n) => (ix[n] !== undefined ? (r[ix[n]] || '') : '').trim();
  const ixRel = ix['Relatório OTIF'], ixExp = ix['Data exportação OTIF'];
  let dataExport = dataArquivo;
  const linhas = arq.txt.split(/\r?\n/);
  for (let i = 1; i < linhas.length; i++) {
    const l = linhas[i]; if (!l.trim()) continue;
    const r = splitLinha(l);
    const unidade = g(r, 'Cód. unidade venda'), numero = g(r, 'Número pedido');
    if (!unidade || !numero) continue;
    const chave = unidade + '|' + numero;
    if (donos.has(chave) && donos.get(chave) !== fi) continue; // pedido já veio de um relatório mais recente
    if (pedidosVistos.has(chave)) {             // CSV vem uma linha por item; o pedido se repete
      const ped = pedidosVistos.get(chave);
      if (ped) addSku(r, chave, ped);
      continue;
    }
    donos.set(chave, fi); arq.usados++;
    pedidosVistos.set(chave, null);
    if (ixRel !== undefined) {                 // base do servidor: data da exportação do relatório de origem
      const rel = r[ixRel] || ''; usadosPorRelatorio[rel] = (usadosPorRelatorio[rel] || 0) + 1;
      dataExport = r[ixExp] || dataArquivo;
    }

    if (g(r, 'Tipo pedido') !== 'ENTREGA') { if (g(r, 'Tipo pedido') === 'REPOSICAO') ign['REPOSICAO (coluna G)']++; continue; }
    const setor = parseInt(g(r, 'Cód. setor'), 10);
    if (setor === 12 || setor > 600) { ign['Setor 12 ou acima de 600 (coluna AO)']++; continue; }
    const movimento = g(r, 'Desc. tipo movimento');
    if (movimento !== 'VENDA' && movimento !== 'BONIFICACAO') { ign['Tipo movimento fora de VENDA/BONIFICACAO (coluna AI)']++; continue; }
    if (expurgoMapa.size) {                    // expurgo do administrador: cliente fora no dia (Data entrega)
      const ex = expurgoMapa.get(chaveExpurgo(unidade, g(r, 'Cód. cliente'), dataIso(g(r, 'Data entrega'))));
      if (ex) { ex.pedidos++; ex.nome = ex.nome || g(r, 'Nome fantasia') || g(r, 'Nome cliente'); ign[IGN_EXPURGO]++; continue; }
    }
    const situacao = g(r, 'Situação pedido');
    // CANCELADO / FATURADO_NF_CANCELADA / REJEITADO: fora do On Time, mas contam como falta no In Full
    const cancelado = IGNORAR_SITUACAO.has(situacao);
    if (cancelado) ign[situacao + ' (coluna H)']++;

    const idade = parseInt(g(r, 'Idade'), 10) || 0;
    const buffer = g(r, 'Tipo buffer');
    const noPrazo = idade === 0 && buffer !== 'PRESERVADO';
    const dataPedido = dataIso(g(r, 'Data entrada'));
    const itin = g(r, 'Itinerário');
    const cliente = g(r, 'Cód. cliente');
    const kv = [unidade, cliente, dataPedido, itin].join('|');

    let v = mapa.get(kv);
    if (!v) {
      v = { chave: kv, unidade, unidadeNome: g(r, 'Desc. unidade venda'), cliente,
        clienteNome: g(r, 'Nome fantasia') || g(r, 'Nome cliente'), municipio: normMun(g(r, 'Desc. município')),
        vendedor: (g(r, 'Cód. vendedor') + ' - ' + g(r, 'Nome vendedor')).replace(/^ - /, ''),
        dataPedido, mapa: itin, ent: null, pedidos: [], noPrazo: true, concluida: true,
        idadeMax: 0, buffers: new Set(), inFull: true, atend: new Set(), pedParc: 0, itensFalta: 0, nOT: 0, cancelados: [], concIF: true, receita: 0, hl: 0 };
      mapa.set(kv, v);
    }
    const e = dataIso(g(r, 'Data entrega'));
    // In Full: todo pedido de entrega que não foi entregue conta como falta
    //   cancelado/rejeitado, devolvido, ou ainda não entregue com a data de entrega já vencida na exportação
    const vencido = !cancelado && !CONCLUIDAS.has(situacao) && !!e && e < dataExport;
    const naoEntregue = cancelado || situacao === 'FATURADO_NF_DEVOLVIDA' || vencido;
    const concIF = cancelado || vencido || CONCLUIDAS.has(situacao);
    v.concIF = v.concIF && concIF;
    if (naoEntregue) v.cancelados.push(numero + ' (' + (vencido ? 'NÃO ENTREGUE - ' : '') + situacao + ')');
    const codNF = g(r, 'Motivo devol./cancel. NF');
    const motivo = !naoEntregue ? null
      : situacao === 'REJEITADO' ? ['Rejeitado', motivoTexto(r) || 'sem motivo informado']
      : situacao === 'CANCELADO' ? ['Cancelado', motivoTexto(r) || 'sem motivo informado']
      : situacao === 'FATURADO_NF_CANCELADA' ? ['NF cancelada', 'Motivo NF ' + (codNF || 'não informado')]
      : situacao === 'FATURADO_NF_DEVOLVIDA' ? ['Devolução', 'Motivo NF ' + (codNF || 'não informado')]
      : ['Não entregue (data vencida)', situacao];
    if (!v.falhas) v.falhas = [];
    if (motivo) v.falhas.push({ pedido: numero, mot: motivo });
    if (cancelado) {                           // só entra no In Full
      if (!v.nOT && e && (!v.ent || e > v.ent)) v.ent = e;
    } else {
      v.pedidos.push(numero);
      v.noPrazo = v.noPrazo && noPrazo;
      v.concluida = v.concluida && CONCLUIDAS.has(situacao);
      v.idadeMax = Math.max(v.idadeMax, idade);
      if (buffer) v.buffers.add(buffer);
      if (e && (!v.nOT || !v.ent || e > v.ent)) v.ent = e;
      v.nOT++;
    }
    const atendPed = g(r, 'Situação atend. pedido');
    const pedOk = !naoEntregue && atendPed === 'ATENDIDO';     // In Full PDV: coluna I
    v.inFull = v.inFull && pedOk; if (!pedOk && !naoEntregue) v.pedParc++; if (atendPed && !cancelado) v.atend.add(atendPed);
    const ped = { fat: situacao === 'ENTREGUE' && movimento === 'VENDA', noPrazo, buffer, concluida: cancelado || CONCLUIDAS.has(situacao), concIF, cancelado, naoEntregue, motivo, numero, v: { ...v, ent: e || v.ent }, vRef: v,
      ignSku: !cancelado && IGNORAR_SKU_ATEND.has(atendPed) };
    if (ped.ignSku) ignSku[atendPed]++;
    pedidosVistos.set(chave, ped);
    if (!naoEntregue && atendPed !== 'ATENDIDO') parciais.push({ pk: chave, v, numero });
    addSku(r, chave, ped);
  }
  }
  // motivo dos pedidos parciais: vem dos itens (FALTA tem prioridade sobre ANULADO)
  const pedMot = new Map();
  for (const s of skuMap.values()) if (!s.inFull && s.motivo) {
    const cur = pedMot.get(s.pk); if (!cur || (s.motivo[0] === 'Falta de produto' && cur[0] !== 'Falta de produto')) pedMot.set(s.pk, s.motivo);
  }
  for (const p of parciais) (p.v.falhas = p.v.falhas || []).push({ pedido: p.numero, mot: pedMot.get(p.pk) || ['Atendido parcial', 'ATENDIDO_PARCIAL sem item com falta identificado'] });
  // OTIF = no prazo e completo
  for (const v of mapa.values()) v.otif = v.noPrazo && v.inFull;
  for (const s of skuMap.values()) s.otif = s.noPrazo && s.inFull;
  return { visitas: [...mapa.values()], skus: [...skuMap.values()], ignorados: ign, ignSku, usadosPorRelatorio };
}

// ---------- carregar ----------
const ordenarBase = () => arquivosBase.sort((a, b) => b.ordem.localeCompare(a.ordem));
const descBase = () => {
  if (!arquivosBase.length) return '';
  const o = arquivosBase[0].ordem;
  return `${arquivosBase.length} relatório${arquivosBase.length > 1 ? 's' : ''} somado${arquivosBase.length > 1 ? 's' : ''} · atualizado em ${fmtData(o.slice(0, 10))} ${o.slice(11, 16)}`;
};
async function carregarTudo() {
  const r = await fetch(CFG.arquivos, { cache: 'no-store' });
  if (!r.ok) throw new Error();
  const lista = await r.json();
  await carregarExpurgos();
  if (!lista.length) { aviso('', 'Nenhum relatório na pasta ainda. Use a aba <b>Importar planilha</b> ou arraste o CSV aqui.'); mostrarDrop(); return; }
  aviso('', `Lendo ${lista.length} relatório(s)...`);
  arquivosBase = lista.map(a => ({ nome: a.nome, tamanho: a.tamanho, ordem: ordemArquivo(a.nome, a.alterado), usados: 0 }));
  ordenarBase();
  // Uma base só, já somada e compactada no servidor; o navegador reaproveita a cópia
  // que já tem (ETag) enquanto nenhum relatório entra ou sai da pasta.
  const resp = await fetch(CFG.base, { cache: 'no-cache' });
  if (!resp.ok) {
    let msg = ''; try { msg = (await resp.json()).erro || ''; } catch (e) {}
    throw new Error(msg || `não foi possível ler os relatórios (${resp.status})`);
  }
  baseServidor = { nome: 'base dos relatórios', ordem: arquivosBase[0].ordem, txt: await resp.text() };
  usarBase();
}
function usarBase() {
  const locais = arquivosBase.filter(a => a.txt);   // importados só nesta tela (sem servidor)
  const res = processar(baseServidor ? [...locais, baseServidor] : locais); clCache = null;
  if (baseServidor) arquivosBase.forEach(a => { if (!a.txt) a.usados = res.usadosPorRelatorio[a.nome] || 0; });
  diaSel = null; $('diaChip').classList.add('hidden'); ignoradosSku = res.ignSku; visitas = res.visitas; skus = res.skus; ignorados = res.ignorados;
  nomeArquivo = descBase();
  aviso('', '');
  $('drop').classList.add('hidden');
  $('conteudo').classList.remove('hidden');
  montarFiltros(); rota();
}
async function iniciar() {
  await carregarMetas(); clSalva = metas.cluster ? { ...metas.cluster } : null;
  try { await carregarTudo(); carregarRmd().catch(e => aviso('erro', 'RMD: ' + esc(e.message))); }
  catch (e) {
    if (e && e.message) aviso('erro', 'Erro: ' + esc(e.message)); else { aviso('', 'Aberto sem o servidor local: arraste o CSV abaixo.'); }
    mostrarDrop();
  }
}
function mostrarDrop() { $('drop').classList.remove('hidden'); }
const drop = $('drop'), input = $('arquivo');
drop.onclick = () => input.click();
input.onchange = () => { const f = input.files[0]; input.value = ''; if (f) lerArquivo(f); };
['dragenter', 'dragover'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.add('over'); }));
['dragleave', 'drop'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.remove('over'); }));
drop.addEventListener('drop', e => e.dataTransfer.files[0] && lerArquivo(e.dataTransfer.files[0]));
async function lerArquivo(f) {
  try {
    if (/\.xlsx$/i.test(f.name)) return importarRmd(f);
    if (!/\.csv$/i.test(f.name)) throw new Error('escolha o .csv exportado do Promax (consulta-pedidos) ou o .xlsx do RMD.');
    const buf = await f.arrayBuffer(), txt = decodificar(buf);
    indiceCab(txt, f.name);              // confere as colunas antes de salvar
    let nome = f.name, salvo = false;
    try {                                // com o servidor local, salva na pasta e soma com os demais
      const destino = /^consulta-pedidos/i.test(f.name) ? f.name : 'consulta-pedidos_' + f.name;
      const existe = arquivosBase.some(a => a.nome === destino);
      if (!existe || confirm(`Já existe "${destino}" na pasta. Substituir pelo arquivo importado?`)) {
        const r = await fetch(CFG.importar + '?nome=' + encodeURIComponent(f.name), { method: 'POST', headers: hdrPost(), body: buf });
        if (r.ok) { nome = (await r.json()).nome; salvo = true; }
      } else return;
    } catch (e) {}
    if (salvo) await carregarTudo();
    else {                               // sem servidor: soma só nesta tela
      arquivosBase = arquivosBase.filter(a => a.nome !== nome);
      arquivosBase.push({ nome, tamanho: f.size, ordem: ordemArquivo(nome, new Date().toISOString().slice(0, 19)), txt });
      ordenarBase(); usarBase();
    }
    const arq = arquivosBase.find(a => a.nome === nome);
    aviso('', `Planilha <b>${esc(nome)}</b> importada${salvo ? ' e salva na pasta' : ' (só nesta tela; abra pelo servidor local para salvar)'}. ` +
      `${fmtInt(arq ? arq.usados : 0)} pedidos vieram dela; a base agora soma ${arquivosBase.length} relatório(s).`);
    if (viewAtual() === 'importar') location.hash = '#ontime';
  } catch (e) { aviso('erro', 'Erro ao importar: ' + esc(e.message)); }
}
$('btnImportar').onclick = () => input.click();

// ---------- filtros ----------
function montarFiltros() {
  const datas = visitas.map(v => v.ent).filter(Boolean).sort();
  $('fDe').value = datas[0] || ''; $('fAte').value = datas[datas.length - 1] || '';
  periodoBase = [$('fDe').value, $('fAte').value];
  const MESES = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
  const meses = [...new Set(datas.map(d => d.slice(0, 7)))].sort().reverse();
  $('fMes').innerHTML = '<option value="">Todos</option>' + meses.map(ym => `<option value="${ym}">${MESES[+ym.slice(5, 7) - 1]}/${ym.slice(0, 4)}</option>`).join('') +
    '<option value="custom" hidden>Personalizado</option>';
  $('fMes').value = '';
  const uniq = f => [...new Set(visitas.map(f).filter(Boolean))].sort((a, b) => a.localeCompare(b, 'pt-BR'));
  const sel = (el, vals, todos) => { el.innerHTML = `<option value="">${todos}</option>` + vals.map(x => `<option>${esc(x)}</option>`).join(''); };
  sel($('fUnidade'), uniq(v => v.unidade + ' - ' + v.unidadeNome), 'Todas');
  sel($('fVendedor'), uniq(v => v.vendedor), 'Todos');
  sel($('fCluster'), [...CLUSTERS, SEM_CL], 'Todos');
}
['fDe', 'fAte', 'fUnidade', 'fVendedor', 'fCluster'].forEach(id => $(id).addEventListener('input', () => renderAtual()));
// Filtro por mês: preenche De/Até com o mês inteiro; mexer nas datas à mão vira "Personalizado"
let periodoBase = ['', ''];
const fimDoMes = ym => { const [y, m] = ym.split('-').map(Number); return new Date(Date.UTC(y, m, 0)).toISOString().slice(0, 10); };
$('fMes').addEventListener('input', () => {
  const ym = $('fMes').value; if (ym === 'custom') return;
  [$('fDe').value, $('fAte').value] = ym ? [ym + '-01', fimDoMes(ym)] : periodoBase;
  if (diaSel && (diaSel < $('fDe').value || diaSel > $('fAte').value)) { diaSel = null; $('diaChip').classList.add('hidden'); }
  renderAtual();
});
['fDe', 'fAte'].forEach(id => $(id).addEventListener('input', () => {
  const de = $('fDe').value, ate = $('fAte').value, ym = de.slice(0, 7);
  $('fMes').value = de === periodoBase[0] && ate === periodoBase[1] ? '' : de.slice(8) === '01' && ate === fimDoMes(ym) && [...$('fMes').options].some(o => o.value === ym) ? ym : 'custom';
}));
$('busca').addEventListener('input', () => renderFora());
$('btnLimpar').onclick = () => { diaSel = null; $('diaChip').classList.add('hidden'); montarFiltros(); renderAtual(); };
['fDe', 'fAte'].forEach(id => $(id).addEventListener('change', () => { if (diaSel && (diaSel < $('fDe').value || diaSel > $('fAte').value)) escolherDia(diaSel); }));
const meta = () => metaDe(famPdv().meta, false);
const metaSku = () => metaDe(famSku().meta, true);

let diaSel = null; // dia clicado no gráfico/tabela (aaaa-mm-dd) ou null
function filtradas(ignorarDia = false) {
  const de = $('fDe').value, ate = $('fAte').value, un = $('fUnidade').value, ve = $('fVendedor').value, okCl = filtroCluster();
  const ot = campo() === 'noPrazo';  // visitas só com pedidos cancelados existem apenas no In Full
  return visitas.filter(v => (!ot || v.nOT > 0) && (ignorarDia || !diaSel || v.ent === diaSel) && (!de || (v.ent && v.ent >= de)) && (!ate || (v.ent && v.ent <= ate)) &&
    (!un || (v.unidade + ' - ' + v.unidadeNome) === un) && (!ve || v.vendedor === ve) && okCl(v));
}
function indicadores(lista) {
  let n = 0, ok = 0, pend = 0;
  const c = campo();
  for (const v of lista) { if (!v[cf()]) { pend++; continue; } n++; ok += v[c]; }
  return { n, ok, fora: n - ok, pend, p: ok / n };
}
function agrupar(lista, f) {
  const m = new Map();
  for (const v of lista) { const k = f(v) || '(vazio)'; if (!m.has(k)) m.set(k, []); m.get(k).push(v); }
  return [...m].map(([k, l]) => ({ chave: k, ...indicadores(l) })).filter(x => x.n > 0);
}

function periodoTexto() {
  return diaSel ? `dia ${fmtData(diaSel)}` : `entregas de ${fmtData($('fDe').value)} a ${fmtData($('fAte').value)}`;
}
function escolherDia(iso) {
  diaSel = diaSel === iso ? null : iso;
  const chip = $('diaChip');
  chip.classList.toggle('hidden', !diaSel);
  if (diaSel) chip.innerHTML = `<span>Mostrando só o dia <b>${fmtData(diaSel)}</b>. Indicadores, tabelas e listas abaixo são deste dia.</span><button id="btnPeriodo">Ver período inteiro</button>`;
  if (diaSel) $('btnPeriodo').onclick = () => escolherDia(diaSel);
  renderAtual();
}
// ---------- render ----------
let foraAtuais = [];
function render() {
  const lista = filtradas(), I = indicadores(lista), M = meta();
  const comps = componentesOTIF(false);
  $('heroSub').textContent = `${nomeArquivo} · ${periodoTexto()}`;
  const c = campo(), P = pal();
  const conc = lista.filter(v => v[cf()] && !v[c]);
  const detFora = c === 'otif'
    ? `${fmtInt(conc.filter(v => !v.noPrazo && v.inFull).length)} só prazo · ${fmtInt(conc.filter(v => v.noPrazo && !v.inFull).length)} só falta · ${fmtInt(conc.filter(v => !v.noPrazo && !v.inFull).length)} prazo + falta`
    : c === 'noPrazo'
    ? `${fmtInt(conc.filter(v => v.buffers.has('REPROGRAMADO') && !v.buffers.has('PRESERVADO')).length)} reprogramadas · ${fmtInt(conc.filter(v => v.buffers.has('PRESERVADO')).length)} com preservado`
    : `${fmtInt(conc.reduce((s, v) => s + v.pedParc, 0))} pedidos parciais · ${fmtInt(conc.reduce((s, v) => s + v.cancelados.length, 0))} não entregues · ${fmtInt(conc.reduce((s, v) => s + v.itensFalta, 0))} SKUs com falta`;
  const pedidos = lista.filter(v => v[cf()]).reduce((s, v) => s + v.pedidos.length, 0);
  const st = I.p >= M ? `<span class="status ok">▲ na meta</span>` : `<span class="status bad">▼ abaixo da meta</span>`;
  $('kpis').innerHTML = `
    <div class="card kpi dest"><div class="lbl">${ctx().nome}</div><div class="val">${fmtPct(I.p)}</div>
      <div class="det">${fmtInt(I.ok)} de ${fmtInt(I.n)} visitas · meta ${fmtPct(M)} · ${isFinite(I.p) ? st : ''}</div></div>
    ${cardsComp(comps, 'visitas')}
    <div class="card kpi"><div class="lbl">${P.okVis}</div><div class="val">${fmtInt(I.ok)}</div><div class="det">${fmtInt(pedidos)} pedidos nas visitas concluídas</div></div>
    <div class="card kpi"><div class="lbl">${P.ForaW}</div><div class="val">${fmtInt(I.fora)}</div><div class="det">${detFora}</div></div>
    <div class="card kpi"><div class="lbl">Pendentes</div><div class="val">${fmtInt(I.pend)}</div><div class="det">em rota / faturadas, fora da conta</div></div>`;

  const dias = agrupar(filtradas(true), v => v.ent).sort((a, b) => a.chave.localeCompare(b.chave));
  grafico($('chartDia'), dias, M, comps);
  tabela($('tDia'), dias.map(d => ({ ...d, rotulo: fmtData(d.chave) })), 'Data', false, M);
  tabela($('tVendedor'), agrupar(lista, v => v.vendedor), 'Vendedor', true, M);
  tabela($('tMunicipio'), agrupar(lista, v => v.municipio), 'Município', true, M);
  foraAtuais = conc.sort((a, b) => (a.ent || '').localeCompare(b.ent || '') || a.chave.localeCompare(b.chave));
  renderFora();
  $('resumoIgnorados').innerHTML = 'Pedidos ignorados neste relatório: ' +
    Object.entries(ignorados).map(([k, v]) => `${esc(k)} <b>${fmtInt(v)}</b>`).join(' · ');
  renderRanking(); renderMotivos();
}

function grafico(box, dias, M, extras = []) {
  if (!dias.length) { box.innerHTML = '<p class="sub">Sem visitas concluídas no filtro.</p>'; return; }
  const W = 900, H = 260, pl = 44, pr = 64, pt = 22, pb = 30, n = dias.length;
  const ex = extras.map(e => ({ ...e, m: new Map(e.dias.map(d => [d.chave, d])) }));
  let lo = Math.min(...dias.map(d => d.p), M, ...ex.flatMap(e => dias.map(d => e.m.get(d.chave)).filter(Boolean).map(d => d.p))) - 0.02; lo = Math.max(0, Math.floor(lo * 50) / 50);
  const hi = 1, x = i => n === 1 ? (pl + W - pr) / 2 : pl + i * (W - pl - pr) / (n - 1), y = v => pt + (hi - v) / (hi - lo) * (H - pt - pb);
  const passo = (hi - lo) > 0.3 ? 0.1 : (hi - lo) > 0.12 ? 0.05 : 0.02;
  let s = `<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="${ctx().nome} por dia">`;
  for (let t = hi; t >= lo - 1e-9; t -= passo) s += `<line x1="${pl}" x2="${W - pr}" y1="${y(t)}" y2="${y(t)}" stroke="${css('--grid')}"/>
    <text x="${pl - 6}" y="${y(t) + 4}" text-anchor="end" font-size="11" fill="${css('--muted')}">${Math.round(t * 100)}%</text>`;
  if (M >= lo && M <= hi) s += `<line x1="${pl}" x2="${W - pr}" y1="${y(M)}" y2="${y(M)}" stroke="${css('--meta')}" stroke-dasharray="5 4" stroke-width="1.5"/>
    <text x="${W - pr + 6}" y="${y(M) + 4}" font-size="11" fill="${css('--text2')}">meta ${fmtPct(M)}</text>`;
  const pl2 = Math.ceil(n / 14);
  dias.forEach((d, i) => { if (i % pl2 === 0 || i === n - 1) s += `<text x="${x(i)}" y="${H - 8}" text-anchor="middle" font-size="11" fill="${css('--muted')}">${d.chave.slice(8, 10)}/${d.chave.slice(5, 7)}</text>`; });
  for (const e of ex) {
    const pts = dias.map((d, i) => [i, e.m.get(d.chave)]).filter(([, d]) => d);
    if (pts.length > 1) s += `<polyline points="${pts.map(([i, d]) => `${x(i)},${y(d.p)}`).join(' ')}" fill="none" stroke="${e.cor}" stroke-width="1.75" stroke-linejoin="round"/>`;
    pts.forEach(([i, d]) => s += `<circle cx="${x(i)}" cy="${y(d.p)}" r="3" fill="${e.cor}" stroke="${css('--surface')}" stroke-width="1.5"/>`);
  }
  if (n > 1) s += `<polyline points="${dias.map((d, i) => `${x(i)},${y(d.p)}`).join(' ')}" fill="none" stroke="${css('--series')}" stroke-width="2.5" stroke-linejoin="round"/>`;
  dias.forEach((d, i) => s += d.chave === diaSel
    ? `<circle cx="${x(i)}" cy="${y(d.p)}" r="9" fill="none" stroke="${css('--accent')}" stroke-width="3"/><circle cx="${x(i)}" cy="${y(d.p)}" r="5" fill="${css('--series')}"/>`
    : `<circle cx="${x(i)}" cy="${y(d.p)}" r="4.5" fill="${css('--series')}" stroke="${css('--surface')}" stroke-width="2"/>`);
  const iPior = dias.reduce((a, d, i) => d.p < dias[a].p ? i : a, 0);
  for (const i of new Set([iPior, n - 1])) s += `<text x="${x(i)}" y="${y(dias[i].p) - 10}" text-anchor="${i === n - 1 && n > 1 ? 'end' : 'middle'}" font-size="12" font-weight="600" fill="${css('--text')}">${fmtPct(dias[i].p)}</text>`;
  const larg = n === 1 ? W - pl - pr : (W - pl - pr) / (n - 1);
  dias.forEach((d, i) => s += `<rect data-i="${i}" x="${x(i) - larg / 2}" y="${pt}" width="${larg}" height="${H - pt - pb}" fill="transparent"/>`);
  s += `<line class="cross" x1="0" x2="0" y1="${pt}" y2="${H - pb}" stroke="${css('--muted')}" opacity="0"/></svg><div class="tip"></div>`;
  const leg = ex.length ? `<div class="legenda"><span><i style="background:${css('--series')}"></i>${ctx().nome}</span>${ex.map(e => `<span><i style="background:${e.cor}"></i>${e.nome}</span>`).join('')}</div>` : '';
  box.innerHTML = leg + s;
  const svg = box.querySelector('svg'), tip = box.querySelector('.tip'), cross = svg.querySelector('.cross');
  svg.querySelectorAll('rect[data-i]').forEach(r => {
    r.addEventListener('mouseenter', () => {
      const i = +r.dataset.i, d = dias[i], k = svg.clientWidth / W;
      cross.setAttribute('x1', x(i)); cross.setAttribute('x2', x(i)); cross.setAttribute('opacity', '0.6');
      tip.innerHTML = `<b>${fmtData(d.chave)}</b><br>${ctx().nome} ${fmtPct(d.p)}<br>${fmtInt(d.ok)} de ${fmtInt(d.n)} ${ctx().sku ? 'SKUs' : 'visitas'} · ${fmtInt(d.fora)} ${pal().foraW}<br>${ex.map(e => { const q = e.m.get(d.chave); return q ? `${e.nome} ${fmtPct(q.p)}<br>` : ''; }).join('')}<i>${d.chave === diaSel ? 'clique para voltar ao período' : 'clique para ver este dia'}</i>`;
      tip.style.left = Math.min(Math.max(x(i) * k, 100), svg.clientWidth - 100) + 'px'; tip.style.top = y(d.p) * k + 'px'; tip.style.opacity = 1;
    });
    r.addEventListener('mouseleave', () => { tip.style.opacity = 0; cross.setAttribute('opacity', '0'); });
    r.addEventListener('click', () => escolherDia(dias[+r.dataset.i].chave));
  });
}

// ---------- baixar o gráfico por dia como imagem PNG ----------
const subtituloImagem = () => [periodoTexto(), ...[['Unidade', 'fUnidade'], ['Vendedor', 'fVendedor'], ['Cluster', 'fCluster']]
  .filter(([, f]) => $(f) && $(f).value).map(([r, f]) => `${r}: ${$(f).selectedOptions[0].textContent}`)].join(' · ');
const salvarCanvas = (c, nome) => c.toBlob(b => {
  const a = document.createElement('a'); a.href = URL.createObjectURL(b);
  a.download = nome.replace(/[\/:*?"<>|]/g, '') + '.png'; a.click(); setTimeout(() => URL.revokeObjectURL(a.href), 1000);
}, 'image/png');
// Indicadores (cartões): desenha cada cartão e cada palavra na posição em que aparecem na tela
function baixarKpis(id) {
  const box = $(id), cards = [...box.children].filter(c => c.offsetWidth);
  if (!cards.length) { alert('Sem indicadores para baixar neste filtro.'); return; }
  const R = box.getBoundingClientRect(), pad = 20, topo = 58, k = 2;
  const c = document.createElement('canvas'); c.width = (R.width + 2 * pad) * k; c.height = (R.height + topo + pad) * k;
  const g = c.getContext('2d'); g.scale(k, k);
  const fonte = getComputedStyle(document.body).fontFamily;
  g.fillStyle = css('--bg'); g.fillRect(0, 0, c.width, c.height);
  g.textBaseline = 'alphabetic';
  g.fillStyle = css('--text'); g.font = `700 16px ${fonte}`; g.fillText(`${ctx().nome} · indicadores`, pad, 28);
  g.fillStyle = css('--muted'); g.font = `12px ${fonte}`; g.fillText(subtituloImagem(), pad, 46);
  const ox = pad - R.left, oy = topo - R.top;
  for (const card of cards) {
    const r = card.getBoundingClientRect(), st = getComputedStyle(card), rad = parseFloat(st.borderTopLeftRadius) || 0;
    const bx = r.left + ox, by = r.top + oy, bt = parseFloat(st.borderTopWidth) || 0;
    g.save(); g.beginPath(); g.roundRect(bx, by, r.width, r.height, rad); g.clip();
    g.fillStyle = st.backgroundColor; g.fillRect(bx, by, r.width, r.height);
    if (bt) { g.fillStyle = st.borderTopColor; g.fillRect(bx, by, r.width, bt); }
    g.restore();
    g.beginPath(); g.roundRect(bx + .5, by + .5, r.width - 1, r.height - 1, rad); g.strokeStyle = st.borderLeftColor; g.lineWidth = 1; g.stroke();
    const tw = document.createTreeWalker(card, NodeFilter.SHOW_TEXT);
    for (let n; (n = tw.nextNode());) {
      const ps = getComputedStyle(n.parentElement);
      if (ps.visibility === 'hidden' || ps.display === 'none') continue;
      g.font = `${ps.fontWeight} ${ps.fontSize} ${ps.fontFamily}`; g.fillStyle = ps.color;
      if ('letterSpacing' in g) g.letterSpacing = ps.letterSpacing === 'normal' ? '0px' : ps.letterSpacing;
      const fs = parseFloat(ps.fontSize);
      for (const m of n.data.matchAll(/\S+/g)) {
        const rg = document.createRange(); rg.setStart(n, m.index); rg.setEnd(n, m.index + m[0].length);
        const q = rg.getClientRects()[0]; if (!q || !q.width) continue;
        const t = ps.textTransform === 'uppercase' ? m[0].toUpperCase() : m[0];
        g.fillText(t, q.left + ox, q.top + oy + (q.height + fs * 0.72) / 2);
      }
    }
    if ('letterSpacing' in g) g.letterSpacing = '0px';
  }
  salvarCanvas(c, `${ctx().nome} indicadores ${diaSel || `${$('fDe').value}_a_${$('fAte').value}`}`);
}
// Qualquer bloco da tela (ranking de motivos, ranking): fundos, bordas e textos na posição em que aparecem
function baixarElemento(id) {
  const el = $(id);
  if (!el || !el.offsetWidth) return;
  el.classList.add('capturando');
  try {
    const R = el.getBoundingClientRect(), pad = 20, topo = 34, k = 2;
    const c = document.createElement('canvas'); c.width = Math.ceil(R.width + 2 * pad) * k; c.height = Math.ceil(R.height + topo + pad) * k;
    const g = c.getContext('2d'); g.scale(k, k);
    const fonte = getComputedStyle(document.body).fontFamily, ox = pad - R.left, oy = topo - R.top;
    g.fillStyle = css('--bg'); g.fillRect(0, 0, c.width, c.height);
    g.fillStyle = css('--muted'); g.font = `12px ${fonte}`; g.textBaseline = 'alphabetic'; g.fillText(subtituloImagem(), pad, 22);
    const transp = cor => !cor || cor === 'transparent' || /rgba\([^)]*,\s*0\)$/.test(cor);
    const clipDe = no => { // recorte pelos ancestrais com overflow escondido
      let x1 = -1e9, y1 = -1e9, x2 = 1e9, y2 = 1e9;
      for (let a = no.parentElement; a && a !== el.parentElement; a = a.parentElement) {
        const o = getComputedStyle(a); if (o.overflowX === 'visible' && o.overflowY === 'visible') continue;
        const q = a.getBoundingClientRect(); x1 = Math.max(x1, q.left); y1 = Math.max(y1, q.top); x2 = Math.min(x2, q.right); y2 = Math.min(y2, q.bottom);
      }
      return [x1, y1, x2, y2];
    };
    const visivel = e => { for (let a = e; a && a !== el.parentElement; a = a.parentElement) { const o = getComputedStyle(a); if (o.display === 'none' || o.visibility === 'hidden') return false; } return true; };
    const tw = document.createTreeWalker(el, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT);
    for (let n = el; n; n = tw.nextNode()) {
      if (n.nodeType === 1) {
        const st = getComputedStyle(n); if (st.display === 'none' || st.visibility === 'hidden' || !visivel(n)) continue;
        const r = n.getBoundingClientRect(); if (!r.width || !r.height) continue;
        const [cx1, cy1, cx2, cy2] = clipDe(n);
        g.save(); g.beginPath(); g.rect(cx1 + ox, cy1 + oy, cx2 - cx1, cy2 - cy1); g.clip();
        const bx = r.left + ox, by = r.top + oy, rad = st.borderTopLeftRadius.endsWith('%') ? Math.min(r.width, r.height) / 2 : parseFloat(st.borderTopLeftRadius) || 0;
        g.beginPath(); g.roundRect(bx, by, r.width, r.height, rad); g.save(); g.clip();
        if (!transp(st.backgroundColor)) { g.fillStyle = st.backgroundColor; g.fillRect(bx, by, r.width, r.height); }
        const lados = [['Top', (w) => [bx, by, r.width, w]], ['Bottom', (w) => [bx, by + r.height - w, r.width, w]], ['Left', (w) => [bx, by, w, r.height]], ['Right', (w) => [bx + r.width - w, by, w, r.height]]];
        for (const [l, f] of lados) { const w = parseFloat(st[`border${l}Width`]), cor = st[`border${l}Color`]; if (w && !transp(cor) && st[`border${l}Style`] !== 'none') { g.fillStyle = cor; g.fillRect(...f(w)); } }
        g.restore(); g.restore();
      } else {
        const p = n.parentElement, ps = getComputedStyle(p); if (!n.data.trim() || !visivel(p)) continue;
        const [cx1, , cx2] = clipDe(n), fs = parseFloat(ps.fontSize);
        g.font = `${ps.fontStyle} ${ps.fontWeight} ${ps.fontSize} ${ps.fontFamily}`; g.fillStyle = ps.color;
        if ('letterSpacing' in g) g.letterSpacing = ps.letterSpacing === 'normal' ? '0px' : ps.letterSpacing;
        let cortou = false, ult = null;
        for (const m of n.data.matchAll(/\S+/g)) {
          const rg = document.createRange(); rg.setStart(n, m.index); rg.setEnd(n, m.index + m[0].length);
          const q = rg.getClientRects()[0]; if (!q || !q.width) continue;
          if (q.right > cx2 + 1 || q.left < cx1 - 1) { cortou = true; continue; }
          const t = ps.textTransform === 'uppercase' ? m[0].toUpperCase() : m[0];
          g.fillText(t, q.left + ox, q.top + oy + (q.height + fs * 0.72) / 2); ult = q;
        }
        if (cortou && ult) g.fillText('…', ult.right + ox + 2, ult.top + oy + (ult.height + fs * 0.72) / 2);
        if ('letterSpacing' in g) g.letterSpacing = '0px';
      }
    }
    const tit = (el.querySelector('h2') || {}).textContent || id;
    salvarCanvas(c, `${tit} ${diaSel || `${$('fDe').value}_a_${$('fAte').value}`}`);
  } finally { el.classList.remove('capturando'); }
}
document.querySelectorAll('[data-img-el]').forEach(b => b.addEventListener('click', () => baixarElemento(b.dataset.imgEl)));
document.querySelectorAll('[data-img-kpi]').forEach(b => b.addEventListener('click', () => baixarKpis(b.dataset.imgKpi)));
function baixarGrafico(id) {
  const box = $(id), svg = box.querySelector('svg');
  if (!svg) { alert('Sem gráfico para baixar neste filtro.'); return; }
  const W = 900, H = 260, topo = 78, fonte = 'Segoe UI, Arial, sans-serif';
  const e = t => String(t).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  const cl = svg.cloneNode(true);
  cl.querySelectorAll('rect[data-i], line.cross').forEach(n => n.remove());
  const sub = subtituloImagem();
  let leg = '', lx = 44;
  box.querySelectorAll('.legenda span').forEach(sp => {
    const cor = sp.querySelector('i').style.background, t = sp.textContent.trim();
    leg += `<rect x="${lx}" y="${topo - 16}" width="14" height="3" rx="1.5" fill="${cor}"/><text x="${lx + 20}" y="${topo - 11}" font-size="12" fill="${css('--text2')}">${e(t)}</text>`;
    lx += 34 + t.length * 6.5;
  });
  const out = `<svg xmlns="http://www.w3.org/2000/svg" width="${W + 40}" height="${H + topo}" viewBox="0 0 ${W + 40} ${H + topo}" font-family="${fonte}">
    <rect width="100%" height="100%" fill="${css('--surface') || '#fff'}"/>
    <text x="44" y="24" font-size="16" font-weight="700" fill="${css('--text')}">${e(ctx().nome)} por dia de entrega</text>
    <text x="44" y="44" font-size="12" fill="${css('--muted')}">${e(sub)}</text>${leg}
    <g transform="translate(0 ${topo})">${cl.innerHTML}</g></svg>`;
  const img = new Image(), esc2 = 2;
  img.onload = () => {
    const c = document.createElement('canvas'); c.width = (W + 40) * esc2; c.height = (H + topo) * esc2;
    const g = c.getContext('2d'); g.scale(esc2, esc2); g.drawImage(img, 0, 0);
    c.toBlob(b => {
      const a = document.createElement('a'); a.href = URL.createObjectURL(b);
      const per = diaSel || `${$('fDe').value}_a_${$('fAte').value}`;
      a.download = `${ctx().nome} por dia ${per}.png`.replace(/[\/:*?"<>|]/g, ''); a.click();
      setTimeout(() => URL.revokeObjectURL(a.href), 1000);
    }, 'image/png');
  };
  img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(out);
}
document.querySelectorAll('[data-img]').forEach(b => b.addEventListener('click', () => baixarGrafico(b.dataset.img)));

// ---------- janela de impactos (clique em cliente, produto ou vendedor) ----------
const cliqueLinha = new Map([
  ['tVendedor', ch => abrirImpacto('vendedor', ch)],
  ['tSkuVendedor', ch => abrirImpacto('vendedor', ch)],
  ['tMunicipio', ch => abrirImpacto('municipio', ch)],
  ['tSkuMunicipio', ch => abrirImpacto('municipio', ch)]
]);
let pilhaImp = [], tabelasImp = {};
const exportarCsv = (nomeArq, cols, linhas) => {
  const q = v => /[;"\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v;
  const txt = '﻿' + [cols.map(c => c[0]).join(';')].concat(linhas.map(l => cols.map(([, f]) => q(String(f(l) ?? ''))).join(';'))).join('\r\n');
  const a = document.createElement('a');
  a.href = URL.createObjectURL(new Blob([txt], { type: 'text/csv;charset=utf-8' }));
  a.download = nomeArq.replace(/[\\/:*?"<>|]/g, '') + '.csv'; a.click(); setTimeout(() => URL.revokeObjectURL(a.href), 1000);
};
function agrupaImp(lista, chaveFn, infoFn) {
  const m = new Map();
  for (const x of lista) {
    if (!x[cf()]) continue;
    const k = chaveFn(x); let g = m.get(k);
    if (!g) { g = { chave: k, ...infoFn(x), n: 0, ok: 0 }; m.set(k, g); }
    g.n++; g.ok += x[campo()];
  }
  return [...m.values()].map(g => ({ ...g, fora: g.n - g.ok, p: g.ok / g.n })).sort((a, b) => b.fora - a.fora || a.p - b.p || b.n - a.n);
}
function abrirImpacto(tipo, chave, voltar = false) {
  if (!voltar) { if ($('modal').classList.contains('hidden')) pilhaImp = []; pilhaImp.push([tipo, chave]); }
  const vis = filtradas(), sk = skusFiltrados(), TP = indicadores(vis), TS = indicadoresSku(sk);
  const filtro = { cliente: x => x.cliente === chave, vendedor: x => x.vendedor === chave, produto: x => x.cod === chave, municipio: x => x.municipio === chave, cluster: x => clusterDe(x) === chave }[tipo];
  const eSk = sk.filter(filtro);
  const eVis = tipo === 'produto' ? [] : vis.filter(filtro);
  const P = indicadores(eVis), Q = indicadoresSku(eSk), Mp = meta(), Ms = metaSku();
  const ex = eSk[0] || eVis[0] || {};
  const titulo = tipo === 'cliente' ? `${chave} - ${ex.clienteNome || ''}` : tipo === 'produto' ? `${chave} - ${ex.desc || ''}` : chave;
  const rot = { cliente: 'Cliente', produto: 'Produto', vendedor: 'Vendedor', municipio: 'Município', cluster: 'Cluster de clientes' }[tipo];
  $('mTitulo').textContent = titulo;
  $('mSub').textContent = `${rot}${tipo === 'cliente' && ex.municipio ? ' · ' + ex.municipio : ''}${tipo === 'cliente' && ex.vendedor ? ' · vendedor ' + ex.vendedor : ''} · ${periodoTexto()}`;
  $('mVoltar').classList.toggle('hidden', pilhaImp.length < 2);

  const cor = (p, M) => isFinite(p) && p < M ? 'bad-t' : '';
  const card = (lbl, val, det, cls = '') => `<div class="card kpi${cls}"><div class="lbl">${lbl}</div><div class="val">${val}</div><div class="det">${det}</div></div>`;
  let kpis = '';
  const c = campo(), PL = pal();
  if (tipo !== 'produto') kpis += card(famPdv().nome + ' PDV', `<span class="${cor(P.p, Mp)}">${fmtPct(P.p)}</span>`, `${fmtInt(P.ok)} de ${fmtInt(P.n)} visitas · meta ${fmtPct(Mp)}`, ' dest') +
    card('Impacto no PDV', P.fora ? '−' + fmtPP(P.fora / TP.n) : '0', `${fmtInt(P.fora)} visitas ${PL.foraW} · ${fmtPct(P.fora / (TP.fora || 1))} das falhas<br>sem elas o geral iria de ${fmtPct(TP.p)} para <b>${fmtPct((TP.ok + P.fora) / TP.n)}</b>`);
  kpis += card(famSku().nome, `<span class="${cor(Q.p, Ms)}">${fmtPct(Q.p)}</span>`, `${fmtInt(Q.ok)} de ${fmtInt(Q.n)} SKUs · meta ${fmtPct(Ms)}`, tipo === 'produto' ? ' dest' : '') +
    card('Impacto no SKU', Q.fora ? '−' + fmtPP(Q.fora / TS.n) : '0', `${fmtInt(Q.fora)} SKUs ${PL.foraW} · ${fmtPct(Q.fora / (TS.fora || 1))} das falhas<br>sem eles o geral iria de ${fmtPct(TS.p)} para <b>${fmtPct((TS.ok + Q.fora) / TS.n)}</b>`);

  // dias com falha
  const dias = new Map();
  (tipo === 'produto' ? eSk : eVis).filter(x => x[cf()] && !x[c]).forEach(x => dias.set(x.ent, (dias.get(x.ent) || 0) + 1));
  const chips = [...dias].sort((a, b) => a[0].localeCompare(b[0])).map(([d, n]) => `<span class="chip">${fmtData(d).slice(0, 5)} <b>${n}</b></span>`).join('');

  // tabelas
  const skFora = new Map(); eSk.filter(s => s[cf()] && !s[c]).forEach(s => skFora.set(s.vk, (skFora.get(s.vk) || 0) + 1));
  const visFora = eVis.filter(v => v[cf()] && !v[c]).sort((a, b) => (a.ent || '').localeCompare(b.ent || ''));
  const T = {};
  const colPct = (M) => [PL.base, x => fmtPct(x.p), 1, x => cor(x.p, M)];
  if (tipo !== 'produto') T.visitas = { titulo: 'Visitas ' + PL.foraW, linhas: visFora, clique: tipo !== 'cliente' ? x => ['cliente', x.cliente] : null, cols: [
    ['Data entrega', v => fmtData(v.ent)], ['Data pedido', v => fmtData(v.dataPedido)], ...(tipo !== 'cliente' ? [['Cliente', v => v.cliente + ' - ' + v.clienteNome]] : []), ...(tipo === 'municipio' || tipo === 'cluster' ? [['Vendedor', v => v.vendedor]] : []),
    ['Mapa', v => v.mapa], ['Pedidos', v => v.pedidos.join(', ')],
    ...colsDetVis(c),
    [PL.skFora, v => fmtInt(skFora.get(v.chave) || 0), 1]] };
  if (tipo !== 'cliente') T.clientes = { titulo: 'Clientes impactados', clique: x => ['cliente', x.chave],
    linhas: agrupaImp(eSk, s => s.cliente, s => ({ nome: s.clienteNome, municipio: s.municipio })).filter(x => x.fora > 0), cols: [
    ['Cliente', x => x.chave + ' - ' + x.nome], ['Município', x => x.municipio], ['SKUs', x => fmtInt(x.n), 1], [PL.skFora, x => fmtInt(x.fora), 1], colPct(Ms)] };
  if (tipo !== 'produto') T.produtos = { titulo: 'Produtos impactados', clique: x => ['produto', x.chave],
    linhas: agrupaImp(eSk, s => s.cod, s => ({ nome: s.desc })).filter(x => x.fora > 0), cols: [
    ['Produto', x => x.chave + ' - ' + x.nome], ['SKUs', x => fmtInt(x.n), 1], [PL.skFora, x => fmtInt(x.fora), 1], colPct(Ms)] };
  if (tipo === 'produto' || tipo === 'municipio' || tipo === 'cluster') T.vendedores = { titulo: 'Vendedores impactados', clique: x => ['vendedor', x.chave],
    linhas: agrupaImp(eSk, s => s.vendedor, () => ({})).filter(x => x.fora > 0), cols: [
    ['Vendedor', x => x.chave], ['SKUs', x => fmtInt(x.n), 1], [PL.skFora, x => fmtInt(x.fora), 1], colPct(Ms)] };
  tabelasImp = T;
  const lim = 300;
  const htmlTab = (id, t) => `<div class="card imp-tab"><div class="row"><div><h2>${t.titulo} <span class="sub">(${fmtInt(t.linhas.length)})</span></h2>${t.clique ? '<p class="hint" style="margin:0">Clique na linha para ver os impactos dele.</p>' : ''}</div>
      <button data-expimp="${id}">Exportar CSV</button></div>
    <div class="scroll wide" style="max-height:300px"><table><thead><tr>${t.cols.map(c => `<th class="${c[2] ? 'n' : ''}">${c[0]}</th>`).join('')}</tr></thead><tbody>` +
    (t.linhas.slice(0, lim).map((x, i) => `<tr${t.clique ? ` class="clicavel" data-imp="${id}" data-i="${i}"` : ''}>${t.cols.map(c => `<td class="${c[2] ? 'n ' : ''}${c[3] ? c[3](x) : ''}">${esc(c[1](x))}</td>`).join('')}</tr>`).join('') ||
      `<tr><td colspan="${t.cols.length}" class="sub">Nada ${PL.foraW}.</td></tr>`) +
    (t.linhas.length > lim ? `<tr><td colspan="${t.cols.length}" class="sub">Mostrando ${lim} de ${fmtInt(t.linhas.length)}. Exporte para ver tudo.</td></tr>` : '') + '</tbody></table></div></div>';

  $('mCorpo').innerHTML = `<div class="kpis">${kpis}</div>` +
    (chips ? `<div class="card" style="margin-bottom:12px"><h2>Dias com falha <span class="sub">(${tipo === 'produto' ? 'SKUs' : 'visitas'} ${PL.foraW} por dia)</span></h2><div class="chips">${chips}</div></div>` : '') +
    `<div class="imp-grid">${Object.entries(T).map(([id, t]) => htmlTab(id, t)).join('')}</div>`;
  $('mCorpo').querySelectorAll('tr[data-imp]').forEach(tr => tr.onclick = () => {
    const t = tabelasImp[tr.dataset.imp]; const [tp, ch] = t.clique(t.linhas[+tr.dataset.i]); abrirImpacto(tp, ch);
  });
  $('mCorpo').querySelectorAll('[data-expimp]').forEach(b => b.onclick = () => {
    const t = tabelasImp[b.dataset.expimp]; exportarCsv(`${t.titulo} - ${titulo}`, t.cols, t.linhas);
  });
  $('modal').classList.remove('hidden');
  $('modal').scrollTop = 0;
}
const fecharModal = () => { $('modal').classList.add('hidden'); pilhaImp = []; };
$('mFechar').onclick = fecharModal;
$('mVoltar').onclick = () => { pilhaImp.pop(); const [t, c] = pilhaImp[pilhaImp.length - 1]; if (t === 'motivo') abrirMotivo(c, true); else abrirImpacto(t, c, true); };
$('modal').addEventListener('click', e => { if (e.target.id === 'modal') fecharModal(); });
document.addEventListener('keydown', e => { if (e.key === 'Escape') fecharModal(); });

const ordens = new WeakMap();
function tabela(el, linhas, titulo, ordenarPior, M, rotuloN = 'Visitas') {
  const ord = ordens.get(el) || (ordenarPior ? { col: 'p', asc: true } : { col: null });
  const dados = linhas.slice();
  if (ord.col) dados.sort((a, b) => {
    const va = a[ord.col], vb = b[ord.col];
    const r = typeof va === 'string' ? va.localeCompare(vb, 'pt-BR') : (va - vb) || (b.n - a.n);
    return ord.asc ? r : -r;
  });
  const cols = [['chave', titulo], ['n', rotuloN], ['fora', pal().ForaW], ['p', pal().base]];
  el.innerHTML = `<thead><tr>${cols.map(([c, t]) => `<th data-c="${c}" class="${c === 'chave' ? '' : 'n'}">${t}${ord.col === c ? (ord.asc ? ' ↑' : ' ↓') : ''}</th>`).join('')}</tr></thead>
    <tbody>${dados.map(d => `<tr${titulo === 'Data' ? ` class="clicavel${d.chave === diaSel ? ' sel' : ''}" data-dia="${d.chave}"` : cliqueLinha.has(el.id) ? ` class="clicavel" data-chave="${esc(d.chave)}" title="Clique para ver os impactos"` : ''}><td title="${esc(d.chave)}" style="max-width:240px;overflow:hidden;text-overflow:ellipsis">${esc(d.rotulo || d.chave)}</td>
      <td class="n">${fmtInt(d.n)}</td><td class="n">${fmtInt(d.fora)}</td>
      <td class="n"><div class="barcell"><div class="track"><div class="fill" style="width:${d.p * 100}%"></div></div>
        <span style="min-width:60px;color:${d.p >= M ? 'var(--text)' : 'var(--crit-text)'}">${fmtPct(d.p)}</span></div></td></tr>`).join('')}</tbody>`;
  el.querySelectorAll('tr[data-dia]').forEach(tr => tr.onclick = () => escolherDia(tr.dataset.dia));
  if (cliqueLinha.has(el.id)) el.querySelectorAll('tr[data-chave]').forEach(tr => tr.onclick = () => cliqueLinha.get(el.id)(tr.dataset.chave));
  el.querySelectorAll('th').forEach(th => th.onclick = () => {
    const c = th.dataset.c; ordens.set(el, { col: c, asc: ord.col === c ? !ord.asc : c === 'chave' || c === 'p' });
    tabela(el, linhas, titulo, ordenarPior, M, rotuloN);
  });
}

const colsFora = () => [
  ['Data entrega', v => fmtData(v.ent)], ['Data pedido', v => fmtData(v.dataPedido)],
  ['Cliente', v => v.cliente + ' - ' + v.clienteNome], ['Município', v => v.municipio], ['Mapa', v => v.mapa],
  ['Pedidos', v => v.pedidos.join(', ')], ['Vendedor', v => v.vendedor],
  ...colsDetVis(campo()), ...(campo() === 'noPrazo' ? [] : [['SKUs com falta', v => v.itensFalta]])
];
function foraFiltradas() {
  const q = $('busca').value.trim().toLowerCase();
  const COLS = colsFora();
  return foraAtuais.filter(v => !q || COLS.map(([, f]) => f(v)).join(' ').toLowerCase().includes(q));
}
function renderFora() {
  const l = foraFiltradas(), lim = 1000, COLS = colsFora();
  $('tFora').innerHTML = `<thead><tr>${COLS.map(([t]) => `<th>${t}</th>`).join('')}</tr></thead><tbody>` +
    l.slice(0, lim).map(v => `<tr class="clicavel" data-cli="${esc(v.cliente)}" title="Clique para ver os impactos do cliente">${COLS.map(([, f]) => `<td>${esc(f(v))}</td>`).join('')}</tr>`).join('') +
    (l.length > lim ? `<tr><td colspan="${COLS.length}" class="sub">Mostrando ${lim} de ${fmtInt(l.length)}. Use a busca ou exporte.</td></tr>` : '') +
    (!l.length ? `<tr><td colspan="${COLS.length}" class="sub">Nenhuma visita ${pal().foraW}.</td></tr>` : '') + '</tbody>';
  $('tFora').querySelectorAll('tr[data-cli]').forEach(tr => tr.onclick = () => abrirImpacto('cliente', tr.dataset.cli));
}
$('btnExportar').onclick = () => {
  const q = v => /[;"\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v, COLS = colsFora();
  const txt = '﻿' + [COLS.map(c => c[0]).join(';')].concat(foraFiltradas().map(v => COLS.map(([, f]) => q(String(f(v) ?? ''))).join(';'))).join('\r\n');
  const a = document.createElement('a');
  a.href = URL.createObjectURL(new Blob([txt], { type: 'text/csv;charset=utf-8' }));
  a.download = (ctx().fam === 'infull' ? 'in-full-visitas-com-falta' : 'on-time-visitas-fora-do-prazo') + '.csv'; a.click(); setTimeout(() => URL.revokeObjectURL(a.href), 1000);
};

// ---------- navegação ----------
const TITULOS = { ontime: ['On Time', 'Visitas entregues no prazo'], sku: ['On Time SKU', 'SKUs (pedido + produto) entregues no prazo'], infull: ['In Full', 'Visitas entregues completas'], infullsku: ['In Full SKU', 'SKUs (pedido + produto) entregues completos'], otif: ['OTIF', 'Visitas entregues no prazo e completas'], otifsku: ['OTIF SKU', 'SKUs (pedido + produto) entregues no prazo e completos'], clusters: ['Clusters de clientes', 'Winner, Grower, Basic e Low Sales por receita, crescimento e custo de servir'], metas: ['Metas', 'Metas de cada indicador por unidade (revenda)'], importar: ['Importar planilha', 'Envie o CSV consulta-pedidos exportado do Promax'] };
const viewAtual = () => TITULOS[location.hash.slice(1)] ? location.hash.slice(1) : 'ontime';
function rota() {
  const v = viewAtual();
  document.querySelectorAll('nav a[data-v]').forEach(a => a.classList.toggle('ativo', a.dataset.v === v));
  const m = MET[v];
  $('v-ontime').classList.toggle('hidden', !m || m.sku);
  $('v-sku').classList.toggle('hidden', !m || !m.sku);
  const tx = { nome: ctx().nome, nomeSku: famSku().nome, okW: pal().okW, foraW: pal().foraW, foraHint: pal().foraHint };
  document.querySelectorAll('[data-t]').forEach(e => { e.textContent = tx[e.dataset.t]; });
  document.querySelectorAll('[data-fam]').forEach(e => e.classList.toggle('hidden', e.dataset.fam !== ctx().fam));
  $('v-importar').classList.toggle('hidden', v !== 'importar');
  $('conteudo').classList.toggle('hidden', v === 'importar' || v === 'metas' || !visitas);
  $('v-metas').classList.toggle('hidden', v !== 'metas');
  $('v-clusters').classList.toggle('hidden', v !== 'clusters');
  $('v-ranking').classList.toggle('hidden', v === 'clusters');
  if (v === 'importar') { $('drop').classList.add('hidden'); aviso('', ''); }
  document.querySelector('.hero h1').textContent = TITULOS[v][0];
  if (v === 'importar') renderArquivos(); else if (v === 'metas') renderMetas(); else if (visitas) renderAtual();
}
const renderAtual = () => { const v = viewAtual(); if (v === 'importar') renderArquivos(); else if (v === 'metas') renderMetas(); else if (v === 'clusters') renderClusters(); else if (ctx().sku) renderSku(); else render(); };
function renderArquivos() {
  $('heroSub').textContent = descBase() || TITULOS.importar[1];
  const dt = o => o ? fmtData(o.slice(0, 10)) + ' ' + o.slice(11, 16) : '';
  $('tArquivos').innerHTML = '<thead><tr><th>Relatório</th><th>Exportado em</th><th class="n">Tamanho</th><th class="n">Pedidos usados na base</th></tr></thead><tbody>' +
    (arquivosBase.map((a, i) => `<tr><td>${esc(a.nome)}${i === 0 ? '<span class="badge">MAIS RECENTE</span>' : ''}</td><td>${dt(a.ordem)}</td>
      <td class="n">${(a.tamanho / 1048576).toLocaleString('pt-BR', { maximumFractionDigits: 1 })} MB</td>
      <td class="n">${fmtInt(a.usados)}${a.usados === 0 ? ' <span class="sub">(todos atualizados por relatórios mais novos)</span>' : ''}</td></tr>`).join('') ||
      '<tr><td colspan="4" class="sub">Nenhum relatório importado ainda.</td></tr>') +
    arquivosRmd.map(a => `<tr><td>${esc(a.nome)}<span class="badge">RMD</span></td><td>${dt(a.ordem)}</td><td class="n">${(a.tamanho / 1048576).toLocaleString('pt-BR', { maximumFractionDigits: 1 })} MB</td><td class="n">${fmtInt(a.usados)} avaliações</td></tr>`).join('') + '</tbody>';
  renderExpurgos();
}

// ---------- expurgos ----------
const revendasCfg = CFG.revendas || [];
function renderExpurgos() {
  const form = $('fExpurgo');
  form.classList.toggle('hidden', !CFG.admin || !revendasCfg.length);
  $('fExpurgoLote').classList.toggle('hidden', !CFG.admin || !revendasCfg.length || !CFG.expurgosLote);
  if (!$('exRevenda').options.length) {
    $('exRevenda').innerHTML = (revendasCfg.length > 1 ? '<option value="">Escolha...</option>' : '') +
      revendasCfg.map(r => `<option value="${esc(r.sigla)}">${esc(r.sigla)} - ${esc(r.nome)}</option>`).join('');
  }
  if (expurgosErro) $('exStatus').textContent = expurgosErro;
  const nomeRev = s => (revendasCfg.find(r => r.sigla === s) || {}).nome || '';
  $('tExpurgos').innerHTML = '<thead><tr><th>Revenda</th><th>Cliente</th><th>Data entrega</th><th>Motivo</th><th class="n">Pedidos fora</th><th>Expurgado por</th>' +
    (CFG.admin ? '<th></th>' : '') + '</tr></thead><tbody>' +
    (expurgos.map(x => `<tr><td>${esc(x.revenda)} - ${esc(nomeRev(x.revenda))}</td>
      <td>${esc(x.cliente_codigo)}${x.nome ? ' - ' + esc(x.nome) : ''}</td><td>${fmtData(x.data_entrega)}</td><td>${esc(x.motivo)}</td>
      <td class="n">${fmtInt(x.pedidos)}${!x.pedidos ? ' <span class="sub">(nenhum pedido do cliente nesse dia na base)</span>' : ''}</td>
      <td>${esc(x.usuario_nome)}<br><span class="sub">${fmtData(String(x.criado_em).slice(0, 10))} ${String(x.criado_em).slice(11, 16)}</span></td>
      ${CFG.admin ? `<td><button type="button" data-remover-expurgo="${esc(x.id)}">Remover</button></td>` : ''}</tr>`).join('') ||
      `<tr><td colspan="${CFG.admin ? 7 : 6}" class="sub">Nenhum cliente expurgado.</td></tr>`) + '</tbody>';
}
// Grava/remove no servidor e recalcula o painel com a lista nova.
async function enviarExpurgo(url, corpo) {
  let resp = null;
  try {
    const r = await fetch(url, { method: 'POST', headers: hdrPost({ 'Content-Type': 'application/json' }), body: JSON.stringify(corpo) });
    resp = await r.json().catch(() => null);
    if (!r.ok || !resp || !resp.ok) throw new Error((resp && resp.erro) || 'Não foi possível gravar o expurgo.');
  } catch (e) { $('exStatus').textContent = e.message; return false; }
  await carregarExpurgos();
  if (arquivosBase.length) usarBase(); else renderExpurgos();
  return true;
}
$('fExpurgo').addEventListener('submit', async e => {
  e.preventDefault();
  const corpo = { revenda: $('exRevenda').value, cliente: $('exCliente').value.trim(), data: $('exData').value, motivo: $('exMotivo').value.trim() };
  $('exStatus').textContent = 'Gravando...';
  if (await enviarExpurgo(CFG.expurgos, corpo)) {
    const rev = revendasCfg.find(r => r.sigla === corpo.revenda);
    const x = rev && expurgoMapa.get(chaveExpurgo(rev.unidade, corpo.cliente, corpo.data));
    $('exStatus').textContent = `Cliente ${corpo.cliente} expurgado em ${fmtData(corpo.data)}: ${fmtInt(x ? x.pedidos : 0)} pedido(s) fora do resultado.`;
    $('exCliente').value = ''; $('exMotivo').value = '';
  }
});
// Lote: planilha enviada ao servidor, que valida tudo (qualquer erro recusa a planilha inteira).
$('fExpurgoLote').addEventListener('submit', async e => {
  e.preventDefault();
  const arquivo = $('exArquivo').files[0]; if (!arquivo) return;
  const corpo = new FormData();
  corpo.append('planilha', arquivo);
  corpo.append('motivo', $('exMotivoLote').value.trim());
  const botao = e.submitter; if (botao) botao.disabled = true;
  $('exStatus').textContent = 'Enviando planilha...';
  try {
    const r = await fetch(CFG.expurgosLote, { method: 'POST', headers: hdrPost(), body: corpo });
    const resp = await r.json().catch(() => null);
    if (!r.ok || !resp || !resp.ok) throw new Error((resp && resp.erro) || 'Não foi possível gravar a planilha.');
    await carregarExpurgos();
    if (arquivosBase.length) usarBase(); else renderExpurgos();
    $('exStatus').textContent = `Planilha gravada: ${fmtInt(resp.incluidos)} expurgo(s) incluído(s), ${fmtInt(resp.atualizados)} já existente(s) atualizado(s).`;
    $('exArquivo').value = ''; $('exMotivoLote').value = '';
  } catch (erro) {
    $('exStatus').textContent = erro.message;
  } finally {
    if (botao) botao.disabled = false;
  }
});
$('btnModeloExpurgo').addEventListener('click', () => { location.href = CFG.expurgosModelo; });
$('tExpurgos').addEventListener('click', async e => {
  const b = e.target.closest('[data-remover-expurgo]'); if (!b) return;
  const x = expurgos.find(y => String(y.id) === b.dataset.removerExpurgo); if (!x) return;
  if (!confirm(`Remover o expurgo do cliente ${x.cliente_codigo} em ${fmtData(x.data_entrega)}? Ele volta para o resultado.`)) return;
  $('exStatus').textContent = 'Removendo...';
  if (await enviarExpurgo(CFG.removerExpurgo, { id: x.id })) $('exStatus').textContent = `Expurgo do cliente ${x.cliente_codigo} em ${fmtData(x.data_entrega)} removido.`;
});
const dropImp = $('dropImp');
['dragenter', 'dragover'].forEach(ev => dropImp.addEventListener(ev, e => { e.preventDefault(); dropImp.classList.add('over'); }));
['dragleave', 'drop'].forEach(ev => dropImp.addEventListener(ev, e => { e.preventDefault(); dropImp.classList.remove('over'); }));
dropImp.addEventListener('drop', e => e.dataTransfer.files[0] && lerArquivo(e.dataTransfer.files[0]));
window.addEventListener('hashchange', rota);


// ---------- On Time SKU ----------
function skusFiltrados(ignorarDia = false) {
  const de = $('fDe').value, ate = $('fAte').value, un = $('fUnidade').value, ve = $('fVendedor').value, okCl = filtroCluster();
  const ot = campo() === 'noPrazo';  // a regra da coluna I vale só para o On Time SKU
  return skus.filter(s => (!ot || !s.ignOT) && (ignorarDia || !diaSel || s.ent === diaSel) && (!de || (s.ent && s.ent >= de)) && (!ate || (s.ent && s.ent <= ate)) &&
    (!un || (s.unidade + ' - ' + s.unidadeNome) === un) && (!ve || s.vendedor === ve) && okCl(s));
}
const indicadoresSku = lista => { let n = 0, ok = 0, pend = 0;
  const c = campo();
  for (const s of lista) { if (!s[cf()]) { pend++; continue; } n++; ok += s[c]; }
  return { n, ok, fora: n - ok, pend, p: ok / n }; };
function agruparSku(lista, f) {
  const m = new Map();
  for (const s of lista) { const k = f(s) || '(vazio)'; if (!m.has(k)) m.set(k, []); m.get(k).push(s); }
  return [...m].map(([k, l]) => ({ chave: k, ...indicadoresSku(l) })).filter(x => x.n > 0);
}
let produtosAtuais = [];
function renderSku() {
  const lista = skusFiltrados(), I = indicadoresSku(lista), M = metaSku(), V = indicadores(filtradas());
  const comps = componentesOTIF(true);
  $('heroSub').textContent = `${nomeArquivo} · ${periodoTexto()}`;
  const st = I.p >= M ? `<span class="status ok">▲ na meta</span>` : `<span class="status bad">▼ abaixo da meta</span>`;
  const prods = new Set(lista.filter(s => s[cf()]).map(s => s.cod)).size;
  $('kpisSku').innerHTML = `
    <div class="card kpi dest"><div class="lbl">${ctx().nome}</div><div class="val">${fmtPct(I.p)}</div>
      <div class="det">${fmtInt(I.ok)} de ${fmtInt(I.n)} SKUs · meta ${fmtPct(M)} · ${isFinite(I.p) ? st : ''}</div></div>
    ${cardsComp(comps, 'SKUs')}
    <div class="card kpi"><div class="lbl">${pal().okSku}</div><div class="val">${fmtInt(I.ok)}</div><div class="det">${fmtInt(prods)} produtos diferentes</div></div>
    <div class="card kpi"><div class="lbl">${pal().foraSkuT}</div><div class="val">${fmtInt(I.fora)}</div><div class="det">${pal().foraSkuDet}</div></div>
    <div class="card kpi"><div class="lbl">Pendentes</div><div class="val">${fmtInt(I.pend)}</div><div class="det">SKUs em rota / faturados</div></div>
    <div class="card kpi"><div class="lbl">${famPdv().nome} por visita</div><div class="val">${fmtPct(V.p)}</div><div class="det">para comparar · ${fmtInt(V.n)} visitas</div></div>`;
  const dias = agruparSku(skusFiltrados(true), s => s.ent).sort((a, b) => a.chave.localeCompare(b.chave));
  grafico($('chartSkuDia'), dias, M, comps);
  tabela($('tSkuDia'), dias.map(d => ({ ...d, rotulo: fmtData(d.chave) })), 'Data', false, M, 'SKUs');
  tabela($('tSkuVendedor'), agruparSku(lista, s => s.vendedor), 'Vendedor', true, M, 'SKUs');
  tabela($('tSkuMunicipio'), agruparSku(lista, s => s.municipio), 'Município', true, M, 'SKUs');
  const desc = {}; lista.forEach(s => { desc[s.cod] = s.desc; });
  $('resumoIgnSku').innerHTML = 'Pedidos ignorados pela coluna I: ' + Object.entries(ignoradosSku).map(([k, v]) => `${esc(k)} <b>${fmtInt(v)}</b>`).join(' · ');
  produtosAtuais = agruparSku(lista, s => s.cod).map(x => ({ ...x, desc: desc[x.chave] || '' }))
    .sort((a, b) => b.fora - a.fora || a.p - b.p);
  renderProdutos();
  renderRanking(); renderMotivos();
}
const colsProd = () => [
  ['Cód.', p => p.chave], ['Produto', p => p.desc], ['SKUs', p => fmtInt(p.n), 1], [pal().ForaW, p => fmtInt(p.fora), 1], [pal().base, p => fmtPct(p.p), 1]
];
function produtosFiltrados() {
  const q = $('buscaSku').value.trim().toLowerCase();
  return produtosAtuais.filter(p => !q || (p.chave + ' ' + p.desc).toLowerCase().includes(q));
}
function renderProdutos() {
  const l = produtosFiltrados(), M = metaSku(), COLS_PROD = colsProd();
  $('tProdutos').innerHTML = `<thead><tr>${COLS_PROD.map(([t, , n]) => `<th class="${n ? 'n' : ''}">${t}</th>`).join('')}</tr></thead><tbody>` +
    l.map(p => `<tr class="clicavel" data-cod="${esc(p.chave)}" title="Clique para ver os impactos">${COLS_PROD.map(([t, f, n]) => `<td class="${n ? 'n' : ''}"${t === pal().base && p.p < M ? ' style="color:var(--crit-text)"' : ''}>${esc(f(p))}</td>`).join('')}</tr>`).join('') +
    (!l.length ? `<tr><td colspan="${COLS_PROD.length}" class="sub">Nenhum produto.</td></tr>` : '') + '</tbody>';
  $('tProdutos').querySelectorAll('tr[data-cod]').forEach(tr => tr.onclick = () => abrirImpacto('produto', tr.dataset.cod));
}
$('buscaSku').addEventListener('input', renderProdutos);
$('btnExportarSku').onclick = () => {
  const q = v => /[;"\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v;
  const COLS_PROD = colsProd();
  const txt = '﻿' + [COLS_PROD.map(c => c[0]).join(';')].concat(produtosFiltrados().map(p => COLS_PROD.map(([, f]) => q(String(f(p) ?? ''))).join(';'))).join('\r\n');
  const a = document.createElement('a');
  a.href = URL.createObjectURL(new Blob([txt], { type: 'text/csv;charset=utf-8' }));
  a.download = 'on-time-sku-por-produto.csv'; a.click(); setTimeout(() => URL.revokeObjectURL(a.href), 1000);
};

// ---------- Ranking ----------
const rk = { base: 'pdv', modo: 'ofensores', dados: {} };
const fmtPP = v => (v * 100).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' p.p.';
function rankear(lista, chaveFn, infoFn, indFn) {
  const m = new Map();
  for (const x of lista) { const k = chaveFn(x) || '(vazio)'; if (!m.has(k)) m.set(k, { l: [], x }); m.get(k).l.push(x); }
  return [...m].map(([k, g]) => ({ chave: k, ...infoFn(g.x), ...indFn(g.l) })).filter(r => r.n > 0);
}
function ordenarRk(linhas) {
  if (rk.modo === 'ofensores') return linhas.filter(r => r.fora > 0).sort((a, b) => b.fora - a.fora || a.p - b.p || b.n - a.n);
  const media = linhas.reduce((s, r) => s + r.n, 0) / (linhas.length || 1);
  return linhas.filter(r => r.n >= media).sort((a, b) => b.p - a.p || b.n - a.n);
}
function desenharRk(id, linhas, tot, M, unidade, clique) {
  const top = +$('rkTop').value, l = linhas.slice(0, top), el = $(id);
  const maxF = Math.max(1, ...l.map(r => r.fora));
  el.innerHTML = l.map((r, i) => {
    const barra = rk.modo === 'ofensores' ? r.fora / maxF : r.p;
    const cor = r.p < M ? 'bad-t' : '';
    const dir = rk.modo === 'ofensores'
      ? `<b>${fmtPct(r.fora / tot.fora)}</b><span>${fmtInt(r.fora)} ${pal().foraW} · −${fmtPP(r.fora / tot.n)}</span>`
      : `<b>${fmtPct(r.p)}</b><span>${fmtInt(r.n)} ${unidade} · ${fmtInt(r.fora)} fora</span>`;
    const sub = rk.modo === 'ofensores'
      ? `${esc(r.info)}${r.info ? ' · ' : ''}${pal().base} <span class="${cor}">${fmtPct(r.p)}</span> · ${fmtInt(r.n)} ${unidade}`
      : esc(r.info || '');
    return `<li class="${i < 3 ? 'top' : ''}${clique ? ' clicavel' : ''}" data-k="${esc(r.chave)}" title="${esc(r.nome)}${clique ? ' — clique para ver os impactos' : ''}">
      <div class="pos">${i + 1}</div>
      <div style="min-width:0"><div class="nome">${esc(r.nome)}</div><div class="info">${sub}</div><div class="bar"><i style="width:${(barra * 100).toFixed(1)}%"></i></div></div>
      <div class="num">${dir}</div></li>`;
  }).join('') || `<li><div></div><div class="sub">${rk.modo === 'ofensores' ? `Nenhum item ${pal().foraW} no filtro.` : 'Sem dados no filtro.'}</div><div></div></li>`;
  if (clique) el.querySelectorAll('li[data-k]').forEach(li => li.onclick = () => clique(li.dataset.k));
  if (rk.modo !== 'ofensores' || !l.length) return '';
  const somaF = l.reduce((s, r) => s + r.fora, 0);
  return `Os <b>${l.length}</b> primeiros respondem por <b>${fmtPct(somaF / tot.fora)}</b> das falhas (${fmtInt(somaF)} de ${fmtInt(tot.fora)}). ` +
    `Sem essas falhas o ${ctx().nome} iria de <b>${fmtPct(tot.p)}</b> para <b>${fmtPct((tot.ok + somaF) / tot.n)}</b>.`;
}
function qtdPareto(linhas, totFora) {
  const l = linhas.filter(r => r.fora > 0).sort((a, b) => b.fora - a.fora); let s = 0, k = 0;
  for (const r of l) { if (s >= 0.8 * totFora) break; s += r.fora; k++; }
  return { k, de: l.length };
}
function renderRanking() {
  rk.base = ctx().sku ? 'sku' : 'pdv';
  const slot = document.querySelector(`.rk-slot[data-v="${ctx().sku ? 'sku' : 'ontime'}"]`);
  if (slot && $('v-ranking').parentNode !== slot) slot.appendChild($('v-ranking'));
  const sku = rk.base === 'sku', unidade = sku ? 'SKUs' : 'visitas';
  const lista = sku ? skusFiltrados() : filtradas(), ind = sku ? indicadoresSku : indicadores;
  const tot = ind(lista), M = sku ? metaSku() : meta();
  const listaSku = skusFiltrados(), totSku = indicadoresSku(listaSku), Msku = metaSku();
  $('rkTitulo').textContent = 'Ranking · ' + (sku ? famSku().nome : famPdv().nome + ' PDV');
  $('rkDesc').textContent = (rk.modo === 'ofensores' ? 'Quem mais gera falhas de ' + pal().base : 'Quem tem o melhor ' + pal().base) + ' · ' + periodoTexto();
  $('rkTagCli').textContent = $('rkTagVend').textContent = sku ? famSku().nome : famPdv().nome + ' PDV';

  const cli = rankear(lista, x => x.cliente, x => ({ nome: x.cliente + ' - ' + x.clienteNome, info: x.municipio }), ind);
  const prod = rankear(listaSku, s => s.cod, s => ({ nome: s.cod + ' - ' + s.desc, info: '' }), indicadoresSku);
  const vend = rankear(lista, x => x.vendedor, x => ({ nome: x.vendedor, info: '' }), ind);
  vend.forEach(r => { r.info = `${fmtInt(new Set(lista.filter(x => x.vendedor === r.chave).map(x => x.cliente)).size)} clientes`; });
  rk.dados = { cli: ordenarRk(cli), prod: ordenarRk(prod), vend: ordenarRk(vend), unidade };

  const pc = qtdPareto(cli, tot.fora), pp = qtdPareto(prod, totSku.fora), pv = qtdPareto(vend, tot.fora);
  $('kpisRk').innerHTML = `
    <div class="card kpi dest"><div class="lbl">Gap para a meta</div><div class="val">${tot.p >= M ? '0' : fmtInt(Math.ceil(M * tot.n - tot.ok))}</div><div class="det">${unidade} a mais ${pal().okW} para bater ${fmtPct(M)}</div></div>
    <div class="card kpi"><div class="lbl">Clientes · 80% das falhas</div><div class="val">${fmtInt(pc.k)}</div><div class="det">de ${fmtInt(pc.de)} clientes com falha</div></div>
    <div class="card kpi"><div class="lbl">Produtos · 80% das falhas</div><div class="val">${fmtInt(pp.k)}</div><div class="det">de ${fmtInt(pp.de)} produtos com falha (SKU)</div></div>
    <div class="card kpi"><div class="lbl">Vendedores · 80% das falhas</div><div class="val">${fmtInt(pv.k)}</div><div class="det">de ${fmtInt(pv.de)} vendedores com falha</div></div>`;

  $('rkFootCli').innerHTML = desenharRk('rkCli', rk.dados.cli, tot, M, unidade, k => abrirImpacto('cliente', k)) || `Volume mínimo: média de ${unidade} por cliente.`;
  $('rkFootProd').innerHTML = desenharRk('rkProd', rk.dados.prod, totSku, Msku, 'SKUs', k => abrirImpacto('produto', k)) || 'Volume mínimo: média de SKUs por produto.';
  $('rkFootVend').innerHTML = desenharRk('rkVend', rk.dados.vend, tot, M, unidade, k => abrirImpacto('vendedor', k)) || `Volume mínimo: média de ${unidade} por vendedor.`;
}
['rkModo'].forEach(id => $(id).querySelectorAll('button').forEach(b => b.onclick = () => {
  $(id).querySelectorAll('button').forEach(x => x.classList.toggle('on', x === b));
  rk.modo = b.dataset.v; renderRanking();
}));
$('rkTop').onchange = renderRanking;
document.querySelectorAll('[data-exp]').forEach(b => b.onclick = () => {
  const tipo = b.dataset.exp, l = rk.dados[tipo] || [], un = tipo === 'prod' ? 'SKUs' : rk.dados.unidade;
  const tot = l.reduce((s, r) => s + r.fora, 0) || 1;
  const q = v => /[;"\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v;
  const cab = ['Posição', { cli: 'Cliente', prod: 'Produto', vend: 'Vendedor' }[tipo], 'Info', un, pal().ForaW, pal().base, '% das falhas do ranking'];
  const txt = '﻿' + [cab.join(';')].concat(l.map((r, i) => [i + 1, r.nome, r.info, r.n, r.fora, fmtPct(r.p), fmtPct(r.fora / tot)].map(v => q(String(v))).join(';'))).join('\r\n');
  const a = document.createElement('a');
  a.href = URL.createObjectURL(new Blob([txt], { type: 'text/csv;charset=utf-8' }));
  a.download = `ranking-${{ cli: 'clientes', prod: 'produtos', vend: 'vendedores' }[tipo]}-${rk.modo}-${tipo === 'prod' ? 'sku' : rk.base}.csv`; a.click(); setTimeout(() => URL.revokeObjectURL(a.href), 1000);
});

// ---------- Ranking de motivos do In Full ----------
const mt = { nivel: 'det', linhas: [], sku: false };
function renderMotivos() {
  const bloco = $('blocoMotivos');
  if (ctx().fam === 'ontime') { bloco.classList.add('hidden'); return; }
  const otif = ctx().fam === 'otif', prazoMot = b => ['Fora do prazo', b ? 'Buffer ' + b : 'Idade no buffer > 0'];
  bloco.classList.remove('hidden');
  const sku = ctx().sku; mt.sku = sku;
  const slot = document.querySelector(`.mt-slot[data-v="${sku ? 'sku' : 'ontime'}"]`);
  if (slot && bloco.parentNode !== slot) slot.appendChild(bloco);
  const casos = [];
  if (sku) skusFiltrados().filter(s => s.concIF && !s[otif ? 'otif' : 'inFull']).forEach(s => casos.push({ mot: !s.inFull ? (s.motivo || ['Sem motivo identificado', '-']) : prazoMot(s.buffer),
    cliente: s.cliente, clienteNome: s.clienteNome, vendedor: s.vendedor, ent: s.ent, pedido: s.pedido, vk: s.vk, produto: s.cod + ' - ' + s.desc }));
  else filtradas().filter(v => v.concIF && !v[otif ? 'otif' : 'inFull']).forEach(v => [
      ...(otif && !v.noPrazo ? [...v.buffers].filter(b => b).concat(v.buffers.size ? [] : ['']).map(b => ({ pedido: v.pedidos.join(', '), mot: prazoMot(b) })) : []),
      ...(!v.inFull ? (v.falhas.length ? v.falhas : [{ pedido: v.pedidos.join(', '), mot: ['Sem motivo identificado', '-'] }]) : [])]
    .forEach(f => casos.push({ mot: f.mot, cliente: v.cliente, clienteNome: v.clienteNome, vendedor: v.vendedor, ent: v.ent, pedido: f.pedido, vk: v.chave })));
  const m = new Map();
  for (const c of casos) {
    const det = c.mot[0] === 'Devolução' ? 'Devolução (todos os motivos NF)' : c.mot[1];
    const k = mt.nivel === 'grupo' ? c.mot[0] : c.mot[0] + ' · ' + det;
    let x = m.get(k);
    if (!x) { x = { chave: k, grupo: c.mot[0], det: mt.nivel === 'grupo' ? '' : det, n: 0, vis: new Set(), cli: new Set(), casos: [] }; m.set(k, x); }
    x.n++; x.vis.add(c.vk); x.cli.add(c.cliente); x.casos.push(c);
  }
  mt.linhas = [...m.values()].sort((a, b) => b.n - a.n || b.cli.size - a.cli.size);
  const tot = casos.length || 1, maxN = Math.max(1, ...mt.linhas.map(x => x.n)), un = sku ? 'SKUs' : otif ? 'ocorrências' : 'pedidos'; mt.un = un;
  $('mtTitulo').textContent = 'Ranking de motivos · ' + ctx().nome;
  $('mtDesc').textContent = (otif ? `Por que ${sku ? 'os SKUs' : 'as visitas'} não foram OTIF (prazo e falta) · ${fmtInt(casos.length)} ${un}` : `Por que ${sku ? 'os SKUs ficaram' : 'os pedidos ficaram'} com falta · ${fmtInt(casos.length)} ${un} com falta`) + ` · ${periodoTexto()}`;
  $('mtLista').innerHTML = mt.linhas.map((x, i) => `<li class="${i < 3 ? 'top' : ''} clicavel" data-i="${i}" title="Clique para ver os ${un} deste motivo">
      <div class="pos">${i + 1}</div>
      <div style="min-width:0"><div class="nome">${esc(mt.nivel === 'grupo' ? x.grupo : x.det)}</div>
        <div class="info">${mt.nivel === 'grupo' ? '' : `<span class="mt-tag">${esc(x.grupo)}</span> `}${fmtInt(x.cli.size)} clientes · ${fmtInt(x.vis.size)} visitas</div>
        <div class="bar"><i style="width:${(x.n / maxN * 100).toFixed(1)}%"></i></div></div>
      <div class="num"><b>${fmtPct(x.n / tot)}</b><span>${fmtInt(x.n)} ${un} das falhas</span></div></li>`).join('') ||
    '<li><div></div><div class="sub">Nenhuma falta no filtro.</div><div></div></li>';
  $('mtLista').querySelectorAll('li[data-i]').forEach(li => li.onclick = () => abrirMotivo(mt.linhas[+li.dataset.i].chave));
  const top3 = mt.linhas.slice(0, 3).reduce((s, x) => s + x.n, 0);
  $('mtFoot').innerHTML = mt.linhas.length ? `<b>${fmtInt(mt.linhas.length)}</b> ${mt.nivel === 'grupo' ? 'grupos' : 'motivos'} · os 3 primeiros respondem por <b>${fmtPct(top3 / tot)}</b> das falhas (${fmtInt(top3)} de ${fmtInt(casos.length)} ${un}).` : '';
}
const colsMot = () => [['Data entrega', c => fmtData(c.ent)], ['Cliente', c => c.cliente + ' - ' + c.clienteNome], ['Vendedor', c => c.vendedor], ['Pedido', c => c.pedido],
  ...(mt.sku ? [['Produto', c => c.produto]] : []), ['Grupo', c => c.mot[0]], ['Motivo', c => c.mot[1]]];
function abrirMotivo(chave, voltar = false) {
  const x = mt.linhas.find(l => l.chave === chave); if (!x) return;
  if (!voltar) { if ($('modal').classList.contains('hidden')) pilhaImp = []; pilhaImp.push(['motivo', chave]); }
  const cols = colsMot(), linhas = x.casos.slice().sort((a, b) => (a.ent || '').localeCompare(b.ent || '') || a.cliente.localeCompare(b.cliente));
  $('mTitulo').textContent = mt.nivel === 'grupo' ? x.grupo : x.det;
  $('mSub').textContent = `Motivo de falta · ${x.grupo} · ${ctx().nome} · ${periodoTexto()}`;
  $('mVoltar').classList.toggle('hidden', pilhaImp.length < 2);
  const lim = 500;
  $('mCorpo').innerHTML = `<div class="kpis">
      <div class="card kpi dest"><div class="lbl">${mt.un.charAt(0).toUpperCase() + mt.un.slice(1)} ${pal().foraW}</div><div class="val">${fmtInt(x.n)}</div><div class="det">por este motivo</div></div>
      <div class="card kpi"><div class="lbl">Clientes</div><div class="val">${fmtInt(x.cli.size)}</div><div class="det">afetados</div></div>
      <div class="card kpi"><div class="lbl">Visitas</div><div class="val">${fmtInt(x.vis.size)}</div><div class="det">com esta falta</div></div></div>
    <div class="card imp-tab"><div class="row"><div><h2>Casos <span class="sub">(${fmtInt(linhas.length)})</span></h2><p class="hint" style="margin:0">Clique na linha para ver os impactos do cliente.</p></div>
      <button id="mtExp">Exportar CSV</button></div>
    <div class="scroll wide" style="max-height:55vh"><table><thead><tr>${cols.map(c => `<th>${c[0]}</th>`).join('')}</tr></thead><tbody>` +
    linhas.slice(0, lim).map((c, i) => `<tr class="clicavel" data-i="${i}">${cols.map(k => `<td>${esc(k[1](c))}</td>`).join('')}</tr>`).join('') +
    (linhas.length > lim ? `<tr><td colspan="${cols.length}" class="sub">Mostrando ${lim} de ${fmtInt(linhas.length)}. Exporte para ver tudo.</td></tr>` : '') +
    '</tbody></table></div></div>';
  $('mCorpo').querySelectorAll('tr[data-i]').forEach(tr => tr.onclick = () => abrirImpacto('cliente', linhas[+tr.dataset.i].cliente));
  $('mtExp').onclick = () => exportarCsv('motivo - ' + $('mTitulo').textContent.slice(0, 60), cols, linhas);
  $('modal').classList.remove('hidden'); $('modal').scrollTop = 0;
}
$('mtNivel').querySelectorAll('button').forEach(b => b.onclick = () => {
  $('mtNivel').querySelectorAll('button').forEach(x => x.classList.toggle('on', x === b)); mt.nivel = b.dataset.v; renderMotivos();
});
$('mtExportar').onclick = () => exportarCsv('ranking-motivos-' + ctx().nome.toLowerCase().replace(/ /g, '-'),
  [['Posição', x => mt.linhas.indexOf(x) + 1], ['Grupo', x => x.grupo], ['Motivo', x => x.det], [mt.un + ' ' + pal().foraW, x => x.n],
   ['Clientes', x => x.cli.size], ['Visitas', x => x.vis.size], ['% das falhas', x => fmtPct(x.n / (mt.linhas.reduce((s, l) => s + l.n, 0) || 1))]], mt.linhas);

// ---------- Metas por unidade (revenda) ----------
const META_IDS = [['fMeta', 'On Time PDV'], ['fMetaSku', 'On Time SKU'], ['fMetaIF', 'In Full PDV'], ['fMetaIFSku', 'In Full SKU'], ['fMetaOTIF', 'OTIF PDV'], ['fMetaOTIFSku', 'OTIF SKU']];
const METAS_PADRAO = { fMeta: 95.53, fMetaSku: 93.91, fMetaIF: 98, fMetaIFSku: 98, fMetaOTIF: 90, fMetaOTIFSku: 90 };
let metas = { padrao: { ...METAS_PADRAO }, unidades: {}, salvo: '' };
async function carregarMetas() {
  let m = null;
  try { const r = await fetch(CFG.metas, { cache: 'no-store' }); if (r.ok) m = await r.json(); } catch (e) {}
  if (!m || !m.padrao) { try { m = JSON.parse(localStorage.getItem('otif-metas') || 'null'); } catch (e) {} }
  if (m && m.padrao) metas = { padrao: { ...METAS_PADRAO, ...m.padrao }, unidades: m.unidades || {}, salvo: m.salvo || '', cluster: m.cluster || null, clusterSalvo: m.clusterSalvo || '' };
}
const valorMeta = (cod, id) => { const u = metas.unidades[cod]; const v = u ? u[id] : null; return (v !== null && v !== undefined && v !== '') ? +v : +metas.padrao[id]; };
// Meta do indicador: unidade filtrada; com várias unidades, média simples das metas das unidades
function metaDe(id, sku) {
  const un = $('fUnidade').value;
  if (un) return valorMeta(un.split(' - ')[0], id) / 100;
  const base = sku ? skusFiltrados(true) : filtradas(true), cont = new Map();
  for (const x of base) if (x[cf()]) cont.set(x.unidade, (cont.get(x.unidade) || 0) + 1);
  if (cont.size <= 1) return valorMeta(cont.size ? [...cont.keys()][0] : (visitas && visitas[0] ? visitas[0].unidade : ''), id) / 100;
  let s = 0; for (const cod of cont.keys()) s += valorMeta(cod, id);
  return s / cont.size / 100;
}
function unidadesBase() {
  const m = new Map(); (visitas || []).forEach(v => { if (!m.has(v.unidade)) m.set(v.unidade, v.unidadeNome); });
  Object.keys(metas.unidades).forEach(c => { if (!m.has(c)) m.set(c, metas.unidades[c].nome || ''); });
  return [...m].sort((a, b) => a[0].localeCompare(b[0]));
}
function renderMetas() {
  $('heroSub').textContent = 'Metas de cada indicador por unidade (revenda)';
  const inp = (cod, id, val, ph) => `<input type="number" data-cod="${esc(cod)}" data-id="${id}" value="${val}" placeholder="${ph}" min="0" max="100" step="0.01" style="width:96px">`;
  const lin = (cod, nome, padrao) => `<tr><td><b>${esc(padrao ? 'Padrão' : cod)}</b> <span class="sub">${esc(nome)}</span></td>` +
    META_IDS.map(([id]) => { const u = padrao ? metas.padrao : (metas.unidades[cod] || {}); const v = u[id];
      return `<td class="n">${inp(padrao ? '*' : cod, id, v === undefined || v === null ? '' : v, padrao ? '' : String(metas.padrao[id]).replace('.', ','))}</td>`; }).join('') + '</tr>';
  $('tMetas').innerHTML = `<thead><tr><th>Unidade (revenda)</th>${META_IDS.map(([, t]) => `<th class="n">${t} (%)</th>`).join('')}</tr></thead><tbody>` +
    lin('*', 'vale para as unidades sem meta própria', true) + unidadesBase().map(([c, nome]) => lin(c, nome, false)).join('') + '</tbody>';
  $('metasStatus').textContent = metas.salvo ? 'Última gravação: ' + metas.salvo : 'Ainda não gravado: valendo as metas padrão.';
}
$('btnSalvarMetas').onclick = async () => {
  const nova = { padrao: { ...metas.padrao }, unidades: {}, cluster: clSalva, clusterSalvo: metas.clusterSalvo || '' };
  document.querySelectorAll('#tMetas input').forEach(i => {
    const v = i.value.trim().replace(',', '.'), cod = i.dataset.cod, id = i.dataset.id;
    if (cod === '*') { nova.padrao[id] = v === '' ? METAS_PADRAO[id] : +v; return; }
    if (v === '') return;
    (nova.unidades[cod] = nova.unidades[cod] || { nome: (unidadesBase().find(u => u[0] === cod) || [])[1] || '' })[id] = +v;
  });
  const d = new Date(); nova.salvo = d.toLocaleDateString('pt-BR') + ' ' + d.toLocaleTimeString('pt-BR').slice(0, 5);
  let ok = false;
  try { const r = await fetch(CFG.metas, { method: 'POST', headers: hdrPost({ 'Content-Type': 'application/json' }), body: JSON.stringify(nova) }); ok = r.ok; } catch (e) {}
  try { localStorage.setItem('otif-metas', JSON.stringify(nova)); } catch (e) {}
  metas = nova; renderMetas();
  aviso('', ok ? 'Metas salvas na pasta do painel (metas.json).' : 'Metas salvas só neste navegador (servidor local indisponível).');
};

// ---------- Clusters de clientes (Winner, Grower, Basic, Low Sales) ----------
const CLUSTERS = ['Winner', 'Grower', 'Basic', 'Low Sales'], SEM_CL = 'Sem venda no período';
const CL_COR = { Winner: '#1b7f4b', Grower: '#2f6fb5', Basic: '#c27c0e', 'Low Sales': '#6e7781', [SEM_CL]: '#a3aab3' };
const CL_PADRAO = { rec: 30, cresc: 0, varCusto: 'drop', custo: 20, modoBase: 'anterior', baseDe: '', baseAte: '' };
const mesMais = (iso, n) => { const y = +iso.slice(0, 4), m = +iso.slice(5, 7) - 1 + n, d = new Date(Date.UTC(y, m, 1)); return d.toISOString().slice(0, 10); };
const anoMenos = iso => { const y = +iso.slice(0, 4) - 1, md = iso.slice(5); return md === '02-29' ? y + '-02-28' : y + '-' + md; };
const NOME_MES = ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];
const fmtMes = ym => NOME_MES[+ym.slice(5, 7) - 1] + '/' + ym.slice(2, 4);
let clCache = null, clLista = [], clSalva = null;   // clSalva = régua gravada no metas.json
const regua = () => ({ ...CL_PADRAO, ...(metas.cluster || {}) });
const fmtR = v => (v || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL', maximumFractionDigits: 0 });
const fmtVar = v => (v > 0 ? '+' : v < 0 ? '−' : '') + fmtR(Math.abs(v || 0));
const fmtCresc = g => g === Infinity ? 'novo' : isFinite(g) ? (g > 0 ? '+' : '') + fmtPct(g) : '–';
const diaMais = (iso, n) => { const d = new Date(iso + 'T12:00:00Z'); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10); };
const nDias = (a, b) => Math.round((new Date(b + 'T12:00:00Z') - new Date(a + 'T12:00:00Z')) / 864e5) + 1;
const badgeCl = cl => `<span class="cl-badge" style="background:${CL_COR[cl] || '#999'}">${esc(cl)}</span>`;
function calcClusters() {
  const R = regua(), de = $('fDe').value, ate = $('fAte').value, k = [de, ate, JSON.stringify(R)].join('|');
  if (clCache && clCache.k === k) return clCache;
  const datas = visitas.filter(v => v.receita > 0 && v.ent).map(v => v.ent).sort();
  const ini = de || datas[0] || '', fim = ate || datas[datas.length - 1] || '';
  let bDe, bAte, meio = null, modo = R.modoBase || (R.baseDe && R.baseAte ? 'manual' : 'anterior'), mesCheio = false;
  if (modo === 'manual' && R.baseDe && R.baseAte) { bDe = R.baseDe; bAte = R.baseAte; }
  else if (modo === 'ano') { bDe = anoMenos(ini); bAte = anoMenos(fim); }
  else {
    modo = modo === 'manual' ? 'anterior' : modo;
    mesCheio = ini.slice(8) === '01' && diaMais(fim, 1).slice(8) === '01';   // período em meses fechados: compara com os meses anteriores
    if (mesCheio) { const k = (+fim.slice(0, 4) * 12 + +fim.slice(5, 7)) - (+ini.slice(0, 4) * 12 + +ini.slice(5, 7)) + 1; bDe = mesMais(ini, -k); bAte = diaMais(ini, -1); }
    else { const L = nDias(ini, fim); bAte = diaMais(ini, -1); bDe = diaMais(ini, -L); }
  }
  if (!visitas.some(v => v.receita > 0 && v.ent >= bDe && v.ent <= bAte)) { modo = 'metades'; meio = diaMais(ini, Math.floor(nDias(ini, fim) / 2) - 1); }
  const cli = new Map();
  for (const v of visitas) {                         // período atual
    if (!v.ent || v.ent < ini || v.ent > fim) continue;
    const key = v.unidade + '|' + v.cliente; let c = cli.get(key);
    if (!c) { c = { chave: key, unidade: v.unidade, unidadeNome: v.unidadeNome, cliente: v.cliente, clienteNome: v.clienteNome, municipio: v.municipio, vendedor: v.vendedor, rec: 0, hl: 0, ent: 0, base: 0, atual: 0 }; cli.set(key, c); }
    if (v.receita > 0) { c.rec += v.receita; c.hl += v.hl; c.ent++; c.vendedor = v.vendedor;
      if (meio) { if (v.ent <= meio) c.base += v.receita; else c.atual += v.receita; } }
  }
  if (!meio) {                                       // período base
    for (const c of cli.values()) c.atual = c.rec;
    for (const v of visitas) if (v.receita > 0 && v.ent && v.ent >= bDe && v.ent <= bAte) {
      const key = v.unidade + '|' + v.cliente; let c = cli.get(key);
      if (!c) { c = { chave: key, unidade: v.unidade, unidadeNome: v.unidadeNome, cliente: v.cliente, clienteNome: v.clienteNome, municipio: v.municipio, vendedor: v.vendedor, rec: 0, hl: 0, ent: 0, base: 0, atual: 0, perdido: true }; cli.set(key, c); }
      c.base += v.receita;
    }
  }
  const porUn = new Map();
  for (const c of cli.values()) {
    c.drop = c.ent ? c.rec / c.ent : 0;
    c.g = c.base > 0 ? (c.atual - c.base) / c.base : (c.atual > 0 ? Infinity : 0);
    c.alto = false; c.custoAlto = false;
    if (c.rec > 0) { if (!porUn.has(c.unidade)) porUn.set(c.unidade, []); porUn.get(c.unidade).push(c); }
  }
  for (const l of porUn.values()) {
    const nA = Math.max(1, Math.round(l.length * R.rec / 100));
    l.sort((a, b) => b.rec - a.rec).forEach((c, i) => { c.alto = i < nA; });
    if (R.varCusto === 'drop') { const nC = Math.round(l.length * R.custo / 100); [...l].sort((a, b) => a.drop - b.drop).forEach((c, i) => { c.custoAlto = i < nC; }); }
  }
  for (const c of cli.values()) {
    if (!(c.rec > 0)) { c.cluster = c.cluster0 = SEM_CL; continue; }
    c.cresce = c.g * 100 > R.cresc;
    c.cluster0 = c.alto ? (c.cresce ? 'Winner' : 'Basic') : (c.cresce ? 'Grower' : 'Low Sales');
    c.cluster = c.custoAlto ? CLUSTERS[Math.min(3, CLUSTERS.indexOf(c.cluster0) + 1)] : c.cluster0;
  }
  for (const c of cli.values()) c.vari = c.atual - c.base;
  return clCache = { k, cli, modo, mesCheio, ini, fim, bDe, bAte, meio };
}
const clusterDe = x => { const c = calcClusters().cli.get(x.unidade + '|' + x.cliente); return c ? c.cluster : SEM_CL; };
function filtroCluster() {
  const cl = $('fCluster').value; if (!cl) return () => true;
  const m = calcClusters().cli;
  return x => { const c = m.get(x.unidade + '|' + x.cliente); return (c ? c.cluster : SEM_CL) === cl; };
}
const KS_CL = [['ontime', 'On Time'], ['infull', 'In Full'], ['otif', 'OTIF'], ['sku', 'On Time SKU'], ['infullsku', 'In Full SKU'], ['otifsku', 'OTIF SKU']];
let clResumo = [], clInd = {};
function renderClusters() {
  const C = calcClusters(), R = regua(), NOMES = [...CLUSTERS, SEM_CL];
  $('heroSub').textContent = `${nomeArquivo} · ${periodoTexto()}`;
  $('clRec').value = R.rec; $('clCresc').value = R.cresc; $('clVarCusto').value = R.varCusto; $('clCusto').value = R.custo;
  $('clBaseDe').value = R.baseDe; $('clBaseAte').value = R.baseAte; $('clModoBase').value = R.modoBase || 'anterior';
  $('clBaseDe').disabled = $('clBaseAte').disabled = (R.modoBase || 'anterior') !== 'manual'; $('clCusto').disabled = R.varCusto === 'nenhum';
  const igual = JSON.stringify(R) === JSON.stringify({ ...CL_PADRAO, ...(clSalva || {}) });
  $('clStatus').textContent = !clSalva ? (igual ? 'Usando a régua padrão (não gravada)' : 'Alterada, ainda não gravada') : igual ? 'Régua gravada em ' + (metas.clusterSalvo || '') : 'Alterada, ainda não gravada';
  $('clAviso').innerHTML = C.modo === 'metades'
    ? `<div class="aviso">Sem dados no período base (${fmtData(C.bDe)} a ${fmtData(C.bAte)}). <b>Crescimento provisório</b>: ${fmtData(diaMais(C.meio, 1))} a ${fmtData(C.fim)} contra ${fmtData(C.ini)} a ${fmtData(C.meio)}. Para o crescimento oficial, importe o relatório consulta-pedidos do período anterior (ex.: mesmo período do ano passado) e informe a base acima.</div>`
    : `<p class="sub" style="margin:0">Período analisado: <b>${fmtData(C.ini)} a ${fmtData(C.fim)}</b> · base do crescimento: <b>${fmtData(C.bDe)} a ${fmtData(C.bAte)}</b>${C.modo === 'ano' ? ' (mesmo período do ano anterior)' : C.modo === 'manual' ? ' (datas escolhidas)' : C.mesCheio ? ' (mês/meses anteriores)' : ' (mesmo nº de dias logo antes do período; para comparar meses fechados, escolha De = dia 1 e Até = último dia do mês)'}. ${nDias(C.ini, C.fim) !== nDias(C.bDe, C.bAte) ? 'Atenção: períodos com tamanhos diferentes.' : ''}</p>`;
  const un = $('fUnidade').value, ve = $('fVendedor').value, fc = $('fCluster').value;
  const lista = [...C.cli.values()].filter(c => (!un || c.unidade + ' - ' + c.unidadeNome === un) && (!ve || c.vendedor === ve) && (!fc || c.cluster === fc));
  // indicadores por cluster e OTIF por cliente
  clInd = {}; const otCli = new Map();
  for (const [k] of KS_CL) comCtx(k, () => {
    const sku = MET[k].sku, l = sku ? skusFiltrados() : filtradas(), g = new Map();
    for (const x of l) { const c = C.cli.get(x.unidade + '|' + x.cliente), cl = c ? c.cluster : SEM_CL; if (!g.has(cl)) g.set(cl, []); g.get(cl).push(x);
      if ((k === 'otif' || k === 'otifsku') && x[cf()]) { const key = x.unidade + '|' + x.cliente; const o = otCli.get(key) || { pn: 0, pok: 0, sn: 0, sok: 0 }; if (sku) { o.sn++; o.sok += x.otif; } else { o.pn++; o.pok += x.otif; } otCli.set(key, o); } }
    clInd[k] = { tot: (sku ? indicadoresSku : indicadores)(l), M: sku ? metaSku() : meta() };
    for (const cl of NOMES) clInd[k][cl] = (sku ? indicadoresSku : indicadores)(g.get(cl) || []);
  });
  lista.forEach(c => { const o = otCli.get(c.chave) || {}; c.otifP = o.pok / o.pn; c.otifS = o.sok / o.sn; });
  const RM = renderRmdClusters(C, lista);
  const totRec = lista.reduce((s, c) => s + c.rec, 0) || 1;
  const resumo = l => { const rec = l.reduce((s, c) => s + c.rec, 0), base = l.reduce((s, c) => s + c.base, 0), atual = l.reduce((s, c) => s + c.atual, 0), ent = l.reduce((s, c) => s + c.ent, 0);
    return { n: l.length, rec, base, atual, vari: atual - base, ent, drop: ent ? rec / ent : 0, g: base ? (atual - base) / base : NaN, hl: l.reduce((s, c) => s + c.hl, 0) }; };
  clResumo = NOMES.map(cl => ({ cl, ...resumo(lista.filter(c => c.cluster === cl)) })).filter(x => x.n > 0);
  const tot = resumo(lista);
  // KPIs
  $('clKpis').innerHTML = CLUSTERS.map(cl => { const x = clResumo.find(r => r.cl === cl) || { n: 0, rec: 0 }, P = clInd.otif[cl], S = clInd.otifsku[cl];
    return `<div class="card kpi" style="border-top-color:${CL_COR[cl]}"><div class="lbl">${cl}</div><div class="val">${fmtInt(x.n)}</div>
      <div class="det">clientes · ${fmtPct(x.rec / totRec)} da receita<br>OTIF <b class="${P.p < clInd.otif.M ? 'bad-t' : ''}">${fmtPct(P.p)}</b> · SKU <b class="${S.p < clInd.otifsku.M ? 'bad-t' : ''}">${fmtPct(S.p)}</b>${RM.porCl[cl].n ? `<br>RMD <b>${fmtNota(RM.porCl[cl].media)}</b> · NPS <b>${fmtNps(RM.porCl[cl].nps)}</b> <span class="sub">(${fmtInt(RM.porCl[cl].n)} aval.)</span>` : ''}</div></div>`; }).join('');
  // glossário
  const custoTx = R.varCusto === 'drop' ? ` Se o drop size (R$ por entrega) estiver entre os ${R.custo}% menores da unidade, desce para o nível seguinte.` : '';
  const GL = [
    ['Winner', 'vencedor', 'Os clientes mais importantes: vendem muito e continuam crescendo.', `Receita entre os ${R.rec}% maiores da unidade e crescimento acima de ${R.cresc}%.`, 'Prioridade máxima: estoque garantido, rota preferencial e entrega sem falha.'],
    ['Grower', 'em crescimento', 'Clientes menores que estão crescendo. São os Winner de amanhã.', `Receita fora dos ${R.rec}% maiores, mas crescimento acima de ${R.cresc}%.`, 'Desenvolver: manter bom nível de serviço para sustentar o crescimento.'],
    ['Basic', 'básico', 'Clientes grandes, mas parados ou em queda. Têm volume, perderam ritmo.', `Receita entre os ${R.rec}% maiores, com crescimento de até ${R.cresc}%.`, 'Manter e retomar: cuidar do serviço para não perder volume.'],
    ['Low Sales', 'vendas baixas', 'Clientes de pouco volume e sem crescimento.', `Receita fora dos ${R.rec}% maiores e crescimento de até ${R.cresc}%.`, 'Atender com eficiência: custo de servir controlado (frequência e drop size).']];
  $('clGlossario').innerHTML = GL.map(([cl, tr, sig, regra, acao]) => `<div style="border-left-color:${CL_COR[cl]}"><h3 style="color:${CL_COR[cl]}">${cl}</h3><div class="tr">"${tr}"</div><p>${sig}</p>
    <div class="regra"><b>Regra:</b> ${esc(regra)}${cl === 'Low Sales' ? '' : esc(custoTx)}</div><div class="acao"><b>Tratamento:</b> ${acao}</div></div>`).join('') +
    `<div style="border-left-color:${CL_COR[SEM_CL]}"><h3 style="color:${CL_COR[SEM_CL]}">${SEM_CL}</h3><div class="tr">fora da classificação</div><p>Clientes que só tiveram pedidos cancelados, devolvidos ou ainda não entregues no período, sem receita para classificar.</p></div>`;
  // matriz
  const comV = lista.filter(c => c.rec > 0), cel = (cl, t) => { const l = comV.filter(c => c.cluster0 === cl), r = l.reduce((s, c) => s + c.rec, 0);
    return `<div class="c" style="background:${CL_COR[cl]}"><div class="t">${cl}</div><b>${fmtInt(l.length)}</b><span>clientes · ${fmtPct(r / totRec)} da receita<br>${t}</span></div>`; };
  $('clMatriz').innerHTML = `<div></div><div class="h">Crescendo (acima de ${R.cresc}%)</div><div class="h">Sem crescimento</div>
    <div class="h l">Receita alta<br><span class="sub">top ${R.rec}% da unidade</span></div>${cel('Winner', 'defender e priorizar')}${cel('Basic', 'manter e retomar crescimento')}
    <div class="h l">Receita menor</div>${cel('Grower', 'desenvolver')}${cel('Low Sales', 'atender com eficiência')}`;
  const reb = comV.filter(c => c.cluster !== c.cluster0).length;
  $('clRebaixa').textContent = R.varCusto === 'drop' ? `${fmtInt(reb)} clientes desceram um nível por drop size baixo (${R.custo}% menores da unidade).` : 'Custo de servir não aplicado.';
  // gráfico OTIF por cluster
  const gl = []; for (const cl of CLUSTERS) for (const [k, rot] of [['otif', 'PDV'], ['otifsku', 'SKU']]) { const I = clInd[k][cl]; if (I.n) gl.push({ cl, rot, p: I.p, M: clInd[k].M }); }
  let lo = Math.min(1, ...gl.map(l => Math.min(l.p, l.M))) - 0.02; lo = Math.max(0, Math.floor(lo * 50) / 50);
  const w = p => Math.max(0, (p - lo) / (1 - lo) * 100).toFixed(1);
  $('clGraf').innerHTML = gl.length ? `<div class="cl-graf">` + gl.map(l => `<div>${l.rot === 'PDV' ? badgeCl(l.cl) : ''}</div><div class="rt">${l.rot}</div>
      <div class="trk"><i style="width:${w(l.p)}%;background:${CL_COR[l.cl]};opacity:${l.rot === 'PDV' ? 1 : .6}"></i><b title="Meta ${fmtPct(l.M)}" style="left:${w(l.M)}%"></b></div>
      <div class="v ${l.p < l.M ? 'bad-t' : ''}">${fmtPct(l.p)}</div>`).join('') + `</div><p class="hint" style="margin-top:10px">Escala de ${fmtPct(lo)} a 100%. Meta OTIF PDV ${fmtPct(clInd.otif.M)} · SKU ${fmtPct(clInd.otifsku.M)}.</p>`
    : '<p class="sub">Sem entregas concluídas no filtro.</p>';
  // tabela comparativa
  const rmdCel = I => `<td class="n rmd">${fmtNota(I.media)}</td><td class="n rmd">${fmtNps(I.nps)}</td><td class="n rmd">${I.n ? fmtInt(I.n) : '–'}</td>`;
  const pc = (k, I) => `<td class="n ${isFinite(I.p) && I.p < clInd[k].M ? 'bad-t' : ''}">${fmtPct(I.p)}</td>`;
  $('tCluster').innerHTML = `<thead><tr><th>Cluster</th><th class="n">Clientes</th><th class="n">Receita</th><th class="n">% receita</th><th class="n">Receita base</th><th class="n">Variação R$</th><th class="n">Crescimento</th><th class="n">Entregas</th><th class="n">Drop size</th>${KS_CL.map(([, t]) => `<th class="n">${t}</th>`).join('')}<th class="n rmd">RMD nota</th><th class="n rmd">NPS RMD</th><th class="n rmd">Avaliações</th></tr></thead><tbody>` +
    clResumo.map(x => `<tr class="clicavel" data-cl="${esc(x.cl)}"><td>${badgeCl(x.cl)}</td><td class="n">${fmtInt(x.n)}</td><td class="n">${fmtR(x.rec)}</td><td class="n">${fmtPct(x.rec / totRec)}</td><td class="n">${fmtR(x.base)}</td><td class="n ${x.vari < 0 ? 'bad-t' : ''}">${fmtVar(x.vari)}</td><td class="n ${x.g < 0 ? 'bad-t' : ''}">${fmtCresc(x.g)}</td><td class="n">${fmtInt(x.ent)}</td><td class="n">${fmtR(x.drop)}</td>${KS_CL.map(([k]) => pc(k, clInd[k][x.cl])).join('')}${rmdCel(RM.porCl[x.cl])}</tr>`).join('') +
    `<tr class="tot"><td>Total</td><td class="n">${fmtInt(tot.n)}</td><td class="n">${fmtR(tot.rec)}</td><td class="n">100%</td><td class="n">${fmtR(tot.base)}</td><td class="n ${tot.vari < 0 ? 'bad-t' : ''}">${fmtVar(tot.vari)}</td><td class="n ${tot.g < 0 ? 'bad-t' : ''}">${fmtCresc(tot.g)}</td><td class="n">${fmtInt(tot.ent)}</td><td class="n">${fmtR(tot.drop)}</td>${KS_CL.map(([k]) => pc(k, clInd[k].tot)).join('')}${rmdCel(RM.tot)}</tr>` +
    `<tr class="meta"><td>Meta</td><td colspan="8"></td>${KS_CL.map(([k]) => `<td class="n">${fmtPct(clInd[k].M)}</td>`).join('')}<td class="rmd" colspan="3"></td></tr></tbody>`;
  $('tCluster').querySelectorAll('tr[data-cl]').forEach(tr => tr.onclick = () => abrirImpacto('cluster', tr.dataset.cl));
  clLista = lista.sort((a, b) => b.rec - a.rec);
  renderClientesCl(); renderRkCresc(C); renderMesCl(C);
}
const COLS_CLI_CL = [['Cliente', c => c.cliente + ' - ' + c.clienteNome], ['Unidade', c => c.unidade + ' - ' + c.unidadeNome], ['Vendedor', c => c.vendedor], ['Município', c => c.municipio],
  ['Cluster', c => c.cluster], ['Receita', c => fmtR(c.rec), 1], ['Receita base', c => fmtR(c.base), 1], ['Variação R$', c => fmtVar(c.vari), 1], ['Crescimento', c => fmtCresc(c.g), 1], ['Entregas', c => fmtInt(c.ent), 1],
  ['Drop size', c => fmtR(c.drop), 1], ['Volume (hl)', c => c.hl.toLocaleString('pt-BR', { maximumFractionDigits: 1 }), 1], ['OTIF PDV', c => fmtPct(c.otifP), 1], ['OTIF SKU', c => fmtPct(c.otifS), 1],
  ['RMD nota', c => fmtNota(c.rmdMedia), 1], ['NPS RMD', c => fmtNps(c.rmdNps), 1], ['Avaliações RMD', c => c.rmdN || '', 1]];
function renderClientesCl() {
  const b = $('clBusca').value.trim().toLowerCase(), lim = 400;
  const l = b ? clLista.filter(c => (c.cliente + ' ' + c.clienteNome + ' ' + c.municipio).toLowerCase().includes(b)) : clLista;
  $('clQtd').textContent = `(${fmtInt(l.length)})`;
  $('tClientesCl').innerHTML = `<thead><tr>${COLS_CLI_CL.map(c => `<th class="${c[2] ? 'n' : ''}">${c[0]}</th>`).join('')}</tr></thead><tbody>` +
    (l.slice(0, lim).map((c, i) => `<tr class="clicavel" data-i="${i}">${COLS_CLI_CL.map(([t, f, n]) => `<td class="${n ? 'n' : ''}${(t === 'OTIF PDV' && c.otifP < clInd.otif.M) || (t === 'OTIF SKU' && c.otifS < clInd.otifsku.M) ? ' bad-t' : ''}">${t === 'Cluster' ? badgeCl(c.cluster) : esc(f(c))}</td>`).join('')}</tr>`).join('') ||
      `<tr><td colspan="${COLS_CLI_CL.length}" class="sub">Nenhum cliente no filtro.</td></tr>`) +
    (l.length > lim ? `<tr><td colspan="${COLS_CLI_CL.length}" class="sub">Mostrando ${lim} de ${fmtInt(l.length)}. Exporte para ver todos.</td></tr>` : '') + '</tbody>';
  $('tClientesCl').querySelectorAll('tr[data-i]').forEach(tr => tr.onclick = () => abrirImpacto('cliente', l[+tr.dataset.i].cliente));
}
$('clBusca').addEventListener('input', renderClientesCl);
const clRk = { ord: 'rs', up: [], down: [] };
function renderRkCresc(C) {
  const top = +$('clRkTop').value, l = clLista.filter(c => c.base > 0 || c.atual > 0), pct = clRk.ord === 'pct';
  const minBase = pct ? (l.reduce((s, c) => s + c.base, 0) / (l.filter(c => c.base > 0).length || 1)) * 0.5 : 0;  // em %, só quem tinha volume (metade da média) para não destacar bases mínimas
  const chave = c => pct ? c.g : c.vari;
  const up = l.filter(c => c.vari > 0 && (!pct || c.base >= minBase)).sort((a, b) => chave(b) - chave(a) || b.vari - a.vari);
  const down = l.filter(c => c.vari < 0 && (!pct || c.base >= minBase)).sort((a, b) => chave(a) - chave(b) || a.vari - b.vari);
  clRk.up = up; clRk.down = down;
  const periodo = C.meio ? `${fmtData(diaMais(C.meio, 1))} a ${fmtData(C.fim)} contra ${fmtData(C.ini)} a ${fmtData(C.meio)} (provisório)` : `${fmtData(C.ini)} a ${fmtData(C.fim)} contra ${fmtData(C.bDe)} a ${fmtData(C.bAte)}`;
  $('clRkDesc').textContent = `Receita do período ${periodo}` + (pct ? ` · em %, só clientes com receita base a partir de ${fmtR(minBase)} (metade da média)` : '');
  const tot = l.reduce((s, c) => s + c.vari, 0);
  const desenha = (id, arr, sinal) => { const a = arr.slice(0, top), mx = Math.max(1, ...a.map(c => Math.abs(c.vari)));
    $(id).innerHTML = a.map((c, i) => `<li class="${i < 3 ? 'top' : ''} clicavel" data-k="${esc(c.cliente)}" title="Clique para ver os impactos">
      <div class="pos">${i + 1}</div>
      <div style="min-width:0"><div class="nome">${esc(c.cliente + ' - ' + c.clienteNome)}</div>
        <div class="info">${badgeCl(c.cluster)} ${fmtR(c.base)} → ${fmtR(c.atual)}${c.perdido ? ' · <b class="bad-t">sem compra no período</b>' : c.base === 0 ? ' · <b>cliente novo</b>' : ''} · ${esc(c.municipio || '')}</div>
        <div class="bar"><i style="width:${(Math.abs(c.vari) / mx * 100).toFixed(1)}%;background:${sinal > 0 ? 'var(--good-text, #1b7f4b)' : 'var(--crit-text, #c0392b)'}"></i></div></div>
      <div class="num">${pct ? `<b class="${sinal < 0 ? 'bad-t' : ''}">${fmtCresc(c.g)}</b><span>${fmtVar(c.vari)}</span>` : `<b class="${sinal < 0 ? 'bad-t' : ''}">${fmtVar(c.vari)}</b><span>${fmtCresc(c.g)}</span>`}</div></li>`).join('') ||
      '<li><div></div><div class="sub">Nenhum cliente.</div><div></div></li>';
    $(id).querySelectorAll('li[data-k]').forEach(li => li.onclick = () => abrirImpacto('cliente', li.dataset.k));
    return a.reduce((s, c) => s + c.vari, 0); };
  const su = desenha('clRkUp', up, 1), sd = desenha('clRkDown', down, -1);
  $('clRkFootUp').innerHTML = `${fmtInt(up.length)} clientes cresceram · os ${Math.min(top, up.length)} primeiros somam <b>${fmtVar(su)}</b>.`;
  $('clRkFootDown').innerHTML = `${fmtInt(down.length)} clientes caíram (${fmtInt(down.filter(c => c.perdido).length)} sem compra no período) · os ${Math.min(top, down.length)} primeiros somam <b>${fmtVar(sd)}</b>. Saldo de todos os clientes: <b class="${tot < 0 ? 'bad-t' : ''}">${fmtVar(tot)}</b>.`;
}
$('clRkOrd').querySelectorAll('button').forEach(b => b.onclick = () => { $('clRkOrd').querySelectorAll('button').forEach(x => x.classList.toggle('on', x === b)); clRk.ord = b.dataset.v; renderRkCresc(calcClusters()); });
$('clRkTop').onchange = () => renderRkCresc(calcClusters());
const colsRkCl = [['Cliente', c => c.cliente + ' - ' + c.clienteNome], ['Cluster', c => c.cluster], ['Vendedor', c => c.vendedor], ['Município', c => c.municipio],
  ['Receita base', c => c.base.toFixed(2).replace('.', ',')], ['Receita período', c => c.atual.toFixed(2).replace('.', ',')], ['Variação R$', c => c.vari.toFixed(2).replace('.', ',')], ['Crescimento', c => fmtCresc(c.g)]];
$('clExpUp').onclick = () => exportarCsv('clientes-maiores-crescimentos', colsRkCl, clRk.up);
$('clExpDown').onclick = () => exportarCsv('clientes-maiores-quedas', colsRkCl, clRk.down);
let clMes = { meses: [], linhas: [] };
function renderMesCl(C) {
  const un = $('fUnidade').value, ve = $('fVendedor').value, fc = $('fCluster').value, NOMES = [...CLUSTERS, SEM_CL];
  const m = new Map();
  for (const v of visitas) {
    if (!(v.receita > 0) || !v.ent || (un && v.unidade + ' - ' + v.unidadeNome !== un)) continue;
    const c = C.cli.get(v.unidade + '|' + v.cliente), cl = c ? c.cluster : SEM_CL;
    if ((ve && (c ? c.vendedor : v.vendedor) !== ve) || (fc && cl !== fc)) continue;
    const ym = v.ent.slice(0, 7); if (!m.has(ym)) m.set(ym, {}); const o = m.get(ym); o[cl] = (o[cl] || 0) + v.receita;
    if (!o._max || v.ent > o._max) o._max = v.ent; if (!o._min || v.ent < o._min) o._min = v.ent;
  }
  // mês parcial: a base não cobre o mês inteiro (dias úteis: tolera fim de semana nas pontas)
  const parcial = ym => { const o = m.get(ym), fimMes = diaMais(mesMais(ym + '-01', 1), -1); return nDias(o._max, fimMes) > 3 || nDias(ym + '-01', o._min) > 4; };
  const meses = [...m.keys()].sort(), cols = NOMES.filter(cl => meses.some(ym => m.get(ym)[cl]));
  const totM = ym => cols.reduce((s, cl) => s + (m.get(ym)[cl] || 0), 0);
  const varTx = (a, b) => b ? `<span class="${a < b ? 'bad-t' : ''}" style="font-size:12px"> ${fmtCresc((a - b) / b)}</span>` : '';
  clMes = { meses, cols, m };
  $('tClMes').innerHTML = meses.length ? `<thead><tr><th>Mês</th>${cols.map(cl => `<th class="n">${badgeCl(cl)}</th>`).join('')}<th class="n">Total</th></tr></thead><tbody>` +
    meses.map((ym, i) => `<tr><td>${fmtMes(ym)}${parcial(ym) ? ` <span class="sub">(parcial: ${fmtData(m.get(ym)._min).slice(0, 5)} a ${fmtData(m.get(ym)._max).slice(0, 5)})</span>` : ''}</td>${cols.map(cl => `<td class="n">${fmtR(m.get(ym)[cl] || 0)}${i ? varTx(m.get(ym)[cl] || 0, m.get(meses[i - 1])[cl] || 0) : ''}</td>`).join('')}<td class="n"><b>${fmtR(totM(ym))}</b>${i ? varTx(totM(ym), totM(meses[i - 1])) : ''}</td></tr>`).join('') + '</tbody>' +
    (meses.length === 1 ? `<tfoot><tr><td colspan="${cols.length + 2}" class="sub">Só há ${fmtMes(meses[0])} na base. Ao importar mais meses, a variação mês a mês aparece aqui.</td></tr></tfoot>` : '')
    : '<tbody><tr><td class="sub">Sem receita no filtro.</td></tr></tbody>';
}
$('clExpMes').onclick = () => exportarCsv('receita-mensal-por-cluster', [['Mês', ym => fmtMes(ym) + (clMes.m.get(ym)._max ? '' : '')], ...clMes.cols.map(cl => [cl, ym => (clMes.m.get(ym)[cl] || 0).toFixed(2).replace('.', ',')])], clMes.meses);
$('clExp').onclick = () => exportarCsv('clientes-cluster', COLS_CLI_CL, clLista);
$('clExpResumo').onclick = () => exportarCsv('comparacao-por-cluster', [['Cluster', x => x.cl], ['Clientes', x => x.n], ['Receita', x => x.rec.toFixed(2).replace('.', ',')], ['Receita base', x => x.base.toFixed(2).replace('.', ',')], ['Variação R$', x => x.vari.toFixed(2).replace('.', ',')], ['Crescimento', x => fmtCresc(x.g)], ['Entregas', x => x.ent], ['Drop size', x => x.drop.toFixed(2).replace('.', ',')],
  ...KS_CL.map(([k, t]) => [t, x => fmtPct(clInd[k][x.cl].p)]),
  ['RMD nota', x => fmtNota(indRmd(rmdAtual.filter(r => r.cluster === x.cl)).media)], ['NPS RMD', x => fmtNps(indRmd(rmdAtual.filter(r => r.cluster === x.cl)).nps)], ['Avaliações RMD', x => rmdAtual.filter(r => r.cluster === x.cl).length]], clResumo);
const lerRegua = () => ({ rec: Math.min(99, Math.max(1, +$('clRec').value || CL_PADRAO.rec)), cresc: +String($('clCresc').value).replace(',', '.') || 0,
  varCusto: $('clVarCusto').value, custo: Math.min(99, Math.max(0, +$('clCusto').value || 0)), modoBase: $('clModoBase').value, baseDe: $('clBaseDe').value, baseAte: $('clBaseAte').value });
['clRec', 'clCresc', 'clVarCusto', 'clCusto', 'clModoBase', 'clBaseDe', 'clBaseAte'].forEach(id => $(id).addEventListener('change', () => { metas.cluster = lerRegua(); renderAtual(); }));
$('btnReguaPadrao').onclick = () => { metas.cluster = { ...CL_PADRAO }; renderAtual(); };
$('btnSalvarCl').onclick = async () => {
  metas.cluster = lerRegua(); const d = new Date(); metas.clusterSalvo = d.toLocaleDateString('pt-BR') + ' ' + d.toLocaleTimeString('pt-BR').slice(0, 5);
  clSalva = { ...metas.cluster };
  const corpo = { padrao: metas.padrao, unidades: metas.unidades, salvo: metas.salvo, cluster: clSalva, clusterSalvo: metas.clusterSalvo };
  let ok = false;
  try { const r = await fetch(CFG.metas, { method: 'POST', headers: hdrPost({ 'Content-Type': 'application/json' }), body: JSON.stringify(corpo) }); ok = r.ok; } catch (e) {}
  try { localStorage.setItem('otif-metas', JSON.stringify(corpo)); } catch (e) {}
  aviso('', ok ? 'Régua dos clusters salva na pasta do painel (metas.json).' : 'Régua salva só neste navegador (servidor local indisponível).');
  renderAtual();
};

// ---------- RMD (Rate My Delivery): nota 1 a 5 por entrega ----------
let rmd = [], arquivosRmd = [];
async function lerXlsx(buf) {         // leitor mínimo de .xlsx (zip + XML) sem bibliotecas
  const dv = new DataView(buf), u8 = new Uint8Array(buf), td = new TextDecoder();
  let e = buf.byteLength - 22; while (e >= 0 && dv.getUint32(e, true) !== 0x06054b50) e--;
  if (e < 0) throw new Error('arquivo .xlsx inválido');
  const ents = {}; let p = dv.getUint32(e + 16, true);
  for (let i = 0, n = dv.getUint16(e + 10, true); i < n; i++) {
    const nl = dv.getUint16(p + 28, true), xl = dv.getUint16(p + 30, true), cl = dv.getUint16(p + 32, true);
    ents[td.decode(u8.subarray(p + 46, p + 46 + nl))] = { met: dv.getUint16(p + 10, true), csz: dv.getUint32(p + 20, true), off: dv.getUint32(p + 42, true) };
    p += 46 + nl + xl + cl;
  }
  const ler = async nome => { const x = ents[nome]; if (!x) return null;
    const ini = x.off + 30 + dv.getUint16(x.off + 26, true) + dv.getUint16(x.off + 28, true), dados = u8.subarray(ini, ini + x.csz);
    if (x.met === 0) return td.decode(dados);
    return await new Response(new Blob([dados]).stream().pipeThrough(new DecompressionStream('deflate-raw'))).text(); };
  const folha = Object.keys(ents).filter(n => /^xl\/worksheets\/sheet\d+\.xml$/.test(n)).sort((a, b) => parseInt(a.replace(/\D/g, '')) - parseInt(b.replace(/\D/g, '')))[0];
  if (!folha) throw new Error('planilha sem abas');
  const P = new DOMParser(), ss = await ler('xl/sharedStrings.xml');
  const tx = el => [...el.getElementsByTagNameNS('*', 't')].map(t => t.textContent).join('');
  const shared = ss ? [...P.parseFromString(ss, 'application/xml').getElementsByTagNameNS('*', 'si')].map(tx) : [];
  const col = ref => { const m = /^([A-Z]+)/.exec(ref || ''); if (!m) return -1; let n = 0; for (const ch of m[1]) n = n * 26 + ch.charCodeAt(0) - 64; return n - 1; };
  return [...P.parseFromString(await ler(folha), 'application/xml').getElementsByTagNameNS('*', 'row')].map(r => {
    const out = []; let j = 0;
    for (const c of r.getElementsByTagNameNS('*', 'c')) {
      const k = col(c.getAttribute('r')); if (k >= 0) j = k;
      const t = c.getAttribute('t'), v = c.getElementsByTagNameNS('*', 'v')[0];
      out[j++] = t === 'inlineStr' ? tx(c) : t === 's' ? (shared[+(v && v.textContent)] || '') : (v ? v.textContent : '');
    }
    return out;
  });
}
function processarRmd(arqs) {          // vários arquivos: a mesma avaliação repetida em outro arquivo conta uma vez
  const vist = new Map(), out = [];
  arqs.forEach((a, fi) => {
    const cab = (a.linhas[0] || []).map(x => String(x || '').trim()), ix = n => cab.indexOf(n);
    const I = { d: ix('Data da Avaliação'), n: ix('Avaliação'), c: ix('Classificação'), u: ix('Cod CDD'), p: ix('Cod PDV'), nome: ix('Nome PDV'), ped: ix('Pedido'), m: ix('Motivo'), mot: ix('Motorista'), mapa: ix('Mapa'), com: ix('Comentário') };
    if ([I.d, I.n, I.u, I.p].some(i => i < 0)) throw new Error(`colunas ausentes em ${a.nome} (precisa de Data da Avaliação, Avaliação, Cod CDD e Cod PDV)`);
    a.usados = 0;
    for (const r of a.linhas.slice(1)) {
      const nota = parseInt(r[I.n], 10), dv = String(r[I.d] || '').trim();
      const data = /^\d+(\.\d+)?$/.test(dv) ? new Date(Date.UTC(1899, 11, 30) + Math.floor(+dv) * 864e5).toISOString().slice(0, 10) : dataIso(dv);
      if (!data || !(nota >= 1 && nota <= 5)) continue;
      const g = i => i < 0 ? '' : String(r[i] ?? '').trim();
      const x = { data, nota, classe: g(I.c) || (nota === 5 ? 'Promotor' : nota === 4 ? 'Neutro' : 'Detrator'), unidade: g(I.u).replace(/\.0$/, ''), cliente: g(I.p).replace(/\.0$/, ''),
        nome: g(I.nome), pedido: g(I.ped).replace(/\.0$/, ''), motivo: g(I.m), motorista: g(I.mot), mapa: g(I.mapa), comentario: g(I.com) };
      const k = [x.data, x.unidade, x.cliente, x.pedido, x.mapa, x.nota, x.motivo, x.comentario].join('|');
      if (vist.has(k) && vist.get(k) !== fi) continue;
      vist.set(k, fi); out.push(x); a.usados++;
    }
  });
  return out;
}
async function carregarRmd() {
  const r = await fetch(CFG.rmd, { cache: 'no-store' }); if (!r.ok) return;
  const lista = await r.json();
  arquivosRmd = await Promise.all(lista.map(async a => {
    const resp = await fetch(urlArquivo(a.nome), { cache: 'no-store' });
    if (!resp.ok) throw new Error(`não foi possível abrir ${a.nome}`);
    return { nome: a.nome, tamanho: a.tamanho, ordem: (a.alterado || '').replace('T', ' '), linhas: await lerXlsx(await resp.arrayBuffer()) };
  }));
  rmd = processarRmd(arquivosRmd);
  if (['clusters', 'importar'].includes(viewAtual())) renderAtual();
}
async function importarRmd(f) {
  const buf = await f.arrayBuffer(), linhas = await lerXlsx(buf);
  processarRmd([{ nome: f.name, linhas }]);        // confere as colunas antes de salvar
  let salvo = false, nome = f.name;
  try { const r = await fetch(CFG.importar + '?nome=' + encodeURIComponent(f.name), { method: 'POST', headers: hdrPost(), body: buf }); if (r.ok) { nome = (await r.json()).nome; salvo = true; } } catch (e) {}
  if (salvo) await carregarRmd();
  else { arquivosRmd = arquivosRmd.filter(a => a.nome !== nome).concat([{ nome, tamanho: f.size, ordem: new Date().toISOString().slice(0, 19).replace('T', ' '), linhas }]); rmd = processarRmd(arquivosRmd); }
  const a = arquivosRmd.find(x => x.nome === nome);
  aviso('', `Planilha do RMD <b>${esc(nome)}</b> importada${salvo ? ' e salva na pasta' : ' (só nesta tela)'}: ${fmtInt(a ? a.usados : 0)} avaliações. Veja na aba <b>Clusters</b>.`);
  location.hash = '#clusters';
}
const indRmd = l => { const n = l.length, p = l.filter(x => x.classe === 'Promotor').length, d = l.filter(x => x.classe === 'Detrator').length;
  return { n, prom: p, det: d, media: n ? l.reduce((s, x) => s + x.nota, 0) / n : NaN, nps: n ? (p - d) / n : NaN }; };
const fmtNota = v => isFinite(v) ? v.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : '–';
const fmtNps = v => isFinite(v) ? (v * 100).toLocaleString('pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) : '–';
// avaliações do RMD no filtro (período, unidade, vendedor e cluster do cliente)
function rmdFiltrado(C) {
  const de = $('fDe').value, ate = $('fAte').value, un = $('fUnidade').value.split(' - ')[0], ve = $('fVendedor').value, fc = $('fCluster').value;
  return rmd.filter(x => (!de || x.data >= de) && (!ate || x.data <= ate) && (!un || x.unidade === un)).map(x => {
    const c = C.cli.get(x.unidade + '|' + x.cliente); return { ...x, cluster: c ? c.cluster : SEM_CL, vendedor: c ? c.vendedor : '' };
  }).filter(x => (!ve || x.vendedor === ve) && (!fc || x.cluster === fc));
}
let rmdAtual = [];
function renderRmdClusters(C, lista) {
  const R = rmdAtual = rmdFiltrado(C), NOMES = [...CLUSTERS, SEM_CL];
  const porCl = {}; NOMES.forEach(cl => porCl[cl] = indRmd(R.filter(x => x.cluster === cl)));
  const porCli = new Map(); R.forEach(x => { const k = x.unidade + '|' + x.cliente; if (!porCli.has(k)) porCli.set(k, []); porCli.get(k).push(x); });
  lista.forEach(c => { const I = indRmd(porCli.get(c.chave) || []); c.rmdN = I.n; c.rmdMedia = I.media; c.rmdNps = I.nps; });
  const datas = R.map(x => x.data).sort(), uns = [...new Set(rmd.map(x => x.unidade))].sort();
  $('clRmdInfo').innerHTML = !rmd.length ? 'Nenhuma planilha do RMD na pasta. Importe o .xlsx exportado do Rate My Delivery na aba Importar planilha.'
    : `${fmtInt(R.length)} avaliações no filtro${datas.length ? ` (${fmtData(datas[0])} a ${fmtData(datas[datas.length - 1])})` : ''} · RMD carregado para a(s) unidade(s) ${uns.join(', ')}. NPS = % promotores (nota 5) − % detratores (notas 1 a 3).` +
      (R.length && R.filter(x => x.cluster === SEM_CL).length ? ` ${fmtInt(R.filter(x => x.cluster === SEM_CL).length)} avaliações de clientes sem venda no período ficam em "${SEM_CL}".` : '');
  // motivos dos detratores por cluster
  const det = R.filter(x => x.classe === 'Detrator'), mots = [...new Set(det.map(x => x.motivo || 'Sem motivo'))];
  const cnt = (m, cl) => det.filter(x => (x.motivo || 'Sem motivo') === m && (!cl || x.cluster === cl)).length;
  const cols = NOMES.filter(cl => det.some(x => x.cluster === cl));
  $('tRmdMot').innerHTML = det.length ? `<thead><tr><th>Motivo</th>${cols.map(cl => `<th class="n">${badgeCl(cl)}</th>`).join('')}<th class="n">Total</th></tr></thead><tbody>` +
    mots.sort((a, b) => cnt(b) - cnt(a)).map(m => `<tr><td>${esc(m)}</td>${cols.map(cl => `<td class="n">${fmtInt(cnt(m, cl)) || ''}</td>`).join('')}<td class="n"><b>${fmtInt(cnt(m))}</b></td></tr>`).join('') +
    `<tr><td><b>Detratores</b></td>${cols.map(cl => `<td class="n"><b>${fmtInt(porCl[cl].det)}</b> <span class="sub">de ${fmtInt(porCl[cl].n)}</span></td>`).join('')}<td class="n"><b>${fmtInt(det.length)}</b></td></tr></tbody>`
    : '<tbody><tr><td class="sub">Nenhum detrator no filtro.</td></tr></tbody>';
  return { porCl, tot: indRmd(R) };
}
$('clExpRmd').onclick = () => exportarCsv('rmd-avaliacoes-por-cluster', [['Data', x => fmtData(x.data)], ['Unidade', x => x.unidade], ['Cliente', x => x.cliente + ' - ' + x.nome], ['Cluster', x => x.cluster],
  ['Vendedor', x => x.vendedor], ['Pedido', x => x.pedido], ['Mapa', x => x.mapa], ['Motorista', x => x.motorista], ['Nota', x => x.nota], ['Classificação', x => x.classe], ['Motivo', x => x.motivo], ['Comentário', x => x.comentario]], rmdAtual);

iniciar();
})();
