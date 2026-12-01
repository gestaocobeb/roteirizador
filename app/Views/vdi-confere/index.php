<?php

use App\Helpers\VdiConfere;

$fmtInt = fn ($v) => number_format((float) $v, 0, ',', '.');
$fmtValor = fn ($v) => 'R$ ' . number_format((float) $v, 2, ',', '.');
$fmtPct = fn ($v) => number_format((float) $v, 0, ',', '.') . '%';
$fmt1 = fn ($v) => number_format((float) $v, 1, ',', '.');
$corGrupo = [
    VdiConfere::MAIS_VDE => 'primary',
    VdiConfere::MAIS_VDI => 'success',
    VdiConfere::IGUAL => 'secondary',
    VdiConfere::SEM_COMPRA => 'dark',
];
?>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-3">
    <div>
        <h1 class="h3 mb-1">VDI Confere</h1>
        <p class="text-muted mb-0">Quanto o cliente bivisita compra em média e quanto disso vem da visita do VDE e da do VDI.</p>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header"><strong>Analisar</strong></div>
            <div class="card-body">
                <form method="post" action="<?= e(base_url('vdi-confere/analisar')) ?>" enctype="multipart/form-data" data-loading id="formVdiConfere">
                    <?= csrf_field() ?>
                    <!-- Preenchidos pelo navegador quando ele envia só os clientes bivisita (vdi-confere.js). -->
                    <input type="hidden" name="clientes_lidos" value="">
                    <input type="hidden" name="clientes_com_visita" value="">
                    <div class="mb-3">
                        <label for="revendaVdi" class="form-label">Revenda dos relatórios</label>
                        <select class="form-select" id="revendaVdi" name="revenda" required>
                            <?php foreach ($revendas as $rev): ?>
                                <option value="<?= e($rev) ?>" <?= $rev === $revendaForm ? 'selected' : '' ?>><?= e($rev . ' - ' . \App\Helpers\Revenda::nome($rev)) ?><?= isset($analises[$rev]) ? ' (já analisada)' : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">Envie os dois relatórios da mesma revenda. Cada revenda fica numa aba separada abaixo.</div>
                    </div>
                    <div class="mb-3">
                        <label for="arquivoVisitas" class="form-label">Dias de visita (rotina 0105070402)</label>
                        <input type="file" class="form-control" id="arquivoVisitas" name="visitas" accept=".csv,.inf,.txt,.xlsx" required>
                        <div class="form-text">Arquivo PY050094 com "Dia de Visita do VDE" e "Dia de Visita do VDI".</div>
                    </div>
                    <div class="mb-3">
                        <label for="arquivoNotas" class="form-label">Notas do período (03.02.37)</label>
                        <input type="file" class="form-control" id="arquivoNotas" name="notas" accept=".csv,.inf,.txt,.xlsx" required>
                        <div class="form-text">Quanto mais semanas, melhor (3 a 6 meses). O navegador envia só as colunas usadas, então o arquivo grande não pesa.</div>
                    </div>
                    <button type="submit" class="btn btn-primary">
                        <span class="spinner-border spinner-border-sm d-none" aria-hidden="true"></span>
                        <i class="bi bi-search"></i> Analisar
                    </button>
                    <span class="small text-muted ms-2" id="avisoReducao" aria-live="polite"></span>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-header"><strong>Como é calculado</strong></div>
            <div class="card-body small">
                <ul class="mb-0">
                    <li><strong>Bivisita:</strong> cliente com 2 ou mais dias de visita diferentes, somando VDE e VDI (SEG a SAB).</li>
                    <li><strong>Pedidos:</strong> notas do 03.02.37 com status A, juntadas pelo Nr. Pedido.</li>
                    <li><strong>Compra média:</strong> valor do período ÷ semanas do período (também em pedidos por semana e valor por pedido).</li>
                    <li><strong>De qual visita veio:</strong> pela entrega (Emissão). Visita de SEG entrega na TER, TER na QUA, QUA na QUI, QUI na SEX e SEX na SEG. Pedido no buffer (entregue 1 dia útil depois) volta para a visita certa.</li>
                    <li><strong>% VDE / % VDI:</strong> parte do valor comprado que veio dos dias do VDE e dos dias do VDI. Dia visitado pelos dois aparece em "VDE+VDI".</li>
                </ul>
            </div>
        </div>
    </div>
</div>

<?php if ($analises): ?>
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
        <ul class="nav nav-tabs flex-grow-1">
            <?php foreach ($analises as $rev => $a): ?>
                <li class="nav-item">
                    <a class="nav-link <?= $rev === $revendaResultado ? 'active' : '' ?>" href="<?= e(base_url('vdi-confere?revenda=' . $rev)) ?>">
                        <strong><?= e($rev) ?></strong>
                        <span class="badge text-bg-light border ms-1"><?= e($fmtInt($a['clientes_bivisita'])) ?> bivisita</span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($revendaResultado): ?>
            <div class="small text-muted d-flex align-items-center gap-2">
                <?= e(\App\Helpers\Revenda::nome($revendaResultado)) ?> &middot; analisado em <?= e(date('d/m/Y H:i', strtotime($resultado['analisado_em']))) ?>
                <form method="post" action="<?= e(base_url('vdi-confere/limpar')) ?>" class="d-inline" data-confirmar="Remover a análise de <?= e($revendaResultado) ?>?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="revenda" value="<?= e($revendaResultado) ?>">
                    <button type="submit" class="btn btn-sm btn-link text-danger p-0" title="Remover a análise de <?= e($revendaResultado) ?>"><i class="bi bi-trash"></i></button>
                </form>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php if ($resultado): ?>
    <?php [$inicio, $fim] = $resultado['periodo']; ?>
    <div class="card mb-3">
        <div class="card-body">
            <div class="row g-3 text-center">
                <div class="col-6 col-md"><div class="text-muted small">Clientes bivisita</div><div class="fs-4"><?= e($fmtInt($resultado['clientes_bivisita'])) ?></div></div>
                <?php foreach ($grupos as $chave => $rotulo): ?>
                    <div class="col-6 col-md">
                        <div class="text-muted small"><?= e($rotulo) ?></div>
                        <div class="fs-4 text-<?= e($corGrupo[$chave]) ?>"><?= e($fmtInt($resultado['contagem'][$chave])) ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
            <p class="small text-muted text-center mb-0 mt-2">
                Período das notas: <?= $inicio ? e(fmt_data($inicio)) . ' a ' . e(fmt_data($fim)) : '—' ?> (<?= e((string) $resultado['semanas']) ?> semanas)
                &middot; <?= e($fmtInt($resultado['pedidos'])) ?> pedidos dos clientes bivisita
                &middot; <?= e($fmtInt($resultado['encaixes'][VdiConfere::BUFFER])) ?> voltaram do buffer para a visita certa
            </p>
        </div>
    </div>

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <div class="btn-group btn-group-sm flex-wrap" role="group" aria-label="Filtrar" id="filtroGrupo">
            <button type="button" class="btn btn-outline-primary active" data-filtro="">Todos</button>
            <?php foreach ($grupos as $chave => $rotulo): ?>
                <button type="button" class="btn btn-outline-<?= e($corGrupo[$chave]) ?>" data-filtro="<?= e($chave) ?>"><?= e($rotulo) ?></button>
            <?php endforeach; ?>
        </div>
        <?php
        $setores = ['Vde' => [], 'Vdi' => []];
        foreach ($resultado['linhas'] as $l) {
            foreach (['Vde' => $l['setor_vde'], 'Vdi' => $l['setor_vdi']] as $tipo => $s) {
                if ($s !== '') {
                    $setores[$tipo][$s] = ($setores[$tipo][$s] ?? 0) + 1;
                }
            }
        }
        ksort($setores['Vde']);
        ksort($setores['Vdi']);
        ?>
        <div class="d-flex flex-wrap gap-2">
            <div class="dropdown" id="filtroSetor">
                <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
                    <i class="bi bi-funnel"></i> <span id="rotuloSetor">Todos os setores</span>
                </button>
                <div class="dropdown-menu p-2" style="max-height: 22rem; overflow-y: auto; min-width: 15rem">
                    <button type="button" class="btn btn-sm btn-link p-0 mb-2" id="limparSetor">Limpar seleção</button>
                    <?php foreach ($setores as $tipo => $lista): ?>
                        <h6 class="dropdown-header px-0">Setor <?= e(strtoupper($tipo)) ?></h6>
                        <?php foreach ($lista as $s => $qtd): ?>
                            <?php $id = 'setor' . $tipo . preg_replace('/\W/', '', (string) $s); ?>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="<?= e($id) ?>" value="<?= e($tipo . ':' . $s) ?>">
                                <label class="form-check-label small" for="<?= e($id) ?>"><?= e(strtoupper($tipo) . ' ' . $s) ?> <span class="text-muted">(<?= e((string) $qtd) ?>)</span></label>
                            </div>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </div>
            </div>
            <input type="search" class="form-control form-control-sm" id="buscaCliente" placeholder="Buscar cliente, nome ou setor" aria-label="Buscar cliente" style="width: 16rem">
            <button type="button" class="btn btn-sm btn-outline-success" id="baixarExcelVdi"><i class="bi bi-file-earmark-excel"></i> Baixar em Excel</button>
        </div>
    </div>

    <div class="card">
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0" id="tabelaVdi">
                <thead class="table-light">
                    <tr>
                        <th>Cliente</th>
                        <th>Nome</th>
                        <th>Setor VDE</th>
                        <th>Dias VDE</th>
                        <th>Setor VDI</th>
                        <th>Dias VDI</th>
                        <th class="text-end">Compra média/semana</th>
                        <th class="text-end">Pedidos/semana</th>
                        <th class="text-end">Valor por pedido</th>
                        <th class="text-end">% VDE</th>
                        <th class="text-end">% VDI</th>
                        <?php if ($resultado['tem_ambos']): ?><th class="text-end">% VDE+VDI</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($resultado['linhas'] as $l): ?>
                        <tr data-grupo="<?= e($l['grupo']) ?>" data-setor-vde="<?= e($l['setor_vde']) ?>" data-setor-vdi="<?= e($l['setor_vdi']) ?>">
                            <td><?= e((string) $l['codigo']) ?></td>
                            <td><?= e($l['nome']) ?></td>
                            <td class="text-nowrap"><?= e($l['setor_vde'] ?: '—') ?></td>
                            <td class="small text-nowrap"><?= e($l['dias_vde'] ?: '—') ?></td>
                            <td class="text-nowrap"><?= e($l['setor_vdi'] ?: '—') ?></td>
                            <td class="small text-nowrap"><?= e($l['dias_vdi'] ?: '—') ?></td>
                            <td class="text-end text-nowrap"><?= e($fmtValor($l['media_semana'])) ?></td>
                            <td class="text-end"><?= e($fmt1($l['pedidos_semana'])) ?></td>
                            <td class="text-end text-nowrap"><?= e($fmtValor($l['ticket_medio'])) ?></td>
                            <td class="text-end<?= $l['grupo'] === VdiConfere::MAIS_VDE ? ' fw-bold text-primary' : '' ?>" title="<?= e($l['pedidos_vde'] . ' pedidos, ' . $fmtValor($l['valor_vde'])) ?>"><?= e($fmtPct($l['pct_vde'])) ?></td>
                            <td class="text-end<?= $l['grupo'] === VdiConfere::MAIS_VDI ? ' fw-bold text-success' : '' ?>" title="<?= e($l['pedidos_vdi'] . ' pedidos, ' . $fmtValor($l['valor_vdi'])) ?>"><?= e($fmtPct($l['pct_vdi'])) ?></td>
                            <?php if ($resultado['tem_ambos']): ?>
                                <td class="text-end text-muted" title="<?= e($l['pedidos_ambos'] . ' pedidos, ' . $fmtValor($l['valor_ambos'])) ?>"><?= e($fmtPct($l['pct_ambos'])) ?></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php
    // Linhas para o Excel (montado no navegador por public/assets/js/vdi-confere.js).
    $num = fn ($v, $casas = 2) => number_format((float) $v, $casas, ',', '');
    $excel = [['Cliente', 'Nome', 'Setor VDE', 'Dias VDE', 'Setor VDI', 'Dias VDI', 'Pedidos no período', 'Valor no período (R$)', 'Compra média por semana (R$)', 'Pedidos por semana', 'Valor por pedido (R$)', '% VDE', '% VDI', '% VDE+VDI', 'Valor VDE (R$)', 'Valor VDI (R$)', 'Valor VDE+VDI (R$)', 'Pedidos VDE', 'Pedidos VDI', 'Pedidos VDE+VDI', 'Pedidos do buffer']];
    foreach ($resultado['linhas'] as $l) {
        $excel[] = [
            (string) $l['codigo'], $l['nome'], $l['setor_vde'], $l['dias_vde'], $l['setor_vdi'], $l['dias_vdi'],
            (string) $l['total_pedidos'], $num($l['total_valor']), $num($l['media_semana']), $num($l['pedidos_semana'], 1), $num($l['ticket_medio']),
            $num($l['pct_vde'], 1), $num($l['pct_vdi'], 1), $num($l['pct_ambos'], 1),
            $num($l['valor_vde']), $num($l['valor_vdi']), $num($l['valor_ambos']),
            (string) $l['pedidos_vde'], (string) $l['pedidos_vdi'], (string) $l['pedidos_ambos'], (string) $l['buffer'],
        ];
    }
    ?>
    <script type="application/json" id="dadosExcelVdi" data-revenda="<?= e((string) $revendaResultado) ?>"><?= json_encode($excel, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<?php endif; ?>
<script src="<?= e(asset('js/vdi-confere.js')) ?>" defer></script>
