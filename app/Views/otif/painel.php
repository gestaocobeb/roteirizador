<?php
/**
 * Página do painel OTIF (aberta no iframe da aba OTIF ou em tela cheia).
 * Não usa o layout do sistema: o painel tem HTML/CSS próprios.
 *
 * @var array $configuracao endereços das rotas e token CSRF para o otif.js
 */
?>
<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>OTIF &middot; <?= e(config('app.name')) ?></title>
<link rel="icon" type="image/png" href="<?= e(asset('img/logo-cobeb.png')) ?>">
<link href="<?= e(asset('css/otif.css')) ?>" rel="stylesheet">
</head>
<body>
<?php require __DIR__ . '/_corpo.php'; ?>
<script>window.OTIF_CFG = <?= json_encode($configuracao, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= e(asset('js/otif.js')) ?>"></script>
</body>
</html>
