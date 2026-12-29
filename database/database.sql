-- Script único de criação do banco de dados — Roteirizador COBEB.
-- Padrão COBEB: charset utf8mb4 / collation utf8mb4_unicode_ci (Manual de Desenvolvimento, Seção 3 e 10.2).

-- ---------------------------------------------------------------------------
-- Usuários e perfis de acesso
-- perfil: admin (tudo), logistica (importa dados e decide a Crítica GOD),
-- comercial (consulta a Crítica e registra prioridades apenas da própria Mesa).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS usuarios (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(150) NOT NULL,
    email VARCHAR(150) NOT NULL UNIQUE,
    senha VARCHAR(255) NOT NULL COMMENT 'Hash gerado com password_hash() - Bcrypt',
    perfil ENUM('admin', 'logistica', 'comercial') NOT NULL DEFAULT 'comercial',
    revenda VARCHAR(2) NULL COMMENT 'Revenda da Logística (PM, LP, AB); NULL = todas. Comercial: revenda da Mesa',
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- O primeiro administrador é criado pela tela /primeiro-acesso,
-- disponível somente enquanto esta tabela estiver vazia.

-- Links de "Esqueci minha senha": guarda só o hash SHA-256 do token enviado por e-mail.
-- Uso único, validade de 1 hora; um novo pedido apaga os anteriores do usuário.
CREATE TABLE IF NOT EXISTS redefinicoes_senha (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    usuarios_id INT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL COMMENT 'hash(sha256) do token; o token puro só existe no e-mail',
    expira_em DATETIME NOT NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_redefinicoes_senha_token (token_hash),
    CONSTRAINT fk_redefinicoes_senha_usuarios FOREIGN KEY (usuarios_id) REFERENCES usuarios (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Abas (telas) liberadas para cada usuário, dentro do que o perfil permite.
-- Administradores têm sempre todas as abas e não precisam de registros aqui.
CREATE TABLE IF NOT EXISTS usuarios_abas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    usuarios_id INT UNSIGNED NOT NULL,
    aba VARCHAR(30) NOT NULL,
    UNIQUE KEY uk_usuarios_abas (usuarios_id, aba),
    CONSTRAINT fk_usuarios_abas_usuarios FOREIGN KEY (usuarios_id) REFERENCES usuarios (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Mesas (exibidas como "Sala") de cada usuário do Comercial; obrigatória ao menos uma.
-- O usuário trabalha uma Mesa por vez, escolhida no menu superior.
CREATE TABLE IF NOT EXISTS usuarios_mesas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    usuarios_id INT UNSIGNED NOT NULL,
    mesa SMALLINT UNSIGNED NOT NULL COMMENT 'Código do gerente de vendas',
    UNIQUE KEY uk_usuarios_mesas (usuarios_id, mesa),
    CONSTRAINT fk_usuarios_mesas_usuarios FOREIGN KEY (usuarios_id) REFERENCES usuarios (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Mesas (código do gerente de vendas) e as revendas que cada uma atende:
-- um registro por Mesa + revenda (a Mesa 23 atende LP e AB).
-- Revendas: PM, LP e AB (mapeamento dos códigos em App\Helpers\Revenda).
-- Códigos de setor são únicos entre as revendas; cada setor tem a sua revenda.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS mesas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    codigo SMALLINT UNSIGNED NOT NULL,
    revenda VARCHAR(2) NOT NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_mesas_codigo_revenda (codigo, revenda),
    INDEX idx_mesas_revenda (revenda)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO mesas (codigo, revenda) VALUES
    (52, 'PM'), (53, 'PM'), (54, 'PM'),
    (22, 'LP'), (23, 'LP'),
    (23, 'AB'), (24, 'AB');

-- ---------------------------------------------------------------------------
-- Setores e limites de prioridade por Mesa (antiga planilha "Prioridade")
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS setores (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    codigo SMALLINT UNSIGNED NOT NULL UNIQUE,
    revenda VARCHAR(2) NOT NULL COMMENT 'Revenda do setor (a Mesa pode atender mais de uma)',
    mesa SMALLINT UNSIGNED NOT NULL COMMENT 'Código do gerente de vendas',
    limite_clientes TINYINT UNSIGNED NOT NULL DEFAULT 5,
    limite_hl DECIMAL(8,2) NOT NULL DEFAULT 15.00,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_setores_mesa (mesa),
    INDEX idx_setores_revenda (revenda)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO setores (codigo, revenda, mesa, limite_clientes, limite_hl) VALUES
    (520, 'PM', 52, 5, 15), (521, 'PM', 52, 5, 15), (522, 'PM', 52, 5, 15), (523, 'PM', 52, 5, 15),
    (524, 'PM', 52, 5, 15), (525, 'PM', 52, 5, 15), (526, 'PM', 52, 5, 15), (527, 'PM', 52, 5, 15),
    (530, 'PM', 53, 5, 15), (531, 'PM', 53, 5, 15), (532, 'PM', 53, 5, 15), (533, 'PM', 53, 5, 15),
    (534, 'PM', 53, 5, 15), (535, 'PM', 53, 5, 15), (536, 'PM', 53, 5, 15), (537, 'PM', 53, 5, 15),
    (540, 'PM', 54, 5, 19), (541, 'PM', 54, 5, 19), (542, 'PM', 54, 5, 19), (543, 'PM', 54, 5, 19),
    -- LP: Mesa 22 e Mesa 23 (a 23 também atende AB)
    (221, 'LP', 22, 5, 15), (222, 'LP', 22, 5, 15), (224, 'LP', 22, 5, 15), (225, 'LP', 22, 5, 15),
    (226, 'LP', 22, 5, 15), (227, 'LP', 22, 5, 15), (228, 'LP', 22, 5, 15), (229, 'LP', 22, 5, 15),
    (223, 'LP', 23, 5, 19), (230, 'LP', 23, 5, 19), (231, 'LP', 23, 5, 19), (232, 'LP', 23, 5, 19),
    -- AB: Mesa 23 e Mesa 24
    (233, 'AB', 23, 5, 19),
    (240, 'AB', 24, 5, 15), (241, 'AB', 24, 5, 15), (242, 'AB', 24, 5, 15), (243, 'AB', 24, 5, 15),
    (244, 'AB', 24, 5, 15), (245, 'AB', 24, 5, 15), (246, 'AB', 24, 5, 15);

-- ---------------------------------------------------------------------------
-- Registro das importações de planilhas
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS importacoes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tipo VARCHAR(30) NOT NULL,
    revenda VARCHAR(2) NOT NULL COMMENT 'Cada importação substitui apenas os dados da sua revenda',
    data_referencia DATE NULL COMMENT 'Data de entrega (apenas para pedidos do Cora)',
    arquivo_nome VARCHAR(255) NOT NULL,
    total_linhas INT UNSIGNED NOT NULL DEFAULT 0,
    usuarios_id INT UNSIGNED NOT NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    excluida_em DATETIME NULL COMMENT 'Exclusão lógica: os dados importados foram apagados',
    excluida_por_usuarios_id INT UNSIGNED NULL,
    INDEX idx_importacoes_tipo (tipo, revenda, criado_em),
    CONSTRAINT fk_importacoes_usuarios FOREIGN KEY (usuarios_id) REFERENCES usuarios (id),
    CONSTRAINT fk_importacoes_excluida_por FOREIGN KEY (excluida_por_usuarios_id) REFERENCES usuarios (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Pedidos do Cora aguardando roteirização (um registro por item do export)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS pedidos_cora (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    data_referencia DATE NOT NULL COMMENT 'Data de entrega',
    revenda VARCHAR(2) NOT NULL COMMENT 'Pelo Cód. unidade venda',
    numero_pedido VARCHAR(30) NOT NULL,
    tipo_pedido VARCHAR(40) NULL,
    situacao_pedido VARCHAR(60) NULL,
    situacao_atendimento VARCHAR(60) NULL,
    municipio VARCHAR(100) NULL,
    cliente_codigo INT UNSIGNED NOT NULL,
    cliente_nome VARCHAR(150) NULL,
    nome_fantasia VARCHAR(150) NULL,
    setor_codigo SMALLINT UNSIGNED NULL,
    setor_descricao VARCHAR(100) NULL,
    gerente_codigo SMALLINT UNSIGNED NULL COMMENT 'Mesa',
    valor_total DECIMAL(14,2) NOT NULL DEFAULT 0 COMMENT 'Valor total do pedido (repetido em cada item)',
    volume_hl DECIMAL(12,4) NOT NULL DEFAULT 0 COMMENT 'Volume hectolitro do item',
    produto_descricao VARCHAR(150) NULL,
    critica_fora_rota VARCHAR(150) NULL COMMENT 'Coluna "Críticas 2" do Cora',
    criticas VARCHAR(600) NULL COMMENT 'Críticas 1 a 6 concatenadas',
    idade SMALLINT UNSIGNED NULL COMMENT 'Coluna "Idade" do Cora (dias do pedido)',
    INDEX idx_pedidos_cora_cliente (data_referencia, revenda, cliente_codigo),
    INDEX idx_pedidos_cora_mesa (data_referencia, gerente_codigo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Instalações anteriores à idade do pedido na Crítica GOD (versão 1.13.0).
ALTER TABLE pedidos_cora ADD COLUMN IF NOT EXISTS idade SMALLINT UNSIGNED NULL COMMENT 'Coluna "Idade" do Cora (dias do pedido)' AFTER criticas;

-- ---------------------------------------------------------------------------
-- Cadastros de apoio (substituídos integralmente, por revenda, a cada importação)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS clientes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revenda VARCHAR(2) NOT NULL,
    codigo INT UNSIGNED NOT NULL,
    razao_social VARCHAR(150) NULL,
    nome_fantasia VARCHAR(150) NULL,
    setor_codigo SMALLINT UNSIGNED NULL,
    setor_descricao VARCHAR(100) NULL COMMENT 'Descricao Setor do 01.20.11 (setor do buffer no Farol)',
    cidade VARCHAR(100) NULL,
    bairro VARCHAR(100) NULL,
    dia_visita VARCHAR(40) NULL,
    status_cliente VARCHAR(10) NULL,
    segmento VARCHAR(60) NULL,
    UNIQUE KEY uk_clientes_revenda_codigo (revenda, codigo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Instalações anteriores à descrição do setor no cadastro de clientes (versão 1.8.0).
ALTER TABLE clientes ADD COLUMN IF NOT EXISTS setor_descricao VARCHAR(100) NULL COMMENT 'Descricao Setor do 01.20.11 (setor do buffer no Farol)' AFTER setor_codigo;

CREATE TABLE IF NOT EXISTS historico_compras (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revenda VARCHAR(2) NOT NULL,
    cliente_codigo INT UNSIGNED NOT NULL,
    quantidade INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Linhas de nota no relatório 03.02.37',
    UNIQUE KEY uk_historico_compras_cliente (revenda, cliente_codigo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS clientes_black_list (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revenda VARCHAR(2) NOT NULL,
    cliente_codigo INT UNSIGNED NOT NULL,
    ocorrencias INT UNSIGNED NOT NULL DEFAULT 1,
    UNIQUE KEY uk_clientes_black_list_cliente (revenda, cliente_codigo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS clientes_top_line (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revenda VARCHAR(2) NOT NULL,
    cliente_codigo INT UNSIGNED NOT NULL,
    nome VARCHAR(150) NULL,
    observacao VARCHAR(150) NULL,
    UNIQUE KEY uk_clientes_top_line_cliente (revenda, cliente_codigo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS clientes_travas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revenda VARCHAR(2) NOT NULL,
    cliente_codigo INT UNSIGNED NOT NULL,
    nome VARCHAR(150) NULL,
    setor_codigo SMALLINT UNSIGNED NULL,
    condicao_entrega VARCHAR(255) NULL,
    motivo VARCHAR(255) NULL,
    UNIQUE KEY uk_clientes_travas_cliente (revenda, cliente_codigo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Solicitações de troca/reposição (Promax 03.18.05), um registro por produto.
-- Revenda pelo UNB; Mesa do cliente: setor_codigo -> setores.mesa.
CREATE TABLE IF NOT EXISTS trocas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revenda VARCHAR(2) NOT NULL,
    cliente_codigo INT UNSIGNED NOT NULL,
    cliente_nome VARCHAR(150) NULL,
    solicitacao VARCHAR(30) NULL COMMENT 'Número da solicitação de reposição',
    data_solicitacao DATE NULL,
    status_solicitacao VARCHAR(40) NULL,
    nota_fiscal VARCHAR(40) NULL COMMENT 'Nota Fiscal/Serie',
    produto_codigo VARCHAR(30) NULL,
    produto_descricao VARCHAR(150) NULL,
    quantidade DECIMAL(12,4) NOT NULL DEFAULT 0,
    unidade VARCHAR(10) NULL COMMENT 'U.M.',
    sistema_origem VARCHAR(40) NULL,
    observacao VARCHAR(255) NULL,
    setor_codigo SMALLINT UNSIGNED NULL COMMENT 'Setor Venda',
    valor DECIMAL(14,2) NOT NULL DEFAULT 0 COMMENT 'Valor (R$) do item, usado na Verba de troca',
    motorista_nome VARCHAR(60) NULL COMMENT 'Nome Motorista',
    ajudante1_nome VARCHAR(60) NULL COMMENT '1º "Nome Ajudante - Entrega"',
    ajudante2_nome VARCHAR(60) NULL COMMENT '2º "Nome Ajudante - Entrega"',
    INDEX idx_trocas_cliente (revenda, cliente_codigo, data_solicitacao),
    INDEX idx_trocas_setor (revenda, setor_codigo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Justificativa da Logística por solicitação de troca (aba Aprovação troca), exibida ao
-- Comercial na aba Troca. Fica fora da tabela trocas para sobreviver às reimportações do 03.18.05.
CREATE TABLE IF NOT EXISTS trocas_justificativas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revenda VARCHAR(2) NOT NULL,
    solicitacao VARCHAR(30) NOT NULL COMMENT 'Número da solicitação de reposição',
    cliente_codigo INT UNSIGNED NOT NULL,
    justificativa VARCHAR(500) NOT NULL,
    usuarios_id INT UNSIGNED NOT NULL,
    atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_trocas_justificativas (revenda, solicitacao, cliente_codigo),
    CONSTRAINT fk_trocas_justificativas_usuarios FOREIGN KEY (usuarios_id) REFERENCES usuarios (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Verba de troca extra concedida pelo Administrador a um setor em um mês (aba Aprovação troca).
-- Soma na verba do setor (HL x 10% + extra). Um valor por revenda + setor + mês; fora de
-- trocas/vendas_setores para sobreviver às reimportações.
CREATE TABLE IF NOT EXISTS verbas_extras (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revenda VARCHAR(2) NOT NULL,
    setor_codigo SMALLINT UNSIGNED NOT NULL,
    mes CHAR(7) NOT NULL COMMENT 'AAAA-MM (mês da Data Solicitação das trocas)',
    valor DECIMAL(14,2) NOT NULL,
    motivo VARCHAR(255) NOT NULL,
    usuarios_id INT UNSIGNED NOT NULL,
    atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_verbas_extras (revenda, setor_codigo, mes),
    CONSTRAINT fk_verbas_extras_usuarios FOREIGN KEY (usuarios_id) REFERENCES usuarios (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Volume vendido (HL) por setor (Promax 03.05.09), somado na importação.
-- Base da verba de troca do setor (aba Aprovação troca).
CREATE TABLE IF NOT EXISTS vendas_setores (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revenda VARCHAR(2) NOT NULL,
    setor_codigo SMALLINT UNSIGNED NOT NULL,
    volume_hl DECIMAL(14,4) NOT NULL DEFAULT 0 COMMENT 'Soma de "Quantidade Hecto"',
    UNIQUE KEY uk_vendas_setores (revenda, setor_codigo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Farol (painel do dia por revenda), substitui a "PLANILHA FAROL".
-- Mapas roteirizados (Promax 03.11.49.02), um por linha do relatório. O tipo do mapa
-- (FF, Spot, Recarga) é derivado da placa e da carga em App\Helpers\Farol.
CREATE TABLE IF NOT EXISTS farol_mapas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revenda VARCHAR(2) NOT NULL COMMENT 'Pela coluna UNB',
    data_entrega DATE NULL,
    numero_mapa VARCHAR(20) NULL,
    veiculo VARCHAR(30) NULL,
    placa VARCHAR(20) NOT NULL,
    carga VARCHAR(30) NOT NULL COMMENT 'Fixa ou Freteiro',
    entregas INT UNSIGNED NOT NULL DEFAULT 0,
    caixas DECIMAL(12,2) NOT NULL DEFAULT 0,
    peso DECIMAL(12,2) NOT NULL DEFAULT 0,
    clientes TEXT NULL COMMENT 'Coluna Clientes do 03.11.49.02: códigos separados por /, na ordem do mapa',
    INDEX idx_farol_mapas_revenda (revenda)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Clientes de cada mapa, para a lista da recarga no Farol (versão 1.11.0).
ALTER TABLE farol_mapas ADD COLUMN IF NOT EXISTS clientes TEXT NULL COMMENT 'Coluna Clientes do 03.11.49.02: códigos separados por /, na ordem do mapa' AFTER peso;

-- Pedidos do Cora (pedidos_roteirizacao), volume somado por pedido e situação.
-- Farol: roteirizado = ENVIADO_HUB_FATURAMENTO + AGUARDANDO_ROTEIRIZACAO; buffer = REPROGRAMADO.
CREATE TABLE IF NOT EXISTS farol_buffer (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revenda VARCHAR(2) NOT NULL COMMENT 'Pelo CodigoFilialVenda',
    numero_pedido VARCHAR(30) NOT NULL,
    cliente_codigo INT UNSIGNED NOT NULL,
    nome_fantasia VARCHAR(150) NULL,
    tipo_pedido VARCHAR(40) NULL,
    situacao_pedido VARCHAR(40) NULL COMMENT 'SituacaoPedido (coluna K)',
    tipo_buffer VARCHAR(30) NOT NULL,
    setor_codigo SMALLINT UNSIGNED NULL,
    setor_descricao VARCHAR(100) NULL,
    volume_hl DECIMAL(12,4) NOT NULL DEFAULT 0,
    INDEX idx_farol_buffer_revenda (revenda, tipo_buffer)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Instalações criadas antes do setor no buffer (versão 1.6.0).
ALTER TABLE farol_buffer ADD COLUMN IF NOT EXISTS setor_codigo SMALLINT UNSIGNED NULL AFTER tipo_buffer;
ALTER TABLE farol_buffer ADD COLUMN IF NOT EXISTS setor_descricao VARCHAR(100) NULL AFTER setor_codigo;
-- Novo arquivo do Cora com a situação do pedido (versão 1.8.0).
ALTER TABLE farol_buffer ADD COLUMN IF NOT EXISTS situacao_pedido VARCHAR(40) NULL COMMENT 'SituacaoPedido (coluna K)' AFTER tipo_pedido;

-- HL do arquivo do Cora (pedidos_roteirizacao) somado por situação e produto (Item),
-- gravado junto com farol_buffer. Base do buffer por tipo de produto (versão 1.15.0).
CREATE TABLE IF NOT EXISTS farol_buffer_produtos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revenda VARCHAR(2) NOT NULL,
    situacao_pedido VARCHAR(40) NOT NULL COMMENT 'SituacaoPedido (coluna K)',
    produto_codigo INT UNSIGNED NOT NULL COMMENT 'Item',
    produto_descricao VARCHAR(150) NULL COMMENT 'DescricaoItem',
    volume_hl DECIMAL(12,4) NOT NULL DEFAULT 0,
    INDEX idx_farol_buffer_produtos (revenda, situacao_pedido, produto_codigo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tipo de cada produto (planilha "Tipo de produto": Produto x Cesta), por revenda.
-- Importação com "Todas" grava a mesma lista em todas as revendas do usuário.
CREATE TABLE IF NOT EXISTS produtos_tipos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revenda VARCHAR(2) NOT NULL,
    produto_codigo INT UNSIGNED NOT NULL,
    produto_descricao VARCHAR(150) NULL,
    tipo VARCHAR(60) NOT NULL COMMENT 'Coluna Cesta (ex.: Cerveja OW, NAB TT)',
    UNIQUE KEY uk_produtos_tipos (revenda, produto_codigo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dados digitados no Farol por revenda (não vêm de relatório): volume vendido do
-- Promax 03.01.47.01 (Quebra 1: Geral) e observações dos mapas Spot e da recarga.
CREATE TABLE IF NOT EXISTS farol_revendas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revenda VARCHAR(2) NOT NULL,
    volume_vendido_hl DECIMAL(12,2) NULL,
    observacao_spot VARCHAR(150) NULL,
    observacao_recarga VARCHAR(150) NULL,
    mapas_ff_ajuste SMALLINT UNSIGNED NULL COMMENT 'Mapas FF informados (NULL = do 03.11.49.02)',
    mapas_spot_ajuste SMALLINT UNSIGNED NULL COMMENT 'Mapas Spot informados (NULL = do 03.11.49.02)',
    recargas_ajuste SMALLINT UNSIGNED NULL COMMENT 'Recargas informadas (NULL = do 03.11.49.02)',
    ajuste_data DATE NULL COMMENT 'Entrega dos mapas quando os ajustes foram salvos',
    ajuste_justificativa VARCHAR(255) NULL COMMENT 'Por que as quantidades foram ajustadas',
    usuarios_id INT UNSIGNED NOT NULL,
    atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_farol_revendas (revenda),
    CONSTRAINT fk_farol_revendas_usuarios FOREIGN KEY (usuarios_id) REFERENCES usuarios (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ajuste manual das quantidades de mapas FF, Spot e recarga (valem só para a entrega de ajuste_data).
ALTER TABLE farol_revendas ADD COLUMN IF NOT EXISTS mapas_ff_ajuste SMALLINT UNSIGNED NULL COMMENT 'Mapas FF informados (NULL = do 03.11.49.02)' AFTER observacao_recarga;
ALTER TABLE farol_revendas ADD COLUMN IF NOT EXISTS mapas_spot_ajuste SMALLINT UNSIGNED NULL COMMENT 'Mapas Spot informados (NULL = do 03.11.49.02)' AFTER mapas_ff_ajuste;
ALTER TABLE farol_revendas ADD COLUMN IF NOT EXISTS recargas_ajuste SMALLINT UNSIGNED NULL COMMENT 'Recargas informadas (NULL = do 03.11.49.02)' AFTER mapas_spot_ajuste;
ALTER TABLE farol_revendas ADD COLUMN IF NOT EXISTS ajuste_data DATE NULL COMMENT 'Entrega dos mapas quando os ajustes foram salvos' AFTER recargas_ajuste;
ALTER TABLE farol_revendas ADD COLUMN IF NOT EXISTS ajuste_justificativa VARCHAR(255) NULL COMMENT 'Por que as quantidades foram ajustadas' AFTER ajuste_data;

-- Kick off (substitui a planilha "Kick off"): uma linha por revenda e mês, digitada na tela.
-- Vol. médio diário, Cap TT, % e TT são calculados na aplicação (NULL = vazio).
CREATE TABLE IF NOT EXISTS kickoff_revendas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revenda VARCHAR(2) NOT NULL,
    mes DATE NOT NULL COMMENT 'Mês do Kick off (sempre o dia 1)',
    dias_entrega TINYINT UNSIGNED NULL COMMENT 'Dias de entrega no mês',
    volume_mes DECIMAL(12,2) NULL COMMENT 'Volume do mês (GC)',
    cap_ff SMALLINT UNSIGNED NULL COMMENT 'Capacidade diária FF',
    cap_van SMALLINT UNSIGNED NULL COMMENT 'Capacidade diária Van / Moto',
    pct_noturna_recarga DECIMAL(5,2) NULL COMMENT '% do mês sobre Cap FF + Cap Van / Moto x 3 (15 = 15%)',
    cap_noturna_recarga SMALLINT UNSIGNED NULL COMMENT 'Capacidade diária Noturna + Recarga (com o %, calculada)',
    viagem_ff SMALLINT UNSIGNED NULL COMMENT '1ª viagem FF',
    van SMALLINT UNSIGNED NULL,
    moto SMALLINT UNSIGNED NULL,
    recarga SMALLINT UNSIGNED NULL,
    noturna SMALLINT UNSIGNED NULL,
    caminhoes SMALLINT UNSIGNED NULL COMMENT 'Total de caminhões',
    usuarios_id INT UNSIGNED NOT NULL,
    atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_kickoff_revendas (revenda, mes),
    CONSTRAINT fk_kickoff_revendas_usuarios FOREIGN KEY (usuarios_id) REFERENCES usuarios (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cap Not + Rec pelo % do mês (Cap FF + Cap Van / Moto x 3).
ALTER TABLE kickoff_revendas ADD COLUMN IF NOT EXISTS pct_noturna_recarga DECIMAL(5,2) NULL COMMENT '% do mês sobre Cap FF + Cap Van / Moto x 3 (15 = 15%)' AFTER cap_van;

-- Frota do Kick off: cadastro único por revenda (não é por mês). A soma do volume
-- dos caminhões disponíveis é a Cap FF; a das vans e motos disponíveis, a Cap Van / Moto.
CREATE TABLE IF NOT EXISTS kickoff_veiculos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revenda VARCHAR(2) NOT NULL,
    placa VARCHAR(7) NOT NULL COMMENT 'Sem hífen, maiúscula (ABC1234 ou ABC1D23)',
    tipo ENUM('caminhao', 'van', 'moto') NOT NULL,
    volume SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Volume que o veículo carrega (mesma unidade da Cap FF)',
    disponivel TINYINT(1) NOT NULL DEFAULT 1,
    observacao VARCHAR(100) NULL COMMENT 'Motivo da indisponibilidade',
    usuarios_id INT UNSIGNED NOT NULL,
    atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_kickoff_veiculos (revenda, placa),
    CONSTRAINT fk_kickoff_veiculos_usuarios FOREIGN KEY (usuarios_id) REFERENCES usuarios (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Vol.Mes (GC) do Kick off importado do Excel: linhas por revenda e mês (setor, cliente,
-- produto...). A soma do volume da revenda no mês é o Vol.Mes; cada importação substitui
-- as linhas do mês das revendas que estão no arquivo.
CREATE TABLE IF NOT EXISTS kickoff_volumes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revenda VARCHAR(2) NOT NULL,
    mes DATE NOT NULL COMMENT 'Mês do Kick off (sempre o dia 1)',
    descricao VARCHAR(100) NULL COMMENT 'Setor, cliente, produto... (opcional)',
    volume DECIMAL(12,2) NOT NULL,
    usuarios_id INT UNSIGNED NOT NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_kickoff_volumes_revenda_mes (revenda, mes),
    CONSTRAINT fk_kickoff_volumes_usuarios FOREIGN KEY (usuarios_id) REFERENCES usuarios (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Indicadores de vendas (Promax 17.03), coluna "Valor" de cada "Cod. ID".
-- Verba de troca usa 563 (volume HL saída) - 564 (volume HL devolução).
CREATE TABLE IF NOT EXISTS indicadores_vendas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revenda VARCHAR(2) NOT NULL,
    codigo INT UNSIGNED NOT NULL COMMENT 'Cod. ID',
    descricao VARCHAR(100) NULL,
    valor DECIMAL(16,4) NOT NULL DEFAULT 0,
    UNIQUE KEY uk_indicadores_vendas (revenda, codigo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Notas de troca em rota (Promax 03.02.37), um registro por item da nota.
-- Substituídas por revenda a cada importação (a última importação é a rota do dia).
CREATE TABLE IF NOT EXISTS trocas_notas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revenda VARCHAR(2) NOT NULL,
    operacao SMALLINT UNSIGNED NULL,
    data_operacao DATE NULL,
    data_emissao DATE NULL,
    nota INT UNSIGNED NOT NULL,
    serie VARCHAR(10) NULL,
    cliente_codigo INT UNSIGNED NOT NULL,
    cliente_nome VARCHAR(150) NULL,
    produto_codigo VARCHAR(30) NULL,
    produto_descricao VARCHAR(150) NULL,
    unidade VARCHAR(10) NULL,
    quantidade DECIMAL(12,4) NOT NULL DEFAULT 0,
    valor_total DECIMAL(14,2) NOT NULL DEFAULT 0,
    mapa VARCHAR(30) NULL,
    numero_pedido VARCHAR(30) NULL,
    status_nfe VARCHAR(40) NULL,
    setor_codigo SMALLINT UNSIGNED NULL COMMENT 'NULL quando o relatório traz 000000',
    INDEX idx_trocas_notas_setor (revenda, setor_codigo),
    INDEX idx_trocas_notas_cliente (revenda, cliente_codigo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Trabalho diário do Comercial
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS prioridades (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    data_referencia DATE NOT NULL,
    revenda VARCHAR(2) NOT NULL,
    cliente_codigo INT UNSIGNED NOT NULL,
    setor_codigo SMALLINT UNSIGNED NOT NULL,
    observacao VARCHAR(255) NULL,
    usuarios_id INT UNSIGNED NOT NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_prioridades_data_cliente (data_referencia, revenda, cliente_codigo),
    INDEX idx_prioridades_setor (data_referencia, setor_codigo),
    CONSTRAINT fk_prioridades_usuarios FOREIGN KEY (usuarios_id) REFERENCES usuarios (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Transferência de saldo de prioridade entre setores da mesma Mesa, válida
-- somente para a data de entrega (o limite cadastrado em setores não muda).
-- Limite do dia = limite do setor - enviado + recebido.
CREATE TABLE IF NOT EXISTS prioridades_transferencias (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    data_referencia DATE NOT NULL,
    mesa SMALLINT UNSIGNED NOT NULL,
    setor_origem_codigo SMALLINT UNSIGNED NOT NULL,
    setor_destino_codigo SMALLINT UNSIGNED NOT NULL,
    clientes TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Vagas de cliente transferidas',
    hl DECIMAL(8,2) NOT NULL DEFAULT 0 COMMENT 'HL transferido',
    usuarios_id INT UNSIGNED NOT NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_prioridades_transferencias_mesa (data_referencia, mesa),
    CONSTRAINT fk_prioridades_transferencias_usuarios FOREIGN KEY (usuarios_id) REFERENCES usuarios (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS criticas_decisoes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    data_referencia DATE NOT NULL,
    revenda VARCHAR(2) NOT NULL,
    cliente_codigo INT UNSIGNED NOT NULL,
    decisao VARCHAR(30) NOT NULL,
    observacao VARCHAR(255) NULL,
    usuarios_id INT UNSIGNED NOT NULL,
    atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_criticas_decisoes_data_cliente (data_referencia, revenda, cliente_codigo),
    CONSTRAINT fk_criticas_decisoes_usuarios FOREIGN KEY (usuarios_id) REFERENCES usuarios (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- OTIF: configuração do painel em JSON (chave 'metas' = metas por unidade e régua dos clusters).
-- Os relatórios (consulta-pedidos*.csv e RMD .xlsx) ficam em storage/otif, não no banco.
CREATE TABLE IF NOT EXISTS otif_configuracoes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    chave VARCHAR(40) NOT NULL,
    valor MEDIUMTEXT NOT NULL COMMENT 'JSON no formato do painel (public/assets/js/otif.js)',
    usuarios_id INT UNSIGNED NOT NULL,
    atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_otif_configuracoes_chave (chave),
    CONSTRAINT fk_otif_configuracoes_usuarios FOREIGN KEY (usuarios_id) REFERENCES usuarios (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- OTIF: expurgos feitos pelo administrador. Os pedidos do cliente com essa Data entrega
-- (na unidade da revenda) ficam fora de todos os indicadores do painel. Só gravado aqui;
-- os relatórios em storage/otif não são alterados.
CREATE TABLE IF NOT EXISTS otif_expurgos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revenda VARCHAR(2) NOT NULL,
    cliente_codigo INT UNSIGNED NOT NULL COMMENT 'Cód. cliente do consulta-pedidos',
    data_entrega DATE NOT NULL COMMENT 'Data entrega do consulta-pedidos',
    motivo VARCHAR(255) NOT NULL,
    usuarios_id INT UNSIGNED NOT NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_otif_expurgos (revenda, cliente_codigo, data_entrega),
    CONSTRAINT fk_otif_expurgos_usuarios FOREIGN KEY (usuarios_id) REFERENCES usuarios (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
