<?php

namespace App\Controllers;

use App\Core\Logger;
use App\Helpers\PlanilhaLeitor;
use App\Helpers\Revenda;
use App\Helpers\XlsxEscritor;
use App\Models\KickOffModel;
use App\Models\KickOffVeiculoModel;
use App\Models\KickOffVolumeModel;

/**
 * Aba Kick off (Logística): capacidade x volume médio diário e quantidade de
 * veículos por revenda, digitados na tela (substitui a planilha "Kick off").
 * Revenda com frota cadastrada: Cap FF e Cap Van / Moto saem da soma do volume
 * dos veículos disponíveis no mês atual e nos próximos; mês passado já salvo
 * mantém os valores gravados.
 */
class KickOffController extends BaseController
{
    public function index(): void
    {
        $mes = self::mes((string) $this->input('mes', '')) ?? date('Y-m-01');
        $model = new KickOffModel();
        $revendas = $this->revendasPermitidas();

        $frota = (new KickOffVeiculoModel())->dasRevendas($revendas);
        $totais = array_map([KickOffVeiculoModel::class, 'totais'], $frota);

        $linhasVolume = (new KickOffVolumeModel())->linhas($revendas, $mes);
        $totaisVolume = KickOffVolumeModel::totais($linhasVolume);

        $linhas = $model->dasRevendas($revendas, $mes);
        foreach ($linhas as $revenda => &$linha) {
            $linha['frota'] = self::usaFrota($mes, $frota[$revenda] ?? [], $linha);
            if ($linha['frota']) {
                $linha['cap_ff'] = $totais[$revenda]['cap_ff'];
                $linha['cap_van'] = $totais[$revenda]['cap_van'];
            }
            $linha['volume_importado'] = isset($totaisVolume[$revenda]);
            if ($linha['volume_importado']) {
                $linha['volume_mes'] = $totaisVolume[$revenda]['volume'];
            }
            $linha = KickOffModel::calcular($linha);
        }
        unset($linha);

        $this->view('kick-off/index', [
            'campos' => KickOffModel::CAMPOS,
            'mes' => $mes,
            'mesesSalvos' => $model->mesesSalvos($revendas),
            'linhas' => $linhas,
            'frota' => $frota,
            'totaisFrota' => $totais,
            'tipos' => KickOffVeiculoModel::TIPOS,
            'linhasVolume' => $linhasVolume,
            'totaisVolume' => $totaisVolume,
        ]);
    }

    /**
     * Grava os campos digitados de todas as revendas da tela (dados[REVENDA][campo])
     * no mês do formulário. Campo vazio = sem valor. Com frota, Cap FF e Cap Van / Moto
     * vêm dela (o que veio do navegador é ignorado).
     */
    public function salvar(): void
    {
        $mes = self::mes((string) $this->input('mes', ''));
        $dados = $this->input('dados', []);

        if ($mes === null) {
            $this->voltar('kick-off', 'danger', 'Informe o mês do Kick off.');
        }

        $voltar = 'kick-off?mes=' . substr($mes, 0, 7);

        if (!is_array($dados) || $dados === []) {
            $this->voltar($voltar, 'danger', 'Nada para salvar.');
        }

        $valoresPorRevenda = [];
        foreach ($dados as $revenda => $campos) {
            $revenda = (string) $revenda;
            if (!$this->podeAcessarRevenda($revenda) || !is_array($campos)) {
                $this->voltar($voltar, 'danger', 'Selecione uma revenda válida.');
            }

            foreach (KickOffModel::CAMPOS as $campo => $definicao) {
                $valor = self::numero((string) ($campos[$campo] ?? ''), $definicao['decimal']);
                if ($valor === false || ($valor !== null && ($valor < 0 || $valor > $definicao['max']))) {
                    $this->voltar($voltar, 'danger', "{$revenda}: \"{$definicao['rotulo']}\" deve ser um número" . ($definicao['decimal'] ? '' : ' inteiro') . " de 0 a {$definicao['max']} ou ficar em branco.");
                }
                $valoresPorRevenda[$revenda][$campo] = $valor;
            }
        }

        $model = new KickOffModel();
        $frota = (new KickOffVeiculoModel())->dasRevendas(array_keys($valoresPorRevenda));
        $salvos = $model->dasRevendas(array_keys($valoresPorRevenda), $mes);
        foreach ($valoresPorRevenda as $revenda => &$valores) {
            if (self::usaFrota($mes, $frota[$revenda], $salvos[$revenda])) {
                $totais = KickOffVeiculoModel::totais($frota[$revenda]);
                $valores['cap_ff'] = $totais['cap_ff'];
                $valores['cap_van'] = $totais['cap_van'];
            } elseif ($frota[$revenda] !== []) {
                // Mês passado já salvo: mantém as capacidades gravadas.
                $valores['cap_ff'] = $salvos[$revenda]['cap_ff'];
                $valores['cap_van'] = $salvos[$revenda]['cap_van'];
            }
        }
        unset($valores);

        // Vol.Mes importado do Excel no mês: vale a soma importada.
        $totaisVolume = KickOffVolumeModel::totais((new KickOffVolumeModel())->linhas(array_keys($valoresPorRevenda), $mes));
        foreach ($totaisVolume as $revenda => $total) {
            $valoresPorRevenda[$revenda]['volume_mes'] = $total['volume'];
        }

        // Com o % do mês, a Cap Not + Rec é calculada (sobre a Cap FF e a Cap Van / Moto finais).
        foreach ($valoresPorRevenda as $revenda => $valores) {
            $cap = KickOffModel::capNoturnaRecarga($valores);
            $valoresPorRevenda[$revenda]['cap_noturna_recarga'] = $cap === null ? null : min((int) $cap, 65535);
        }

        $usuarioId = (int) $this->usuario()['id'];
        foreach ($valoresPorRevenda as $revenda => $valores) {
            $model->salvar($revenda, $mes, $valores, $usuarioId);
        }

        Logger::info('Kick off ' . substr($mes, 0, 7) . ' salvo por ' . $this->usuario()['email'] . ' (' . implode(', ', array_keys($valoresPorRevenda)) . ')');

        $this->voltar($voltar, 'success', 'Kick off de ' . date('m/Y', strtotime($mes)) . ' salvo.');
    }

    /**
     * Grava a frota de uma revenda: veiculos[id][...] (existentes, com "excluir")
     * e novos[n][...] (linhas em branco são ignoradas).
     */
    public function salvarFrota(): void
    {
        $revenda = (string) $this->input('revenda', '');
        $mesTela = self::mes((string) $this->input('mes', ''));
        $voltar = 'kick-off' . ($mesTela ? '?mes=' . substr($mesTela, 0, 7) : '') . '#frota';

        if (!$this->podeAcessarRevenda($revenda)) {
            $this->voltar($voltar, 'danger', 'Selecione uma revenda válida.');
        }

        $existentes = $this->input('veiculos', []);
        $novos = $this->input('novos', []);
        $existentes = is_array($existentes) ? $existentes : [];
        $novos = is_array($novos) ? $novos : [];

        $alterados = [];
        $excluidos = [];
        $placas = [];

        foreach ($existentes as $id => $v) {
            if (!ctype_digit((string) $id) || !is_array($v)) {
                continue;
            }
            if (!empty($v['excluir'])) {
                $excluidos[] = (int) $id;
                continue;
            }
            $alterados[(int) $id] = $this->veiculoValido($v, $revenda, $voltar, $placas);
        }

        $incluir = [];
        foreach ($novos as $v) {
            if (!is_array($v) || (trim((string) ($v['placa'] ?? '')) === '' && trim((string) ($v['volume'] ?? '')) === '')) {
                continue;
            }
            $incluir[] = $this->veiculoValido($v, $revenda, $voltar, $placas);
        }

        try {
            (new KickOffVeiculoModel())->salvarFrota($revenda, $alterados, $excluidos, $incluir, (int) $this->usuario()['id']);
        } catch (\PDOException $e) {
            Logger::error("Kick off frota {$revenda}: " . $e->getMessage());
            $this->voltar($voltar, 'danger', 'Não foi possível salvar a frota. Confira se alguma placa já está cadastrada nesta revenda.');
        }

        Logger::info("Kick off frota {$revenda} salva por " . $this->usuario()['email']
            . ' (' . count($alterados) . ' mantidos, ' . count($incluir) . ' incluídos, ' . count($excluidos) . ' excluídos)');

        $this->voltar($voltar, 'success', "Frota de {$revenda} salva.");
    }

    /**
     * Valida uma linha da frota e devolve os parâmetros do banco (ou volta com erro).
     * $placas acumula as placas do envio para recusar repetidas.
     */
    private function veiculoValido(array $v, string $revenda, string $voltar, array &$placas): array
    {
        // Na tela, "disponível" é um checkbox: ausente = não.
        $v['disponivel'] = !empty($v['disponivel']);
        $veiculo = KickOffVeiculoModel::validar($v);

        if (is_string($veiculo)) {
            $this->voltar($voltar, 'danger', "{$revenda}: {$veiculo}.");
        }
        if (isset($placas[$veiculo['placa']])) {
            $this->voltar($voltar, 'danger', "{$revenda}: a placa {$veiculo['placa']} está repetida.");
        }
        $placas[$veiculo['placa']] = true;

        return $veiculo;
    }

    /**
     * Importa a frota de um .xlsx/.csv com as colunas Revenda, Placa, Tipo, Volume,
     * Disponível e Observação (achadas pelo cabeçalho). A coluna Revenda separa as
     * placas de cada revenda; sem ela, vale a revenda escolhida no formulário.
     * Se alguma linha tiver erro, nada é gravado (nenhuma revenda).
     */
    public function importarFrota(): void
    {
        set_time_limit(120);

        $mesTela = self::mes((string) $this->input('mes', ''));
        $voltar = 'kick-off' . ($mesTela ? '?mes=' . substr($mesTela, 0, 7) : '') . '#frota';

        $revendaPadrao = (string) $this->input('revenda', '');
        if ($revendaPadrao !== '' && !$this->podeAcessarRevenda($revendaPadrao)) {
            $this->voltar($voltar, 'danger', 'Selecione uma revenda válida.');
        }

        $arquivo = $this->arquivosEnviados('planilha', ['xlsx', 'xlsm', 'csv'], $voltar)[0] ?? null;
        if (!$arquivo) {
            $this->voltar($voltar, 'warning', 'Escolha a planilha de placas (.xlsx ou .csv).');
        }

        try {
            [$porRevenda, $erros] = self::lerPlanilhaFrota(
                $arquivo['caminho'],
                $arquivo['extensao'],
                $revendaPadrao ?: null,
                $this->revendasPermitidas()
            );
        } catch (\Throwable $e) {
            Logger::error('Kick off frota: falha ao ler a planilha: ' . $e->getMessage());
            $this->voltar($voltar, 'danger', 'Não foi possível ler a planilha. Use o modelo baixado em "Baixar modelo".');
        }

        if ($erros) {
            $lista = implode('; ', array_slice($erros, 0, 5)) . (count($erros) > 5 ? '; e mais ' . (count($erros) - 5) . ' erro(s)' : '');
            $this->voltar($voltar, 'danger', "Nada foi importado. Corrija a planilha: {$lista}.");
        }
        if (!$porRevenda) {
            $this->voltar($voltar, 'warning', 'Nenhuma placa encontrada na planilha.');
        }

        $substituir = !empty($this->input('substituir'));
        $resultado = (new KickOffVeiculoModel())->importar($porRevenda, $substituir, (int) $this->usuario()['id']);

        $partes = [];
        foreach ($resultado as $revenda => $r) {
            $partes[] = "{$revenda}: {$r['incluidos']} incluída(s), {$r['atualizados']} atualizada(s)" . ($substituir ? ", {$r['excluidos']} excluída(s)" : '');
        }

        Logger::info('Kick off frota importada por ' . $this->usuario()['email'] . ' (' . implode('; ', $partes) . ')');

        $this->voltar($voltar, 'success', 'Frota importada. ' . implode(' · ', $partes) . '.');
    }

    /**
     * Baixa a frota das revendas do usuário em .xlsx, no formato aceito pela importação
     * (serve de modelo): uma linha por placa, com a coluna Revenda.
     */
    public function modeloFrota(): void
    {
        $revendas = $this->revendasPermitidas();

        $linhas = [array_map(fn ($c) => ['v' => $c, 's' => XlsxEscritor::CABECALHO], self::COLUNAS_FROTA)];
        foreach ((new KickOffVeiculoModel())->dasRevendas($revendas) as $revenda => $veiculos) {
            foreach ($veiculos as $v) {
                $linhas[] = [
                    ['v' => $revenda, 's' => XlsxEscritor::TEXTO],
                    ['v' => $v['placa'], 's' => XlsxEscritor::TEXTO],
                    ['v' => KickOffVeiculoModel::TIPOS[$v['tipo']], 's' => XlsxEscritor::TEXTO],
                    ['v' => (int) $v['volume'], 's' => XlsxEscritor::INTEIRO],
                    ['v' => (int) $v['disponivel'] === 1 ? 'Sim' : 'Não', 's' => XlsxEscritor::TEXTO],
                    ['v' => $v['observacao'], 's' => XlsxEscritor::TEXTO],
                ];
            }
        }

        $conteudo = XlsxEscritor::gerar('Frota', $linhas, [10, 14, 14, 12, 13, 40]);
        $nome = count($revendas) === 1 ? 'frota-' . strtolower($revendas[0]) . '.xlsx' : 'frota.xlsx';

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $nome . '"');
        header('Content-Length: ' . strlen($conteudo));
        echo $conteudo;
        exit;
    }

    /** Colunas da planilha de frota (modelo e importação). */
    private const COLUNAS_FROTA = ['Revenda', 'Placa', 'Tipo', 'Volume', 'Disponível', 'Observação'];

    /**
     * Lê a planilha de frota: acha a linha de cabeçalho (com "Placa") e as colunas pelo nome;
     * sem cabeçalho, usa A a F na ordem do modelo (ou A a E sem Revenda, se A já for placa).
     * Revenda da linha: coluna Revenda (sigla ou nome, ex.: "PM" ou "Pará de Minas") ou,
     * vazia, $revendaPadrao. Linhas vazias são ignoradas.
     *
     * @param string[] $permitidas revendas que o usuário pode alterar
     * @return array{0: array<string, array[]>, 1: string[]} revenda => veículos validados, e erros ("linha N: ...")
     */
    private static function lerPlanilhaFrota(string $caminho, string $extensao, ?string $revendaPadrao, array $permitidas): array
    {
        $chaves = ['revenda' => 'revenda', 'unidade' => 'revenda', 'placa' => 'placa', 'tipo' => 'tipo', 'volume' => 'volume', 'capacidade' => 'volume', 'disponivel' => 'disponivel', 'status' => 'disponivel', 'observacao' => 'observacao', 'obs' => 'observacao', 'motivo' => 'observacao'];
        $semAcento = fn (string $t) => strtolower(trim(strtr($t, ['á' => 'a', 'Á' => 'a', 'ã' => 'a', 'Ã' => 'a', 'â' => 'a', 'é' => 'e', 'É' => 'e', 'ê' => 'e', 'í' => 'i', 'Í' => 'i', 'ó' => 'o', 'Ó' => 'o', 'õ' => 'o', 'Õ' => 'o', 'ú' => 'u', 'Ú' => 'u', 'ç' => 'c', 'Ç' => 'c', '.' => ''])));

        // "PM", "pm", "Pará de Minas", "PARA DE MINAS" => "PM".
        $siglas = [];
        foreach (Revenda::REVENDAS as $sigla => $dados) {
            $siglas[strtolower($sigla)] = $sigla;
            $siglas[$semAcento($dados['nome'])] = $sigla;
        }

        $mapa = null;
        $porRevenda = [];
        $erros = [];
        $placas = [];
        $numero = 0;

        foreach (PlanilhaLeitor::linhas($caminho, $extensao) as $linha) {
            $numero++;
            $linha = array_map(fn ($c) => trim((string) $c), $linha);
            if (implode('', $linha) === '') {
                continue;
            }

            if ($mapa === null) {
                $achado = [];
                foreach ($linha as $i => $celula) {
                    $nome = $semAcento($celula);
                    foreach ($chaves as $chave => $campo) {
                        if (str_starts_with($nome, $chave) && !isset($achado[$campo])) {
                            $achado[$campo] = $i;
                        }
                    }
                }
                if (isset($achado['placa'])) {
                    $mapa = $achado;
                    continue;
                }
                // Sem cabeçalho: ordem do modelo; se a 1ª coluna não for revenda, é o layout sem ela.
                $mapa = isset($siglas[$semAcento($linha[0] ?? '')])
                    ? ['revenda' => 0, 'placa' => 1, 'tipo' => 2, 'volume' => 3, 'disponivel' => 4, 'observacao' => 5]
                    : ['placa' => 0, 'tipo' => 1, 'volume' => 2, 'disponivel' => 3, 'observacao' => 4];
            }

            $dados = [];
            foreach ($mapa as $campo => $i) {
                $dados[$campo] = $linha[$i] ?? '';
            }

            $textoRevenda = trim((string) ($dados['revenda'] ?? ''));
            $revenda = $textoRevenda === '' ? $revendaPadrao : ($siglas[$semAcento($textoRevenda)] ?? null);
            if ($revenda === null) {
                $erros[] = $textoRevenda === ''
                    ? "linha {$numero}: informe a revenda (coluna Revenda ou escolha a revenda no formulário)"
                    : "linha {$numero}: revenda \"{$textoRevenda}\" não existe (use " . implode(', ', array_keys(Revenda::REVENDAS)) . ')';
                continue;
            }
            if (!in_array($revenda, $permitidas, true)) {
                $erros[] = "linha {$numero}: sem permissão para a revenda {$revenda}";
                continue;
            }

            $veiculo = KickOffVeiculoModel::validar($dados);
            if (is_string($veiculo)) {
                $erros[] = "linha {$numero}: {$veiculo}";
                continue;
            }
            if (isset($placas[$veiculo['placa']])) {
                $erros[] = "linha {$numero}: placa {$veiculo['placa']} repetida (linha {$placas[$veiculo['placa']]})";
                continue;
            }
            $placas[$veiculo['placa']] = $numero;
            $porRevenda[$revenda][] = $veiculo;
        }

        return [$porRevenda, $erros];
    }

    /**
     * Importa o Vol.Mes (GC) do mês de um .xlsx/.csv com as colunas Revenda, Descrição
     * (opcional) e Volume. Várias linhas por revenda: o Vol.Mes é a soma. Substitui as
     * linhas do mês só das revendas do arquivo. Se alguma linha tiver erro, nada é gravado.
     */
    public function importarVolume(): void
    {
        set_time_limit(120);

        $mes = self::mes((string) $this->input('mes', ''));
        if ($mes === null) {
            $this->voltar('kick-off', 'danger', 'Informe o mês do Kick off.');
        }
        $voltar = 'kick-off?mes=' . substr($mes, 0, 7);

        $revendaPadrao = (string) $this->input('revenda', '');
        if ($revendaPadrao !== '' && !$this->podeAcessarRevenda($revendaPadrao)) {
            $this->voltar($voltar, 'danger', 'Selecione uma revenda válida.');
        }

        $arquivo = $this->arquivosEnviados('planilha', ['xlsx', 'xlsm', 'csv'], $voltar)[0] ?? null;
        if (!$arquivo) {
            $this->voltar($voltar, 'warning', 'Escolha a planilha de volume (.xlsx ou .csv).');
        }

        try {
            [$porRevenda, $erros] = self::lerPlanilhaVolume(
                $arquivo['caminho'],
                $arquivo['extensao'],
                $revendaPadrao ?: null,
                $this->revendasPermitidas()
            );
        } catch (\DomainException $e) {
            $this->voltar($voltar, 'danger', 'Nada foi importado. ' . $e->getMessage());
        } catch (\Throwable $e) {
            Logger::error('Kick off volume: falha ao ler a planilha: ' . $e->getMessage());
            $this->voltar($voltar, 'danger', 'Não foi possível ler a planilha. Use o modelo baixado em "Baixar modelo".');
        }

        if ($erros) {
            $lista = implode('; ', array_slice($erros, 0, 5)) . (count($erros) > 5 ? '; e mais ' . (count($erros) - 5) . ' erro(s)' : '');
            $this->voltar($voltar, 'danger', "Nada foi importado. Corrija a planilha: {$lista}.");
        }
        if (!$porRevenda) {
            $this->voltar($voltar, 'warning', 'Nenhum volume encontrado na planilha.');
        }

        (new KickOffVolumeModel())->importar($porRevenda, $mes, (int) $this->usuario()['id']);

        $partes = [];
        foreach (KickOffVolumeModel::totais($porRevenda) as $revenda => $t) {
            $partes[] = "{$revenda}: " . number_format($t['volume'], 0, ',', '.') . " ({$t['linhas']} linha(s))";
        }

        Logger::info('Kick off volume ' . substr($mes, 0, 7) . ' importado por ' . $this->usuario()['email'] . ' (' . implode('; ', $partes) . ')');

        $this->voltar($voltar, 'success', 'Vol.Mes de ' . date('m/Y', strtotime($mes)) . ' importado. ' . implode(' · ', $partes)
            . '. Clique em Salvar para gravar o Kick off do mês.');
    }

    /**
     * Baixa o volume importado do mês em .xlsx, no formato aceito pela importação (modelo).
     * Mês sem importação: uma linha por revenda com o Vol.Mes salvo (ou vazio).
     */
    public function modeloVolume(): void
    {
        $mes = self::mes((string) $this->input('mes', '')) ?? date('Y-m-01');
        $revendas = $this->revendasPermitidas();
        $importadas = (new KickOffVolumeModel())->linhas($revendas, $mes);
        $salvas = (new KickOffModel())->dasRevendas($revendas, $mes);

        $linhas = [array_map(fn ($c) => ['v' => $c, 's' => XlsxEscritor::CABECALHO], ['Revenda', 'Descrição', 'Volume'])];
        foreach ($revendas as $revenda) {
            $itens = $importadas[$revenda] ?? [['descricao' => null, 'volume' => $salvas[$revenda]['volume_mes']]];
            foreach ($itens as $item) {
                $linhas[] = [
                    ['v' => $revenda, 's' => XlsxEscritor::TEXTO],
                    ['v' => $item['descricao'], 's' => XlsxEscritor::TEXTO],
                    ['v' => $item['volume'] === null ? null : (float) $item['volume'], 's' => XlsxEscritor::MOEDA],
                ];
            }
        }

        $conteudo = XlsxEscritor::gerar('Vol Mes', $linhas, [10, 40, 16]);
        $nome = 'vol-mes-' . substr($mes, 0, 7) . '.xlsx';

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $nome . '"');
        header('Content-Length: ' . strlen($conteudo));
        echo $conteudo;
        exit;
    }

    /**
     * Remove o volume importado do mês de uma revenda (o Vol.Mes volta a ser digitado).
     */
    public function removerVolume(): void
    {
        $mes = self::mes((string) $this->input('mes', ''));
        $revenda = (string) $this->input('revenda', '');
        $voltar = 'kick-off' . ($mes ? '?mes=' . substr($mes, 0, 7) : '');

        if ($mes === null || !$this->podeAcessarRevenda($revenda)) {
            $this->voltar($voltar, 'danger', 'Selecione uma revenda e um mês válidos.');
        }

        $removidas = (new KickOffVolumeModel())->remover($revenda, $mes);
        Logger::info("Kick off volume {$revenda} " . substr($mes, 0, 7) . " removido por " . $this->usuario()['email'] . " ({$removidas} linhas)");

        $this->voltar($voltar, 'success', "Volume importado de {$revenda} removido. O Vol.Mes de {$revenda} volta a ser digitado.");
    }

    /**
     * Lê a planilha de volume: cabeçalho com "Volume" (ou Vol/GC/HL/Quantidade), "Revenda"
     * e "Descrição" (ou Setor/Cliente/Produto); sem cabeçalho, A = Revenda, B = Descrição, C = Volume.
     *
     * @param string[] $permitidas
     * @return array{0: array<string, array[]>, 1: string[]}
     */
    private static function lerPlanilhaVolume(string $caminho, string $extensao, ?string $revendaPadrao, array $permitidas): array
    {
        $chaves = ['revenda' => 'revenda', 'unidade' => 'revenda', 'volume' => 'volume', 'vol' => 'volume', 'gc' => 'volume', 'hl' => 'volume', 'quantidade' => 'volume', 'qtd' => 'volume',
            'descricao' => 'descricao', 'setor' => 'descricao', 'cliente' => 'descricao', 'produto' => 'descricao', 'sku' => 'descricao', 'item' => 'descricao'];
        $siglas = self::siglasRevenda();

        $mapa = null;
        $porRevenda = [];
        $erros = [];
        $numero = 0;

        foreach (PlanilhaLeitor::linhas($caminho, $extensao) as $linha) {
            $numero++;
            $linha = array_map(fn ($c) => trim((string) $c), $linha);
            if (implode('', $linha) === '') {
                continue;
            }

            if ($mapa === null) {
                $achado = self::mapearCabecalho($linha, $chaves);

                // Planilha da Frota (Placa / Tipo / Disponível) tem "Volume" do veículo, não do mês: recusa.
                $daFrota = self::mapearCabecalho($linha, ['placa' => 'placa', 'disponivel' => 'disponivel', 'tipo' => 'tipo']);
                if (isset($daFrota['placa']) || (isset($daFrota['tipo']) && isset($daFrota['disponivel']))) {
                    throw new \DomainException('Esta é a planilha da Frota (tem a coluna Placa). Ela é importada em "Frota > Importar do Excel", lá embaixo. Para o Vol.Mes (GC), use a planilha com Revenda, Descrição e Volume do mês (botão "Baixar modelo" ao lado do Importar do Vol.Mes).');
                }

                if (isset($achado['volume'])) {
                    $mapa = $achado;
                    continue;
                }
                $mapa = ['revenda' => 0, 'descricao' => 1, 'volume' => 2];
            }

            // Linha de total da planilha: ignora (o sistema soma).
            $descricao = mb_substr((string) ($linha[$mapa['descricao'] ?? -1] ?? ''), 0, 100);
            if (preg_match('/^total/i', self::semAcento($descricao)) || preg_match('/^total/i', self::semAcento((string) ($linha[$mapa['revenda'] ?? -1] ?? '')))) {
                continue;
            }

            $textoRevenda = (string) ($linha[$mapa['revenda'] ?? -1] ?? '');
            $revenda = $textoRevenda === '' ? $revendaPadrao : ($siglas[self::semAcento($textoRevenda)] ?? null);
            if ($revenda === null) {
                $erros[] = $textoRevenda === ''
                    ? "linha {$numero}: informe a revenda (coluna Revenda ou escolha a revenda no formulário)"
                    : "linha {$numero}: revenda \"{$textoRevenda}\" não existe (use " . implode(', ', array_keys(Revenda::REVENDAS)) . ')';
                continue;
            }
            if (!in_array($revenda, $permitidas, true)) {
                $erros[] = "linha {$numero}: sem permissão para a revenda {$revenda}";
                continue;
            }

            $textoVolume = (string) ($linha[$mapa['volume']] ?? '');
            $volume = KickOffVolumeModel::volume($textoVolume);
            if ($volume === null || $volume > 9999999999) {
                $erros[] = "linha {$numero}: volume \"" . ($textoVolume ?: 'em branco') . '" inválido';
                continue;
            }

            $porRevenda[$revenda][] = ['descricao' => $descricao !== '' ? $descricao : null, 'volume' => $volume];
        }

        return [$porRevenda, $erros];
    }

    /** Sigla da revenda por sigla ou nome sem acento ("pm", "para de minas" => "PM"). */
    private static function siglasRevenda(): array
    {
        $siglas = [];
        foreach (Revenda::REVENDAS as $sigla => $dados) {
            $siglas[strtolower($sigla)] = $sigla;
            $siglas[self::semAcento($dados['nome'])] = $sigla;
        }

        return $siglas;
    }

    /** Colunas do cabeçalho pelo nome: campo => índice (primeira coluna que casar). */
    private static function mapearCabecalho(array $linha, array $chaves): array
    {
        $achado = [];
        foreach ($linha as $i => $celula) {
            $nome = self::semAcento((string) $celula);
            foreach ($chaves as $chave => $campo) {
                if ($nome !== '' && str_starts_with($nome, $chave) && !isset($achado[$campo])) {
                    $achado[$campo] = $i;
                    break;
                }
            }
        }

        return $achado;
    }

    private static function semAcento(string $texto): string
    {
        return strtolower(trim(strtr($texto, [
            'á' => 'a', 'Á' => 'a', 'ã' => 'a', 'Ã' => 'a', 'â' => 'a', 'Â' => 'a', 'é' => 'e', 'É' => 'e', 'ê' => 'e', 'Ê' => 'e',
            'í' => 'i', 'Í' => 'i', 'ó' => 'o', 'Ó' => 'o', 'õ' => 'o', 'Õ' => 'o', 'ô' => 'o', 'Ô' => 'o', 'ú' => 'u', 'Ú' => 'u',
            'ç' => 'c', 'Ç' => 'c', '.' => '',
        ])));
    }

    /**
     * A Cap FF / Cap Van / Moto do mês sai da frota? Só com frota cadastrada, e no mês
     * atual ou futuro (ou mês passado ainda sem capacidade gravada).
     */
    private static function usaFrota(string $mes, array $veiculos, array $linha): bool
    {
        if ($veiculos === []) {
            return false;
        }

        return $mes >= date('Y-m-01') || ($linha['cap_ff'] === null && $linha['cap_van'] === null);
    }

    /**
     * "2026-11" (campo month do navegador) ou "2026-11-01" => "2026-11-01"; inválido => null.
     */
    private static function mes(string $texto): ?string
    {
        if (!preg_match('/^(\d{4})-(\d{2})(-01)?$/', trim($texto), $m) || !checkdate((int) $m[2], 1, (int) $m[1]) || (int) $m[1] < 2000) {
            return null;
        }

        return "{$m[1]}-{$m[2]}-01";
    }

    /**
     * "28.230" / "15596,19" / "1230" => número; "" => null; inválido => false.
     */
    private static function numero(string $texto, bool $decimal): int|float|null|false
    {
        $texto = str_replace(' ', '', trim($texto));

        if ($texto === '') {
            return null;
        }

        // Formato brasileiro: ponto de milhar e vírgula decimal.
        $texto = str_replace('.', '', $texto);
        $texto = str_replace(',', '.', $texto);

        if ($decimal) {
            return preg_match('/^\d+(\.\d{1,2})?$/', $texto) ? round((float) $texto, 2) : false;
        }

        return ctype_digit($texto) ? (int) $texto : false;
    }
}
