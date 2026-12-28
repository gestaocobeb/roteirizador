<?php /* Corpo do painel OTIF (HTML); a lógica fica em public/assets/js/otif.js. */ ?>
<div class="topbar"><div class="in">
  <div class="logo"><img src="<?= e(asset('img/logo-cobeb.png')) ?>" alt="COBEB Distribuidora"></div>
  <nav>
    <a href="#ontime" data-v="ontime">On Time</a>
    <a href="#sku" data-v="sku">On Time SKU</a>
    <a href="#infull" data-v="infull">In Full</a>
    <a href="#infullsku" data-v="infullsku">In Full SKU</a>
    <a href="#otif" data-v="otif">OTIF</a>
    <a href="#otifsku" data-v="otifsku">OTIF SKU</a>
    <a href="#clusters" data-v="clusters">Clusters</a>
    <a href="#metas" data-v="metas">Metas</a>
    <a href="#importar" data-v="importar">Importar planilha</a>
  </nav>
  <button id="btnTema" title="Alternar tema claro/escuro">Tema</button>
</div></div>

<div class="hero"><div class="in">
  <h1>On Time</h1>
  <p id="heroSub">Visitas entregues no prazo</p>
</div></div>

<main>
  <div id="msg"></div>
  <div id="drop" class="hidden">
    <strong>Arraste o CSV consulta-pedidos aqui</strong> ou clique para escolher
    <input type="file" id="arquivo" accept=".csv,text/csv,.xlsx" class="hidden">
  </div>

  <section id="conteudo" class="hidden">
    <div class="filters">
      <label>Mês <select id="fMes"></select></label>
      <label>De <input type="date" id="fDe"></label>
      <label>Até <input type="date" id="fAte"></label>
      <label>Unidade <select id="fUnidade"></select></label>
      <label>Vendedor <select id="fVendedor"></select></label>
      <label>Cluster <select id="fCluster"></select></label>
      <button id="btnLimpar">Limpar filtros</button>
    </div>
    <div id="diaChip" class="aviso hidden"></div>

    <div id="v-ontime">
    <div class="kpi-bar"><button data-img-kpi="kpis">Baixar imagem dos indicadores</button></div>
    <div class="kpis" id="kpis"></div>

    <div class="card" style="margin-bottom:12px">
      <div class="row"><div><h2><span data-t="nome"></span> por dia de entrega</h2>
      <p class="hint" style="margin:0">Percentual de visitas <span data-t="okW"></span>. Linha tracejada = meta.</p></div><button data-img="chartDia">Baixar imagem</button></div>
      <div class="chart" id="chartDia"></div>
    </div>

    <div class="grid2">
      <div class="card">
        <h2>Por dia</h2>
        <p class="hint">Tabela do gráfico acima.</p>
        <div class="scroll"><table id="tDia"></table></div>
      </div>
      <div class="card">
        <h2>Por vendedor</h2>
        <p class="hint">Do pior <span data-t="nome"></span> para o melhor. Clique no cabeçalho para reordenar. <b>Clique no vendedor para ver os impactos.</b></p>
        <div class="scroll"><table id="tVendedor"></table></div>
      </div>
    </div>

    <div class="card" style="margin-bottom:12px">
      <h2>Por município</h2>
      <p class="hint">Do pior <span data-t="nome"></span> para o melhor. Clique no cabeçalho para reordenar. <b>Clique no município para ver os impactos.</b></p>
      <div class="scroll" style="max-height:420px"><table id="tMunicipio"></table></div>
    </div>
    <div class="mt-slot" data-v="ontime"></div>
    <div class="rk-slot" data-v="ontime"></div>

    <div class="card" style="margin-bottom:12px">
      <div class="row">
        <div>
          <h2>Visitas <span data-t="foraW"></span></h2>
          <p class="hint" style="margin:0"><span data-t="foraHint"></span> <b>Clique na linha para ver os impactos do cliente.</b></p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
          <input type="search" id="busca" placeholder="Buscar cliente, mapa, pedido...">
          <button id="btnExportar">Exportar CSV</button>
        </div>
      </div>
      <div class="scroll wide"><table id="tFora"></table></div>
    </div>

    <div class="card">
      <h2>Regra do <span data-t="nome"></span></h2>
      <ol class="regras sub" data-fam="infull">
        <li>Mesmas regras de base do On Time: só <b>ENTREGA</b> (coluna G); ignora setor 12 e acima de 600 (coluna AO); só VENDA e BONIFICACAO (coluna AI).</li>
        <li><b>Todo pedido de entrega que não foi entregue conta como falta</b> (coluna H): CANCELADO, FATURADO_NF_CANCELADA, REJEITADO, FATURADO_NF_DEVOLVIDA e pedidos ainda não entregues com a Data entrega já vencida na data da exportação do relatório. No On Time os cancelados/rejeitados continuam ignorados.</li>
        <li><b>Coluna I (Situação atend. pedido)</b>: ATENDIDO = pedido completo; ATENDIDO_PARCIAL (ou outro valor) = pedido com falta.</li>
        <li><b>Por visita</b>: unidade + cliente + data do pedido (Data entrada) + mapa (Itinerário). A visita só é completa se todos os pedidos dela forem ATENDIDO.</li>
        <li>Entram visitas com todos os pedidos já resolvidos (entregues ou não entregues); visitas com pedido ainda dentro da data ficam como pendentes. Pedidos cancelados sem mapa formam uma visita própria (cliente + data do pedido). <i>Regra inicial, a confirmar.</i></li>
      </ol>
      <ol class="regras sub" data-fam="otif">
        <li><b>OTIF = On Time e In Full ao mesmo tempo</b>: a visita só é OTIF se foi entregue no prazo (regra do On Time) <b>e</b> completa (regra do In Full).</li>
        <li>Base: a mesma do In Full. Todo pedido de entrega entra, inclusive cancelado, rejeitado, devolvido e vencido sem entrega, que contam como falha.</li>
        <li>No prazo: Idade (coluna V) = 0 e sem PRESERVADO (coluna W), nos pedidos entregues da visita.</li>
        <li>Completa: todos os pedidos ATENDIDO (coluna I) e nenhum pedido não entregue.</li>
        <li>Entram visitas com todos os pedidos já resolvidos; as demais ficam como pendentes. <i>Regra inicial, a confirmar.</i></li>
      </ol>
      <ol class="regras sub" data-fam="ontime">
        <li><b>Coluna G (Tipo pedido)</b>: só ENTREGA. REPOSICAO é desconsiderado.</li>
        <li><b>Coluna H (Situação pedido)</b>: CANCELADO, FATURADO_NF_CANCELADA e REJEITADO são ignorados.</li>
        <li><b>Coluna AO (Cód. setor)</b>: setor 12 e setores acima de 600 (ex.: 991 Eventos, 994 Movimentações Logísticas) são ignorados.</li>
        <li><b>Coluna AI (Desc. tipo movimento)</b>: só VENDA e BONIFICACAO. Simples remessa, perda de mercadoria, outras saídas e transferência são ignorados.</li>
        <li><b>Coluna V (Idade)</b>: idade 0 = no prazo; 1 dia ou mais no buffer = fora do prazo.</li>
        <li><b>Coluna W (Tipo buffer)</b>: PRESERVADO = fora do prazo.</li>
        <li><b>Por visita</b>: unidade + cliente + data do pedido (Data entrada) + mapa (Itinerário). Se um pedido da visita está fora do prazo, a visita inteira está.</li>
        <li>Entram só visitas concluídas (todos os pedidos ENTREGUE ou FATURADO_NF_DEVOLVIDA); as demais ficam como pendentes.</li>
      </ol>
      <p class="sub" id="resumoIgnorados" data-fam="ontime" style="margin:12px 0 0"></p>
    </div>
    </div>

    <!-- ============ ON TIME SKU ============ -->
    <div id="v-sku" class="hidden">
      <div class="kpi-bar"><button data-img-kpi="kpisSku">Baixar imagem dos indicadores</button></div>
      <div class="kpis" id="kpisSku"></div>

      <div class="card" style="margin-bottom:12px">
        <div class="row"><div><h2><span data-t="nome"></span> por dia de entrega</h2>
        <p class="hint" style="margin:0">Percentual de SKUs (pedido + produto) <span data-t="okW"></span>. Linha tracejada = meta.</p></div><button data-img="chartSkuDia">Baixar imagem</button></div>
        <div class="chart" id="chartSkuDia"></div>
      </div>

      <div class="grid2">
        <div class="card">
          <h2>Por dia</h2>
          <p class="hint">Tabela do gráfico acima.</p>
          <div class="scroll"><table id="tSkuDia"></table></div>
        </div>
        <div class="card">
          <h2>Por vendedor</h2>
          <p class="hint">Do pior <span data-t="nome"></span> para o melhor. Clique no cabeçalho para reordenar. <b>Clique no vendedor para ver os impactos.</b></p>
          <div class="scroll"><table id="tSkuVendedor"></table></div>
        </div>
      </div>

      <div class="card" style="margin-bottom:12px">
      <h2>Por município</h2>
      <p class="hint">Do pior <span data-t="nome"></span> para o melhor. Clique no cabeçalho para reordenar. <b>Clique no município para ver os impactos.</b></p>
      <div class="scroll" style="max-height:420px"><table id="tSkuMunicipio"></table></div>
    </div>
      <div class="mt-slot" data-v="sku"></div>
      <div class="rk-slot" data-v="sku"></div>

      <div id="blocoMotivos" class="card rk-card hidden" style="margin-bottom:12px">
        <div class="rk-head" style="align-items:flex-end;flex-wrap:wrap">
          <div><h2 id="mtTitulo">Ranking de motivos</h2><p class="hint" style="margin:2px 0 0" id="mtDesc"></p></div>
          <div class="rk-ctrl">
            <div class="grp">Agrupar por<div class="seg" id="mtNivel"><button data-v="det" class="on">Motivo detalhado</button><button data-v="grupo">Grupo</button></div></div>
            <button id="mtExportar">Exportar CSV</button>
            <button data-img-el="blocoMotivos">Baixar imagem</button>
          </div>
        </div>
        <div class="scroll" style="max-height:560px"><ol class="rk" id="mtLista"></ol></div>
        <div class="rk-foot" id="mtFoot"></div>
      </div>

      <div class="card" style="margin-bottom:12px">
        <div class="row">
          <div>
            <h2>Por produto</h2>
            <p class="hint" style="margin:0"><span data-t="nome"></span> de cada produto: quantas vezes ele saiu em pedidos e quantas ficou <span data-t="foraW"></span>. Ordenado pelos SKUs <span data-t="foraW"></span>. <b>Clique no produto para ver os impactos.</b></p>
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap">
            <input type="search" id="buscaSku" placeholder="Buscar produto...">
            <button id="btnExportarSku">Exportar CSV</button>
          </div>
        </div>
        <div class="scroll wide" style="max-height:520px"><table id="tProdutos"></table></div>
      </div>

      <div class="card">
        <h2>Regra do <span data-t="nome"></span></h2>
        <ol class="regras sub" data-fam="infull">
          <li>Mesmas regras de base: só <b>ENTREGA</b> (coluna G); ignora setor 12 e acima de 600 (coluna AO); só VENDA e BONIFICACAO (coluna AI).</li>
          <li><b>Todo pedido de entrega que não foi entregue conta como falta</b> (coluna H): todos os SKUs de pedidos CANCELADO, FATURADO_NF_CANCELADA, REJEITADO, FATURADO_NF_DEVOLVIDA ou vencidos sem entrega.</li>
          <li><b>Cada SKU = pedido + produto</b> (Cód. produto, coluna BL). Linhas repetidas do mesmo produto no mesmo pedido contam uma vez.</li>
          <li><b>Coluna BT (Situação atend. item)</b>: ATENDIDO = SKU completo; FALTA ou ANULADO = SKU com falta.</li>
          <li>A regra da coluna I do On Time SKU <b>não</b> vale aqui: os pedidos com atendimento parcial entram, porque são eles que mostram a falta.</li>
          <li>Entram SKUs de pedidos entregues e de não entregues; pedidos ainda dentro da data ficam como pendentes. <i>Regra inicial, a confirmar.</i></li>
        </ol>
        <ol class="regras sub" data-fam="otif">
          <li><b>OTIF SKU = On Time e In Full ao mesmo tempo</b> para cada SKU (pedido + produto): pedido no prazo (Idade = 0, sem PRESERVADO) <b>e</b> item ATENDIDO (coluna BT).</li>
          <li>Base: a mesma do In Full SKU. Os pedidos com atendimento parcial entram (a regra da coluna I do On Time SKU não vale aqui), e SKUs de pedidos não entregues contam como falha.</li>
          <li>Entram SKUs de pedidos já resolvidos; os demais ficam como pendentes. <i>Regra inicial, a confirmar.</i></li>
        </ol>
        <ol class="regras sub" data-fam="ontime">
          <li>Mesmas regras do On Time por visita: só <b>ENTREGA</b> (coluna G); ignora CANCELADO, FATURADO_NF_CANCELADA e REJEITADO (coluna H); ignora setor 12 e acima de 600 (coluna AO); só VENDA e BONIFICACAO (coluna AI); <b>Idade (V) = 0</b> é no prazo; <b>PRESERVADO (W)</b> é fora.</li>
          <li><b>Cada SKU = pedido + produto</b> (Cód. produto, coluna BL). Linhas repetidas do mesmo produto no mesmo pedido contam uma vez.</li>
          <li>O prazo é do pedido: todos os SKUs de um pedido que passou pelo buffer ficam fora do prazo.</li>
          <li><b>Coluna I (Situação atend. pedido)</b>: pedidos com FALTA, ANULADO, ATENDIDO_PARCIAL ou AGUARDANDO_ALOCACAO são ignorados no On Time SKU (todos os SKUs do pedido saem da conta).</li>
          <li>Entram só SKUs de pedidos concluídos (ENTREGUE ou FATURADO_NF_DEVOLVIDA).</li>
        </ol>
        <p class="sub" id="resumoIgnSku" data-fam="ontime" style="margin:12px 0 0"></p>
      </div>
    </div>
    <!-- ============ RANKING ============ -->
    <div id="v-ranking">
      <div class="card rk-bar">
        <div>
          <h2 style="margin:0" id="rkTitulo">Ranking</h2>
          <p class="hint" style="margin:2px 0 0" id="rkDesc"></p>
        </div>
        <div class="rk-ctrl">
          <div class="grp">Visão<div class="seg" id="rkModo"><button data-v="ofensores" class="on">Maiores ofensores</button><button data-v="destaques">Destaques</button></div></div>
          <label class="grp">Mostrar <select id="rkTop"><option value="10">Top 10</option><option value="20">Top 20</option><option value="50">Top 50</option></select></label>
          <button data-img-el="v-ranking">Baixar imagem</button>
        </div>
      </div>
      <div class="kpis" id="kpisRk"></div>
      <div class="rk-grid">
        <div class="card rk-card"><div class="rk-head"><div><h2>Clientes</h2><span class="tag" id="rkTagCli"></span></div><button data-exp="cli">Exportar CSV</button></div><ol class="rk" id="rkCli"></ol><div class="rk-foot" id="rkFootCli"></div></div>
        <div class="card rk-card"><div class="rk-head"><div><h2>Produtos</h2><span class="tag" data-t="nomeSku"></span></div><button data-exp="prod">Exportar CSV</button></div><ol class="rk" id="rkProd"></ol><div class="rk-foot" id="rkFootProd"></div></div>
        <div class="card rk-card"><div class="rk-head"><div><h2>Vendedores</h2><span class="tag" id="rkTagVend"></span></div><button data-exp="vend">Exportar CSV</button></div><ol class="rk" id="rkVend"></ol><div class="rk-foot" id="rkFootVend"></div></div>
      </div>
      <p class="hint"><b>Maiores ofensores</b>: ordenado pela quantidade de falhas. "p.p." = quanto aquele item tira do indicador geral (pontos percentuais). <b>Destaques</b>: melhor resultado entre quem tem volume igual ou acima da média do grupo. Produtos usam sempre a base SKU (visita não tem produto). Clique em cliente, produto ou vendedor para ver os impactos.</p>
    </div>
    <div id="v-clusters" class="hidden">
      <div class="card" style="margin-bottom:12px">
        <div class="row"><div><h2>Régua dos clusters</h2>
          <p class="hint" style="margin:0">Cada cliente é classificado <b>dentro da sua unidade</b>, no período dos filtros De/Até. <b>Receita</b> = valor líquido dos itens atendidos em pedidos de VENDA entregues. <b>Crescimento</b> = receita do período contra o período base. <b>Custo de servir</b> = drop size (receita por entrega): cliente com drop size entre os mais baixos desce um nível.</p></div>
          <div style="display:flex;gap:8px;align-items:center"><span class="sub" id="clStatus"></span><button id="btnSalvarCl" class="primario">Salvar régua</button></div></div>
        <div class="filters" style="margin:12px 0 0">
          <label>Receita alta: top % dos clientes <input type="number" id="clRec" min="1" max="99" step="1" style="width:100px"></label>
          <label>Crescendo: acima de (%) <input type="number" id="clCresc" step="1" style="width:100px"></label>
          <label>Custo de servir <select id="clVarCusto"><option value="drop">Drop size baixo (R$ por entrega)</option><option value="nenhum">Não usar</option></select></label>
          <label>Custo alto: % dos clientes <input type="number" id="clCusto" min="0" max="99" step="1" style="width:100px"></label>
          <label>Comparar com <select id="clModoBase"><option value="anterior">Período anterior (mês anterior)</option><option value="ano">Mesmo período do ano anterior</option><option value="manual">Datas escolhidas</option></select></label>
          <label>Base do crescimento: de <input type="date" id="clBaseDe"></label>
          <label>até <input type="date" id="clBaseAte"></label>
          <button id="btnReguaPadrao">Régua padrão</button>
        </div>
        <div id="clAviso" style="margin-top:10px"></div>
      </div>
      <div class="card" style="margin-bottom:12px"><h2>O que significa cada cluster</h2><p class="hint">Os nomes vêm do inglês. A regra abaixo é a régua atual desta tela; ao mudar a régua, o texto acompanha.</p><div class="cl-glos" id="clGlossario"></div></div>
      <div class="kpis" id="clKpis"></div>
      <div class="grid2">
        <div class="card"><h2>Matriz receita × crescimento</h2><p class="hint">Clientes com venda no período, antes do ajuste por custo de servir. <span id="clRebaixa"></span></p><div class="cl-mat" id="clMatriz"></div></div>
        <div class="card"><h2>OTIF por cluster</h2><p class="hint">PDV e SKU no filtro atual. O traço é a meta.</p><div id="clGraf"></div></div>
      </div>
      <div class="card" style="margin-bottom:12px"><div class="row"><div><h2>Comparação por cluster</h2><p class="hint" style="margin:0">Indicadores centrados no cliente, por cluster. Clique no cluster para ver clientes, produtos e vendedores que mais impactam o OTIF dele.</p></div><button id="clExpResumo">Exportar CSV</button></div>
        <div class="scroll wide"><table id="tCluster"></table></div></div>
      <div class="card rk-bar" style="margin-bottom:12px">
        <div><h2 style="margin:0">Ranking de crescimento e queda por cliente</h2><p class="hint" style="margin:2px 0 0" id="clRkDesc"></p></div>
        <div class="rk-ctrl">
          <div class="grp">Ordenar por<div class="seg" id="clRkOrd"><button data-v="rs" class="on">Variação R$</button><button data-v="pct">Variação %</button></div></div>
          <label class="grp">Mostrar <select id="clRkTop"><option value="10">Top 10</option><option value="20">Top 20</option><option value="50">Top 50</option></select></label>
        </div>
      </div>
      <div class="grid2">
        <div class="card rk-card"><div class="rk-head"><div><h2>Maiores crescimentos</h2><span class="tag">receita subiu</span></div><button id="clExpUp">Exportar CSV</button></div><ol class="rk" id="clRkUp"></ol><div class="rk-foot" id="clRkFootUp"></div></div>
        <div class="card rk-card"><div class="rk-head"><div><h2>Maiores quedas</h2><span class="tag">receita caiu</span></div><button id="clExpDown">Exportar CSV</button></div><ol class="rk" id="clRkDown"></ol><div class="rk-foot" id="clRkFootDown"></div></div>
      </div>
      <div class="card" style="margin-bottom:12px"><div class="row"><div><h2>Evolução mensal da receita por cluster</h2><p class="hint" style="margin:0">Todos os meses da base, com os clientes no cluster atual. Variação contra o mês anterior. Respeita os filtros de unidade, vendedor e cluster.</p></div><button id="clExpMes">Exportar CSV</button></div>
        <div class="scroll wide"><table id="tClMes"></table></div></div>
      <div class="card"><div class="row"><div><h2>Clientes e cluster <span class="sub" id="clQtd"></span></h2><p class="hint" style="margin:0">Lista para atualizar o cluster no sistema. Clique no cliente para ver os impactos.</p></div>
        <div style="display:flex;gap:8px;align-items:center"><input type="search" id="clBusca" placeholder="Buscar cliente..."><button id="clExp">Exportar cliente × cluster</button></div></div>
        <div class="scroll wide" style="max-height:520px"><table id="tClientesCl"></table></div></div>
      <div class="card" style="margin-top:12px"><div class="row"><div><h2>Motivos dos detratores do RMD por cluster</h2><p class="hint" style="margin:0" id="clRmdInfo"></p></div><button id="clExpRmd">Exportar avaliações</button></div>
        <div class="scroll wide"><table id="tRmdMot"></table></div></div>
    </div>
  </section>

  <!-- ============ IMPORTAR ============ -->
  <section id="v-metas" class="hidden">
    <div class="card">
      <div class="row">
        <div><h2>Metas por unidade (revenda)</h2>
          <p class="hint" style="margin:0">Informe as metas de cada unidade. Campo vazio (número em cinza) usa a meta da linha <b>Padrão</b>. Com o filtro "Unidade = Todas" e mais de uma unidade, a meta exibida é a <b>média simples</b> das metas das unidades.</p></div>
        <div style="display:flex;gap:8px;align-items:center"><span class="sub" id="metasStatus"></span><button id="btnSalvarMetas" class="primario">Salvar metas</button></div>
      </div>
      <div class="scroll wide"><table id="tMetas"></table></div>
    </div>
  </section>

  <section id="v-importar" class="hidden">
    <div class="card" style="margin-bottom:12px">
      <h2>Importar planilha</h2>
      <p class="hint">Envie o relatório <b>consulta-pedidos</b> exportado do Promax em CSV, ou a planilha do <b>RMD</b> (Rate My Delivery, .xlsx) para a aba Clusters. Cada planilha importada é <b>somada à base</b>: pedidos novos entram e, se um pedido já existia, vale a informação do relatório exportado por último.</p>
      <div id="dropImp" class="imp-zona">
        <div class="ico">⤒</div>
        <strong>Arraste o arquivo CSV aqui</strong>
        <span>ou</span><br>
        <button id="btnImportar" class="primario">Escolher arquivo</button>
      </div>
      <div class="passos">
        <div><b>1</b>No Promax, exporte a <b style="all:unset;font-weight:600">consulta de pedidos</b> em CSV.</div>
        <div><b>2</b>Arraste o arquivo acima ou clique em <i>Escolher arquivo</i>.</div>
        <div><b>3</b>O painel confere as colunas, atualiza a base e abre o On Time.</div>
      </div>
    </div>
    <div class="card">
      <div class="row"><div><h2>Relatórios que formam a base</h2><p class="hint" style="margin:0">Do exportado por último para o mais antigo. Todos são usados juntos; "Pedidos usados" mostra quantos pedidos de cada um valem hoje.</p></div></div>
      <div class="scroll wide"><table id="tArquivos"></table></div>
    </div>
    <div class="card" id="cardExpurgos" style="margin-top:12px">
      <div class="row"><div><h2>Expurgos</h2><p class="hint" style="margin:0">Cliente expurgado no dia: todos os pedidos dele com essa <b>Data entrega</b> ficam fora do resultado (On Time, In Full, OTIF, SKU, rankings e clusters). Os relatórios não são alterados; remover o expurgo volta o cliente para a conta. Só o administrador expurga.</p></div></div>
      <form id="fExpurgo" class="hidden" style="display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;margin:12px 0" autocomplete="off">
        <label class="sub">Revenda<br><select id="exRevenda" required></select></label>
        <label class="sub">Cód. cliente<br><input id="exCliente" inputmode="numeric" pattern="\d{1,9}" maxlength="9" required style="width:120px"></label>
        <label class="sub">Data entrega<br><input id="exData" type="date" required></label>
        <label class="sub" style="flex:1;min-width:220px">Motivo<br><input id="exMotivo" maxlength="255" minlength="3" required style="width:100%" placeholder="Ex.: cliente fechado, pedido duplicado..."></label>
        <button type="submit" class="primario">Expurgar</button>
      </form>
      <form id="fExpurgoLote" class="hidden" style="display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;margin:0 0 12px;padding-top:12px;border-top:1px solid var(--border)" autocomplete="off">
        <label class="sub">Subir em lote (.xlsx ou .csv: Revenda, Cód. cliente, Data entrega, Motivo)<br><input id="exArquivo" type="file" accept=".xlsx,.xlsm,.csv" required></label>
        <label class="sub" style="flex:1;min-width:220px">Motivo para as linhas sem motivo (opcional)<br><input id="exMotivoLote" maxlength="255" style="width:100%" placeholder="Ex.: cliente fechado"></label>
        <button type="submit" class="primario">Enviar planilha</button>
        <button type="button" id="btnModeloExpurgo">Baixar modelo</button>
      </form>
      <p class="sub" id="exStatus"></p>
      <div class="scroll wide"><table id="tExpurgos"></table></div>
    </div>
  </section>
</main>
<div id="modal" class="modal hidden" role="dialog" aria-modal="true">
  <div class="caixa">
    <div class="topo">
      <div><button id="mVoltar" class="hidden" style="margin-bottom:6px">← Voltar</button><h2 id="mTitulo"></h2><p class="sub" id="mSub" style="margin:4px 0 0"></p></div>
      <button class="fechar" id="mFechar" title="Fechar (Esc)">✕</button>
    </div>
    <div id="mCorpo"></div>
  </div>
</div>
<footer>COBEB Distribuidora · Painel OTIF</footer>

