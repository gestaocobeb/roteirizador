<?php /* Aba OTIF: o painel roda numa página própria (otif/painel) dentro do iframe, com CSS próprio. */ ?>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-3">
    <div>
        <h1 class="h3 mb-1">OTIF</h1>
        <p class="text-muted mb-0">On Time, In Full e OTIF por visita e por SKU, rankings, motivos, clusters de clientes e RMD, a partir do consulta-pedidos do Promax.</p>
    </div>
    <a class="btn btn-sm btn-outline-secondary" href="<?= e(base_url('otif/painel')) ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Abrir em tela cheia</a>
</div>

<iframe src="<?= e(base_url('otif/painel')) ?>" title="Painel OTIF" class="w-100 border rounded bg-white"
        style="height: calc(100vh - 230px); min-height: 640px;"></iframe>
