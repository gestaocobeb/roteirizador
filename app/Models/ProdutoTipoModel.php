<?php

namespace App\Models;

/**
 * Tipo de cada produto (planilha "Tipo de produto": Produto x Cesta), por revenda.
 * Usado no Farol para separar o buffer por tipo de produto.
 */
class ProdutoTipoModel extends ImportavelModel
{
    protected string $table = 'produtos_tipos';

    protected array $colunasImportacao = ['produto_codigo', 'produto_descricao', 'tipo'];
}
