<?php
/** @var array $campos  campo => definição (KickOffModel::CAMPOS) */
/** @var array $linhas  revenda => dados com os calculados */
/** @var string $mes  Y-m-01 em exibição */
/** @var string[] $mesesSalvos  meses (Y-m-01) com Kick off salvo */

$nomesMeses = [1 => 'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];
$nomeMes = fn (string $ymd) => $nomesMeses[(int) substr($ymd, 5, 2)] . '/' . substr($ymd, 0, 4);

$fmtNum = fn ($v, int $casas = 0) => $v === null ? '' : number_format((float) $v, $casas, ',', '.');
$fmtPct = fn ($v) => $v === null ? '' : number_format($v * 100, 0, ',', '.') . '%';
$classePct = fn ($v) => $v === null ? '' : ($v < 0 ? 'text-danger' : 'text-success');

// Valor do campo no input, no formato que o salvar aceita (milhar com ponto, decimal com vírgula).
$valorInput = function (array $linha, string $campo) use ($campos, $fmtNum): string {
    $v = $linha[$campo];
    if ($v === null) {
        return '';
    }
    $casas = $campos[$campo]['decimal'] && fmod((float) $v, 1.0) != 0.0 ? 2 : 0;

    return $fmtNum($v, $casas);
};

$input = function (string $revenda, array $linha, string $campo) use ($campos, $valorInput): string {
    // Cap FF e Cap Van / Moto vindas da frota: só leitura (o servidor recalcula ao salvar).
    $daFrota = !empty($linha['frota']) && in_array($campo, ['cap_ff', 'cap_van'], true);
    $daPlanilha = !empty($linha['volume_importado']) && $campo === 'volume_mes';
    // Cap Not + Rec com o % do mês preenchido: calculada (o kick-off.js liga/desliga ao digitar o %).
    $doPercentual = $campo === 'cap_noturna_recarga' && $linha['pct_noturna_recarga'] !== null;

    $somenteLeitura = match (true) {
        $daFrota => ' readonly title="Soma do volume dos veículos disponíveis na Frota"',
        $daPlanilha => ' readonly title="Soma do volume importado do Excel no mês"',
        $doPercentual => ' readonly title="% Not + Rec × (Cap FF + Cap Van / Moto × 3)"',
        default => '',
    };

    return sprintf(
        '<input type="text" inputmode="%s" class="form-control form-control-sm text-center kickoff-campo%s" name="dados[%s][%s]" value="%s" data-campo="%s" aria-label="%s %s"%s>',
        $campos[$campo]['decimal'] ? 'decimal' : 'numeric',
        $somenteLeitura !== '' ? ' kickoff-frota' : '',
        e($revenda),
        e($campo),
        e($valorInput($linha, $campo)),
        e($campo),
        e($campos[$campo]['rotulo']),
        e($revenda),
        $somenteLeitura
    );
};

$atualizacoes = array_filter($linhas, fn ($l) => $l['atualizado_em'] !== null);
usort($atualizacoes, fn ($a, $b) => strcmp((string) $b['atualizado_em'], (string) $a['atualizado_em']));
$ultima = $atualizacoes[0] ?? null;
?>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-3">
    <div>
        <h1 class="h3 mb-1">Kick off</h1>
        <p class="text-muted mb-0">Capacidade x volume médio diário e veículos por revenda</p>
    </div>
    <form method="get" action="<?= e(base_url('kick-off')) ?>" class="d-flex flex-wrap align-items-end gap-2" id="formMesKickOff">
        <div>
            <label for="mesKickOff" class="form-label small mb-1">Mês</label>
            <input type="month" class="form-control form-control-sm" id="mesKickOff" name="mes" value="<?= e(substr($mes, 0, 7)) ?>" required>
        </div>
        <?php if ($mesesSalvos): ?>
            <div>
                <label for="mesSalvoKickOff" class="form-label small mb-1">Meses salvos</label>
                <select class="form-select form-select-sm" id="mesSalvoKickOff" aria-label="Meses salvos">
                    <option value="">Escolher...</option>
                    <?php foreach ($mesesSalvos as $m): ?>
                        <option value="<?= e(substr($m, 0, 7)) ?>" <?= $m === $mes ? 'selected' : '' ?>><?= e($nomeMes($m)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>
        <noscript><button type="submit" class="btn btn-sm btn-outline-secondary">Abrir</button></noscript>
    </form>
</div>

<?php if (!$linhas): ?>
    <div class="alert alert-warning">Nenhuma revenda disponível para o seu usuário.</div>
<?php else: ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
    <h2 class="h5 mb-0" id="tituloMesKickOff">Kick off &middot; <?= e($nomeMes($mes)) ?></h2>
    <?php if ($ultima): ?>
        <div class="small text-muted">
            Última atualização: <?= e(date('d/m/Y H:i', strtotime($ultima['atualizado_em']))) ?> por <?= e($ultima['usuario_nome']) ?>
        </div>
    <?php else: ?>
        <div class="small text-muted">Mês ainda sem Kick off salvo</div>
    <?php endif; ?>
</div>

<?php $feriadosMes = \App\Helpers\Calendario::feriadosUteisDoMes($mes); ?>
<p class="small text-muted mb-3">
    <i class="bi bi-calendar3 me-1"></i>Dias Entrega padrão: <strong><?= e((string) \App\Helpers\Calendario::diasUteis($mes)) ?> dias úteis</strong>
    em <?= e($nomeMes($mes)) ?> (segunda a sexta, sem feriados nacionais<?php if ($feriadosMes): ?>:
    <?= e(implode(', ', array_map(fn ($nome, $data) => date('d/m', strtotime($data)) . ' ' . $nome, $feriadosMes, array_keys($feriadosMes)))) ?><?php endif; ?>).
    Pode trocar o número na tabela se a revenda tiver outro calendário.
</p>

<?php
/** @var array $linhasVolume revenda => linhas importadas do mês */
/** @var array $totaisVolume revenda => [volume, linhas, criado_em, usuario_nome] */
?>
<div class="card mb-3">
    <div class="card-body py-2">
        <form method="post" action="<?= e(base_url('kick-off/volume/importar')) ?>" enctype="multipart/form-data" data-loading>
            <?= csrf_field() ?>
            <input type="hidden" name="mes" value="<?= e(substr($mes, 0, 7)) ?>">
            <div class="d-flex flex-wrap align-items-center gap-2">
                <span class="small fw-semibold"><i class="bi bi-file-earmark-excel me-1"></i>Importar Vol.Mes (GC) de <?= e($nomeMes($mes)) ?></span>
                <input type="file" class="form-control form-control-sm w-auto" name="planilha" accept=".xlsx,.xlsm,.csv" required aria-label="Planilha de volume do mês">
                <select class="form-select form-select-sm w-auto" name="revenda" aria-label="Revenda das linhas sem a coluna Revenda">
                    <option value="">Revenda pela coluna Revenda</option>
                    <?php foreach (array_keys($linhas) as $rev): ?>
                        <option value="<?= e($rev) ?>">Tudo para <?= e($rev) ?> (sem coluna Revenda)</option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-sm btn-success"><i class="bi bi-upload me-1"></i>Importar</button>
                <a class="btn btn-sm btn-outline-secondary" href="<?= e(base_url('kick-off/volume/modelo?mes=' . substr($mes, 0, 7))) ?>"><i class="bi bi-download me-1"></i>Baixar modelo</a>
            </div>
            <div class="small text-muted mt-1">
                Colunas <strong>Revenda</strong>, <strong>Descrição</strong> (opcional: setor, cliente, produto...) e <strong>Volume</strong>; pode ter várias linhas por revenda.
                O Vol.Mes de cada revenda é a soma do volume dela. Importar de novo substitui o volume do mês só das revendas que estão na planilha.
                Linhas de "Total" são ignoradas. Se alguma linha tiver erro, nada é gravado.
            </div>
        </form>

        <?php if ($totaisVolume): ?>
            <div class="d-flex flex-wrap gap-2 mt-2">
                <?php foreach ($totaisVolume as $rev => $t): ?>
                    <div class="border rounded px-2 py-1 small d-flex align-items-center gap-2">
                        <span><strong><?= e($rev) ?></strong>: <?= e($fmtNum($t['volume'])) ?></span>
                        <a class="link-secondary" data-bs-toggle="collapse" href="#volume-<?= e($rev) ?>" role="button" aria-expanded="false"><?= e((string) $t['linhas']) ?> linha(s)</a>
                        <span class="text-muted">· <?= e(date('d/m H:i', strtotime($t['criado_em']))) ?> por <?= e($t['usuario_nome']) ?></span>
                        <form method="post" action="<?= e(base_url('kick-off/volume/remover')) ?>" class="d-inline" data-confirmar="Remover o volume importado de <?= e($rev) ?> em <?= e($nomeMes($mes)) ?>? O Vol.Mes volta a ser digitado.">
                            <?= csrf_field() ?>
                            <input type="hidden" name="mes" value="<?= e(substr($mes, 0, 7)) ?>">
                            <input type="hidden" name="revenda" value="<?= e($rev) ?>">
                            <button type="submit" class="btn btn-sm btn-link text-danger p-0" title="Remover importação de <?= e($rev) ?>"><i class="bi bi-trash"></i></button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php foreach ($linhasVolume as $rev => $itens): ?>
                <div class="collapse mt-2" id="volume-<?= e($rev) ?>">
                    <div class="table-responsive" style="max-height: 18rem">
                        <table class="table table-sm table-striped mb-0 small">
                            <thead class="table-light"><tr><th><?= e($rev) ?> · Descrição</th><th class="text-end">Volume</th></tr></thead>
                            <tbody>
                                <?php foreach ($itens as $item): ?>
                                    <tr><td><?= e($item['descricao'] ?? '—') ?></td><td class="text-end"><?= e($fmtNum((float) $item['volume'], fmod((float) $item['volume'], 1.0) != 0.0 ? 2 : 0)) ?></td></tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<form method="post" action="<?= e(base_url('kick-off')) ?>" id="formKickOff">
    <?= csrf_field() ?>
    <input type="hidden" name="mes" value="<?= e(substr($mes, 0, 7)) ?>">

    <div class="card mb-3">
        <div class="card-body">
            <h2 class="h6 mb-3">Capacidade</h2>
            <div class="table-responsive">
                <table class="table table-bordered table-sm align-middle text-center kickoff-tabela mb-0">
                    <thead>
                        <tr>
                            <th class="kickoff-revenda"></th>
                            <th><?= e($campos['dias_entrega']['rotulo']) ?></th>
                            <th><?= e($campos['volume_mes']['rotulo']) ?></th>
                            <th>Vol.Medio Diario</th>
                            <th><?= e($campos['cap_ff']['rotulo']) ?></th>
                            <th><?= e($campos['cap_van']['rotulo']) ?></th>
                            <th data-fora-imagem><?= e($campos['pct_noturna_recarga']['rotulo']) ?></th>
                            <th><?= e($campos['cap_noturna_recarga']['rotulo']) ?></th>
                            <th data-destaque>Cap TT</th>
                            <th data-destaque>%</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($linhas as $revenda => $l): ?>
                            <tr data-revenda="<?= e($revenda) ?>">
                                <th class="kickoff-revenda"><?= e($revenda) ?></th>
                                <td><?= $input($revenda, $l, 'dias_entrega') ?></td>
                                <td><?= $input($revenda, $l, 'volume_mes') ?></td>
                                <td data-calc="volume_medio_diario"><?= e($fmtNum($l['volume_medio_diario'])) ?></td>
                                <td><?= $input($revenda, $l, 'cap_ff') ?></td>
                                <td><?= $input($revenda, $l, 'cap_van') ?></td>
                                <td><?= $input($revenda, $l, 'pct_noturna_recarga') ?></td>
                                <td><?= $input($revenda, $l, 'cap_noturna_recarga') ?></td>
                                <td data-calc="cap_tt"><?= e($fmtNum($l['cap_tt'])) ?></td>
                                <td data-calc="percentual" class="fw-semibold <?= $classePct($l['percentual']) ?>"><?= e($fmtPct($l['percentual'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-body">
            <h2 class="h6 mb-3">Veículos</h2>
            <div class="table-responsive">
                <table class="table table-bordered table-sm align-middle text-center kickoff-tabela mb-0">
                    <thead>
                        <tr>
                            <th class="kickoff-revenda"></th>
                            <?php foreach (['viagem_ff', 'van', 'moto', 'recarga', 'noturna'] as $campo): ?>
                                <th><?= e($campos[$campo]['rotulo']) ?></th>
                            <?php endforeach; ?>
                            <th data-destaque>TT</th>
                            <th><?= e($campos['caminhoes']['rotulo']) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($linhas as $revenda => $l): ?>
                            <tr data-revenda="<?= e($revenda) ?>">
                                <th class="kickoff-revenda"><?= e($revenda) ?></th>
                                <?php foreach (['viagem_ff', 'van', 'moto', 'recarga', 'noturna'] as $campo): ?>
                                    <td><?= $input($revenda, $l, $campo) ?></td>
                                <?php endforeach; ?>
                                <td data-calc="tt" class="fw-semibold"><?= e($fmtNum($l['tt'])) ?></td>
                                <td><?= $input($revenda, $l, 'caminhoes') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="d-flex flex-wrap align-items-center gap-3">
        <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>Salvar</button>
        <button type="button" class="btn btn-outline-primary" id="imagemKickOff" data-logo="<?= e(asset('img/logo-cobeb.png')) ?>" data-arquivo="kick-off-<?= e(substr($mes, 0, 7)) ?>.png"><i class="bi bi-image me-1"></i>Gerar imagem</button>
        <span class="small text-muted">
            Vol.Medio Diario = Vol.Mes ÷ Dias Entrega &middot; Cap Not + Rec = % Not + Rec × (Cap FF + Cap Van / Moto × 3) &middot; Cap TT = Cap FF + Cap Van / Moto + Cap Not + Rec
            &middot; % = Cap TT ÷ Vol.Medio Diario − 1 &middot; TT = 1° Viagem FF + Van + Moto + Recarga + Noturna
            &middot; <i class="bi bi-truck"></i> campo azul = calculado (Cap FF e Cap Van / Moto pela Frota; Vol.Mes pela planilha importada)
        </span>
    </div>
</form>

<?php
/** @var array $frota       revenda => veículos */
/** @var array $totaisFrota revenda => totais (KickOffVeiculoModel::totais) */
/** @var array $tipos       tipo => rótulo */
$revendasFrota = array_keys($frota);
$abaAtiva = $revendasFrota[0] ?? null;

$linhaVeiculo = function (string $nome, array $v) use ($tipos): string {
    ob_start(); ?>
    <tr class="<?= empty($v['disponivel']) && isset($v['id']) ? 'table-secondary' : '' ?>">
        <td><input type="text" class="form-control form-control-sm text-uppercase" name="<?= e($nome) ?>[placa]" value="<?= e($v['placa'] ?? '') ?>" maxlength="8" placeholder="Nova placa" aria-label="Placa"></td>
        <td>
            <select class="form-select form-select-sm" name="<?= e($nome) ?>[tipo]" aria-label="Tipo">
                <?php foreach ($tipos as $tipo => $rotulo): ?>
                    <option value="<?= e($tipo) ?>" <?= ($v['tipo'] ?? 'caminhao') === $tipo ? 'selected' : '' ?>><?= e($rotulo) ?></option>
                <?php endforeach; ?>
            </select>
        </td>
        <td><input type="text" inputmode="numeric" class="form-control form-control-sm text-center" name="<?= e($nome) ?>[volume]" value="<?= e(isset($v['volume']) ? (string) $v['volume'] : '') ?>" aria-label="Volume"></td>
        <td class="text-center">
            <div class="form-check form-switch d-inline-block mb-0">
                <input class="form-check-input" type="checkbox" role="switch" name="<?= e($nome) ?>[disponivel]" value="1" <?= !isset($v['id']) || !empty($v['disponivel']) ? 'checked' : '' ?> aria-label="Disponível">
            </div>
        </td>
        <td><input type="text" class="form-control form-control-sm" name="<?= e($nome) ?>[observacao]" value="<?= e($v['observacao'] ?? '') ?>" maxlength="100" placeholder="Motivo (se indisponível)" aria-label="Observação"></td>
        <td class="text-center">
            <?php if (isset($v['id'])): ?>
                <div class="form-check d-inline-block mb-0" title="Excluir ao salvar">
                    <input class="form-check-input" type="checkbox" name="<?= e($nome) ?>[excluir]" value="1" aria-label="Excluir">
                </div>
            <?php else: ?>
                <button type="button" class="btn btn-sm btn-link text-danger p-0" data-remover-linha title="Remover linha"><i class="bi bi-x-lg"></i></button>
            <?php endif; ?>
        </td>
    </tr>
    <?php return (string) ob_get_clean();
};
?>
<div class="card mt-4" id="frota">
    <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <h2 class="h6 mb-0"><i class="bi bi-truck me-1"></i>Frota</h2>
            <span class="small text-muted">Cadastro único (vale para todos os meses). Disponíveis: caminhões somam a Cap FF; vans e motos, a Cap Van / Moto.</span>
        </div>

        <form method="post" action="<?= e(base_url('kick-off/frota/importar')) ?>" enctype="multipart/form-data" class="border rounded p-2 mb-3 bg-light" data-loading>
            <?= csrf_field() ?>
            <input type="hidden" name="mes" value="<?= e(substr($mes, 0, 7)) ?>">
            <div class="d-flex flex-wrap align-items-center gap-2">
                <span class="small fw-semibold"><i class="bi bi-file-earmark-excel me-1"></i>Importar do Excel</span>
                <input type="file" class="form-control form-control-sm w-auto" name="planilha" accept=".xlsx,.xlsm,.csv" required aria-label="Planilha de placas">
                <select class="form-select form-select-sm w-auto" name="revenda" aria-label="Revenda das linhas sem a coluna Revenda">
                    <option value="">Revenda pela coluna Revenda</option>
                    <?php foreach ($revendasFrota as $revenda): ?>
                        <option value="<?= e($revenda) ?>">Tudo para <?= e($revenda) ?> (sem coluna Revenda)</option>
                    <?php endforeach; ?>
                </select>
                <div class="form-check mb-0">
                    <input class="form-check-input" type="checkbox" name="substituir" value="1" id="substituirFrota">
                    <label class="form-check-label small" for="substituirFrota">Excluir placas que não estão na planilha</label>
                </div>
                <button type="submit" class="btn btn-sm btn-success"><i class="bi bi-upload me-1"></i>Importar</button>
                <a class="btn btn-sm btn-outline-secondary" href="<?= e(base_url('kick-off/frota/modelo')) ?>"><i class="bi bi-download me-1"></i>Baixar modelo</a>
            </div>
            <div class="small text-muted mt-1">
                Uma planilha para todas as revendas: colunas <strong>Revenda</strong> (<?= e(implode(', ', $revendasFrota)) ?>), <strong>Placa</strong>,
                <strong>Tipo</strong> (Caminhão, Van ou Moto), <strong>Volume</strong>, <strong>Disponível</strong> (Sim/Não; vazio = Sim) e <strong>Observação</strong>.
                Cada placa vai para a revenda da sua linha. Placa já cadastrada é atualizada; placa nova é incluída.
                "Excluir" só mexe nas revendas que estão na planilha. Se alguma linha tiver erro, nada é gravado.
                O modelo já vem com a frota atual de todas as revendas.
            </div>
        </form>

        <ul class="nav nav-tabs mb-3" role="tablist">
            <?php foreach ($revendasFrota as $revenda): ?>
                <li class="nav-item" role="presentation">
                    <button class="nav-link <?= $revenda === $abaAtiva ? 'active' : '' ?>" data-bs-toggle="tab" data-bs-target="#frota-<?= e($revenda) ?>" type="button" role="tab">
                        <?= e($revenda) ?> <span class="badge text-bg-light border"><?= count($frota[$revenda]) ?></span>
                    </button>
                </li>
            <?php endforeach; ?>
        </ul>

        <div class="tab-content">
            <?php foreach ($revendasFrota as $revenda): ?>
                <?php $t = $totaisFrota[$revenda]; ?>
                <div class="tab-pane fade <?= $revenda === $abaAtiva ? 'show active' : '' ?>" id="frota-<?= e($revenda) ?>" role="tabpanel">
                    <div class="row g-2 mb-3">
                        <div class="col-sm-6 col-lg-3">
                            <div class="border rounded p-2 h-100">
                                <div class="small text-muted">Cap FF (caminhões disponíveis)</div>
                                <div class="fs-5 fw-semibold"><?= e($fmtNum($t['cap_ff'])) ?></div>
                            </div>
                        </div>
                        <div class="col-sm-6 col-lg-3">
                            <div class="border rounded p-2 h-100">
                                <div class="small text-muted">Cap Van / Moto (disponíveis)</div>
                                <div class="fs-5 fw-semibold"><?= e($fmtNum($t['cap_van'])) ?></div>
                            </div>
                        </div>
                        <?php foreach ($tipos as $tipo => $rotulo): ?>
                            <div class="col-4 col-lg-2">
                                <div class="border rounded p-2 h-100">
                                    <div class="small text-muted"><?= e($rotulo) ?></div>
                                    <div class="small">
                                        <span class="text-success fw-semibold"><?= e((string) $t['tipos'][$tipo]['disponiveis']) ?> disp.</span>
                                        &middot; <span class="text-danger"><?= e((string) $t['tipos'][$tipo]['indisponiveis']) ?> indisp.</span>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <form method="post" action="<?= e(base_url('kick-off/frota')) ?>" data-frota>
                        <?= csrf_field() ?>
                        <input type="hidden" name="revenda" value="<?= e($revenda) ?>">
                        <input type="hidden" name="mes" value="<?= e(substr($mes, 0, 7)) ?>">
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-2">
                                <thead class="table-light">
                                    <tr>
                                        <th style="min-width: 7rem">Placa</th>
                                        <th style="min-width: 7rem">Tipo</th>
                                        <th class="text-center" style="min-width: 6rem">Volume</th>
                                        <th class="text-center">Disponível</th>
                                        <th style="min-width: 12rem">Observação</th>
                                        <th class="text-center">Excluir</th>
                                    </tr>
                                </thead>
                                <tbody data-linhas>
                                    <?php foreach ($frota[$revenda] as $v): ?>
                                        <?= $linhaVeiculo('veiculos[' . $v['id'] . ']', $v) ?>
                                    <?php endforeach; ?>
                                    <?= $linhaVeiculo('novos[0]', []) ?>
                                </tbody>
                            </table>
                        </div>
                        <template data-modelo><?= $linhaVeiculo('novos[__N__]', []) ?></template>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-sm btn-outline-secondary" data-adicionar-linha><i class="bi bi-plus-lg me-1"></i>Adicionar placa</button>
                            <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-save me-1"></i>Salvar frota de <?= e($revenda) ?></button>
                        </div>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<script src="<?= e(asset('js/kick-off.js')) ?>" defer></script>
