<?php

use App\Controllers\AprovacaoTrocaController;
use App\Controllers\AuthController;
use App\Controllers\BeesLoatController;
use App\Controllers\ConsultaController;
use App\Controllers\CriticaController;
use App\Controllers\FarolController;
use App\Controllers\CteController;
use App\Controllers\TirinhaController;
use App\Controllers\HomeController;
use App\Controllers\ImportacaoController;
use App\Controllers\KickOffController;
use App\Controllers\OtifController;
use App\Controllers\PrioridadeController;
use App\Controllers\RevendaController;
use App\Controllers\SetorController;
use App\Controllers\TrocaController;
use App\Controllers\UsuarioController;
use App\Controllers\VdiConfereController;
use App\Core\Middleware\AuthMiddleware;
use App\Core\Middleware\CsrfMiddleware;
use App\Core\Router;
use App\Middleware\AdminMiddleware;
use App\Middleware\LogisticaMiddleware;
use App\Middleware\UsuarioAtivoMiddleware;

/** @var Router $router */

// Grupos de middlewares (a ordem importa: autenticação, CSRF, perfil).
$logado = [AuthMiddleware::class, UsuarioAtivoMiddleware::class];
$logadoPost = [AuthMiddleware::class, CsrfMiddleware::class, UsuarioAtivoMiddleware::class];
$logistica = [AuthMiddleware::class, LogisticaMiddleware::class];
$logisticaPost = [AuthMiddleware::class, CsrfMiddleware::class, LogisticaMiddleware::class];
$admin = [AuthMiddleware::class, AdminMiddleware::class];
$adminPost = [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class];

// Autenticação
$router->get('/login', [AuthController::class, 'loginForm']);
$router->post('/login', [AuthController::class, 'login'], [CsrfMiddleware::class]);
$router->post('/logout', [AuthController::class, 'logout'], $logadoPost);
$router->get('/primeiro-acesso', [AuthController::class, 'primeiroAcessoForm']);
$router->post('/primeiro-acesso', [AuthController::class, 'primeiroAcesso'], [CsrfMiddleware::class]);
$router->get('/esqueci-senha', [AuthController::class, 'esqueciSenhaForm']);
$router->post('/esqueci-senha', [AuthController::class, 'esqueciSenha'], [CsrfMiddleware::class]);
$router->get('/redefinir-senha/{token}', [AuthController::class, 'redefinirSenhaForm']);
$router->post('/redefinir-senha', [AuthController::class, 'redefinirSenha'], [CsrfMiddleware::class]);

// Painel e consulta
$router->get('/', [HomeController::class, 'index'], $logado);
$router->post('/revenda', [RevendaController::class, 'trocar'], $logadoPost);
$router->post('/sala', [RevendaController::class, 'sala'], $logadoPost);
$router->get('/consulta', [ConsultaController::class, 'index'], $logado);
$router->get('/troca', [TrocaController::class, 'index'], $logado);
$router->get('/aprovacao-troca', [AprovacaoTrocaController::class, 'index'], $logistica);
$router->post('/aprovacao-troca/justificativa', [AprovacaoTrocaController::class, 'justificar'], $logisticaPost);
$router->post('/aprovacao-troca/verba-extra', [AprovacaoTrocaController::class, 'salvarVerbaExtra'], $adminPost);
$router->post('/aprovacao-troca/verba-extra/{id}/remover', [AprovacaoTrocaController::class, 'removerVerbaExtra'], $adminPost);

// Crítica GOD
$router->get('/critica', [CriticaController::class, 'index'], $logado);
$router->post('/critica/decisao', [CriticaController::class, 'decidir'], $logisticaPost);

// Prioridade
$router->get('/prioridade', [PrioridadeController::class, 'index'], $logado);
$router->post('/prioridade', [PrioridadeController::class, 'adicionar'], $logadoPost);
$router->post('/prioridade/{id}/remover', [PrioridadeController::class, 'remover'], $logadoPost);
$router->post('/prioridade/transferir', [PrioridadeController::class, 'transferir'], $logadoPost);
$router->post('/prioridade/transferencias/{id}/remover', [PrioridadeController::class, 'removerTransferencia'], $logadoPost);

// Logística: importações e setores
$router->get('/importacoes', [ImportacaoController::class, 'index'], $logistica);
$router->post('/importacoes', [ImportacaoController::class, 'store'], $logisticaPost);
$router->post('/importacoes/{id}/excluir', [ImportacaoController::class, 'excluir'], $logisticaPost);
$router->get('/setores', [SetorController::class, 'index'], $logistica);
$router->post('/setores', [SetorController::class, 'criar'], $logisticaPost);
// "/setores/mesas" antes de "/setores/{id}" (o Router usa a primeira rota que casar).
$router->post('/setores/mesas', [SetorController::class, 'criarMesa'], $adminPost);
$router->post('/setores/{id}', [SetorController::class, 'atualizar'], $logisticaPost);
$router->post('/setores/mesa/{mesa}/limites', [SetorController::class, 'limitesMesa'], $adminPost);

// Bees Loat: CSV de dias de entrega do BEES
$router->get('/bees-loat', [BeesLoatController::class, 'index'], $logado);
$router->post('/bees-loat/gerar', [BeesLoatController::class, 'gerar'], $logadoPost);

// Farol: painel do dia por revenda (Logística)
$router->get('/farol', [FarolController::class, 'index'], $logistica);
$router->post('/farol/dados', [FarolController::class, 'salvar'], $logisticaPost);
$router->get('/farol/buffer/{revenda}', [FarolController::class, 'exportarBuffer'], $logistica);
$router->get('/farol/mapa/{revenda}/{mapas}', [FarolController::class, 'exportarMapa'], $logistica);

// Tirinha: tirinhas de mapa para impressão (Logística; nada é gravado)
$router->get('/tirinha', [TirinhaController::class, 'index'], $logistica);
$router->post('/tirinha/gerar', [TirinhaController::class, 'gerar'], $logisticaPost);
$router->get('/tirinha/excel', [TirinhaController::class, 'exportar'], $logistica);

// CTE: planilha do CT-e por revenda (Logística); o 03.11.49.02 da Tirinha também alimenta
$router->get('/cte', [CteController::class, 'index'], $logistica);
$router->post('/cte/importar', [CteController::class, 'importar'], $logisticaPost);
$router->post('/cte/salvar', [CteController::class, 'salvar'], $logisticaPost);
$router->get('/cte/exportar/{revenda}', [CteController::class, 'exportar'], $logistica);
$router->post('/cte/fretes', [CteController::class, 'salvarFrete'], $logisticaPost);
$router->post('/cte/fretes/{id}/excluir', [CteController::class, 'excluirFrete'], $logisticaPost);

// Kick off (Logística)
$router->get('/kick-off', [KickOffController::class, 'index'], $logistica);
$router->post('/kick-off', [KickOffController::class, 'salvar'], $logisticaPost);
$router->post('/kick-off/frota', [KickOffController::class, 'salvarFrota'], $logisticaPost);
$router->post('/kick-off/frota/importar', [KickOffController::class, 'importarFrota'], $logisticaPost);
$router->get('/kick-off/frota/modelo', [KickOffController::class, 'modeloFrota'], $logistica);
$router->post('/kick-off/volume/importar', [KickOffController::class, 'importarVolume'], $logisticaPost);
$router->post('/kick-off/volume/remover', [KickOffController::class, 'removerVolume'], $logisticaPost);
$router->get('/kick-off/volume/modelo', [KickOffController::class, 'modeloVolume'], $logistica);

// VDI Confere (Logística): compra do cliente bivisita na visita do VDE e na do VDI
$router->get('/vdi-confere', [VdiConfereController::class, 'index'], $logistica);
$router->post('/vdi-confere/analisar', [VdiConfereController::class, 'analisar'], $logisticaPost);
$router->post('/vdi-confere/limpar', [VdiConfereController::class, 'limpar'], $logisticaPost);

// OTIF (Logística): painel calculado no navegador; relatórios em storage/otif, metas no banco
$router->get('/otif', [OtifController::class, 'index'], $logistica);
$router->get('/otif/painel', [OtifController::class, 'painel'], $logistica);
$router->get('/otif/arquivos', [OtifController::class, 'arquivos'], $logistica);
$router->get('/otif/arquivo', [OtifController::class, 'arquivo'], $logistica);
$router->get('/otif/rmd', [OtifController::class, 'rmd'], $logistica);
$router->get('/otif/metas', [OtifController::class, 'metas'], $logistica);
$router->post('/otif/metas', [OtifController::class, 'salvarMetas'], $logisticaPost);
$router->post('/otif/importar', [OtifController::class, 'importar'], $logisticaPost);

// Administração de usuários
$router->get('/usuarios', [UsuarioController::class, 'index'], $admin);
$router->post('/usuarios', [UsuarioController::class, 'criar'], $adminPost);
$router->post('/usuarios/{id}/status', [UsuarioController::class, 'status'], $adminPost);
$router->post('/usuarios/{id}/senha', [UsuarioController::class, 'senha'], $adminPost);
$router->post('/usuarios/{id}/abas', [UsuarioController::class, 'abas'], $adminPost);
$router->post('/usuarios/{id}/revenda', [UsuarioController::class, 'revenda'], $adminPost);
$router->post('/usuarios/{id}/salas', [UsuarioController::class, 'salas'], $adminPost);
