/**
 * VDI Confere:
 * - Envio: os relatórios em texto (.csv/.inf/.txt) são reduzidos no navegador às colunas
 *   usadas na análise antes do upload (o 03.02.37 tem mais de 100 colunas e passa de 100 MB;
 *   reduzido fica com poucos MB). O .xlsx vai como está.
 * - Resultado: filtro por grupo (VDE/VDI), busca e download em CSV para Excel (";" e UTF-8 com BOM).
 */
(function () {
    'use strict';

    /** Cabeçalhos (normalizados como Importador::normalizar) que a análise usa, por campo de arquivo. */
    const COLUNAS = {
        visitas: ['cod pdv', 'nome fantasia', 'razao social', 'status do pdv', 'setor vde', 'dia de visita do vde', 'setor vdi', 'dia de visita do vdi'],
        notas: ['cliente', 'status', 'nr pedido', 'nota', 'data captura pedido', 'dt operacao', 'emissao', 'origem do pedido', 'total'],
    };
    /** Sem estes não é o relatório certo: o arquivo vai inteiro e o servidor dá a mensagem. */
    const OBRIGATORIAS = {
        visitas: ['cod pdv', 'dia de visita do vde', 'dia de visita do vdi'],
        notas: ['cliente', 'status', 'total'],
    };

    function normalizar(texto) {
        return String(texto).toLowerCase().trim()
            .normalize('NFD').replace(/[̀-ͯ]/g, '')
            .replace(/[.:?/\-_]/g, ' ')
            .replace(/\s+/g, ' ')
            .trim();
    }

    /** Separa uma linha de CSV (aspas só tratadas quando existem). */
    function separar(linha, delimitador) {
        if (!linha.includes('"')) {
            return linha.split(delimitador);
        }
        const campos = [];
        let atual = '';
        let aspas = false;
        for (let i = 0; i < linha.length; i++) {
            const c = linha[i];
            if (aspas) {
                if (c === '"' && linha[i + 1] === '"') { atual += '"'; i++; }
                else if (c === '"') { aspas = false; }
                else { atual += c; }
            } else if (c === '"') { aspas = true; }
            else if (c === delimitador) { campos.push(atual); atual = ''; }
            else { atual += c; }
        }
        campos.push(atual);
        return campos;
    }

    function celulaCsv(valor) {
        const t = String(valor ?? '').trim();
        return /[";\r\n]/.test(t) ? '"' + t.replace(/"/g, '""') + '"' : t;
    }

    /** Codificação do arquivo pelo 1º MB: UTF-8 se for válido, senão Windows-1252 (padrão do Promax). */
    async function codificacao(arquivo) {
        try {
            new TextDecoder('utf-8', { fatal: true }).decode(await arquivo.slice(0, 1048576).arrayBuffer(), { stream: true });
            return 'utf-8';
        } catch (e) {
            return 'windows-1252';
        }
    }

    /**
     * Lê o arquivo aos pedaços (sem carregar tudo na memória) e chama aoLer(linha) para cada linha.
     * aoProgresso(0..1) é chamado a cada pedaço.
     */
    async function lerLinhas(arquivo, aoLer, aoProgresso) {
        const decoder = new TextDecoder(await codificacao(arquivo));
        const leitor = arquivo.stream().getReader();
        let lidos = 0;
        let resto = '';

        for (;;) {
            const { done, value } = await leitor.read();
            if (done) {
                break;
            }
            lidos += value.byteLength;
            const partes = (resto + decoder.decode(value, { stream: true })).split('\n');
            resto = partes.pop();
            for (const linha of partes) {
                if (aoLer(linha.replace(/\r$/, '')) === false) {
                    await leitor.cancel();
                    return;
                }
            }
            aoProgresso(lidos / arquivo.size);
        }
        resto += decoder.decode();
        if (resto !== '') {
            aoLer(resto.replace(/\r$/, ''));
        }
    }

    const DIAS_VISITA = ['SEG', 'TER', 'QUA', 'QUI', 'SEX', 'SAB'];

    /** Dias de visita válidos (SEG a SAB) somando VDE e VDI. "QUA/SEX/" + "SEG/" = 3 dias. */
    function diasDeVisita(...textos) {
        const dias = new Set();
        textos.forEach((t) => String(t || '').toUpperCase().split('/').forEach((d) => {
            d = d.trim();
            if (DIAS_VISITA.includes(d)) {
                dias.add(d);
            }
        }));
        return dias.size;
    }

    /**
     * Devolve um File só com as colunas usadas e só as linhas que importam, ou null se não achar
     * o cabeçalho (aí o arquivo original é enviado e o servidor explica o problema).
     * - visitas: só clientes bivisita (guarda os códigos em ctx.bivisita);
     * - notas: só notas com status A dos clientes bivisita.
     */
    async function reduzir(arquivo, campo, ctx, aoProgresso) {
        let delimitador = null;
        let usadas = null; // [índice no arquivo, nome normalizado]
        let numero = 0;
        const saida = [];
        const pos = {};

        await lerLinhas(arquivo, (linha) => {
            numero++;
            if (linha === '') {
                return true;
            }
            if (delimitador === null) {
                delimitador = (linha.match(/;/g) || []).length >= (linha.match(/,/g) || []).length ? ';' : ',';
            }
            const campos = separar(linha, delimitador);

            if (usadas === null) {
                const cabecalho = campos.map(normalizar);
                if (OBRIGATORIAS[campo].every((nome) => cabecalho.includes(nome))) {
                    // Primeira ocorrência de cada cabeçalho, como no servidor.
                    usadas = COLUNAS[campo].map((nome) => [cabecalho.indexOf(nome), nome]).filter(([i]) => i >= 0);
                    usadas.forEach(([i, nome], j) => { pos[nome] = j; });
                    saida.push(usadas.map(([i]) => celulaCsv(campos[i])).join(';'));
                }
                return numero <= 31; // cabeçalho não achado nas primeiras linhas: para
            }

            const valores = usadas.map(([i]) => campos[i]);
            const codigo = parseInt(String(valores[pos[campo === 'visitas' ? 'cod pdv' : 'cliente']] || '').replace(/\D/g, ''), 10);
            if (!codigo) {
                return true;
            }
            if (campo === 'visitas') {
                ctx.clientes++;
                const dias = diasDeVisita(valores[pos['dia de visita do vde']], valores[pos['dia de visita do vdi']]);
                if (dias > 0) {
                    ctx.comVisita++;
                }
                if (dias < 2) {
                    return true;
                }
                ctx.bivisita.add(codigo);
            } else {
                if (String(valores[pos.status] || '').trim().toUpperCase() !== 'A') {
                    return true;
                }
                if (ctx.bivisita.size && !ctx.bivisita.has(codigo)) {
                    return true;
                }
            }
            saida.push(valores.map(celulaCsv).join(';'));
            return true;
        }, aoProgresso);

        if (usadas === null) {
            return null;
        }

        const nome = arquivo.name.replace(/\.[^.]+$/, '') + '-reduzido.csv';
        return new File(['﻿' + saida.join('\r\n')], nome, { type: 'text/csv' });
    }

    const form = document.getElementById('formVdiConfere');
    if (form && typeof DataTransfer === 'function') {
        let pronto = false;
        form.addEventListener('submit', async (evento) => {
            if (pronto) {
                return;
            }
            evento.preventDefault();
            evento.stopImmediatePropagation();

            const botao = form.querySelector('button[type="submit"]');
            const aviso = document.getElementById('avisoReducao');
            botao.disabled = true;
            botao.querySelector('.spinner-border')?.classList.remove('d-none');

            // Visitas primeiro: os clientes bivisita filtram as notas.
            const ctx = { bivisita: new Set(), clientes: 0, comVisita: 0 };
            const reduzidos = {};
            try {
                for (const campo of ['visitas', 'notas']) {
                    const input = form.querySelector(`input[type="file"][name="${campo}"]`);
                    const arquivo = input.files[0];
                    if (!arquivo || /\.xlsx$/i.test(arquivo.name)) {
                        continue;
                    }
                    const rotulo = campo === 'visitas' ? 'dias de visita' : 'notas';
                    const reduzido = await reduzir(arquivo, campo, ctx, (p) => {
                        aviso.textContent = `Lendo ${rotulo}: ${Math.round(p * 100)}%`;
                    });
                    if (reduzido) {
                        reduzidos[campo] = reduzido;
                    }
                }
                // Só troca os arquivos depois de reduzir os dois (se algo falhar, vão os originais).
                Object.entries(reduzidos).forEach(([campo, arquivo]) => {
                    const dt = new DataTransfer();
                    dt.items.add(arquivo);
                    form.querySelector(`input[type="file"][name="${campo}"]`).files = dt.files;
                });
                if (reduzidos.visitas) {
                    form.querySelector('input[name="clientes_lidos"]').value = ctx.clientes;
                    form.querySelector('input[name="clientes_com_visita"]').value = ctx.comVisita;
                }
                aviso.textContent = 'Analisando...';
            } catch (erro) {
                aviso.textContent = 'Enviando os arquivos originais...';
            }

            pronto = true;
            form.submit();
        }, true);
    }

    const tabela = document.getElementById('tabelaVdi');
    if (!tabela) {
        return;
    }

    const linhas = Array.from(tabela.tBodies[0].rows);
    const busca = document.getElementById('buscaCliente');
    const caixasSetor = Array.from(document.querySelectorAll('#filtroSetor input[type="checkbox"]'));
    const rotuloSetor = document.getElementById('rotuloSetor');
    let filtro = '';

    function aplicar() {
        const termo = (busca.value || '').trim().toLowerCase();
        // Vários setores: o cliente aparece se for de qualquer um dos marcados.
        const setores = caixasSetor.filter((c) => c.checked).map((c) => c.value.split(':'));
        rotuloSetor.textContent = setores.length === 0 ? 'Todos os setores'
            : setores.length <= 3 ? setores.map(([t, s]) => t.toUpperCase() + ' ' + s).join(', ')
                : setores.length + ' setores';
        linhas.forEach((tr) => {
            const okGrupo = !filtro || tr.dataset.grupo === filtro;
            const okSetor = setores.length === 0 || setores.some(([tipo, codigo]) => tr.dataset['setor' + tipo] === codigo);
            const okBusca = !termo || tr.textContent.toLowerCase().includes(termo);
            tr.hidden = !(okGrupo && okSetor && okBusca);
        });
    }
    caixasSetor.forEach((c) => c.addEventListener('change', aplicar));
    document.getElementById('limparSetor').addEventListener('click', () => {
        caixasSetor.forEach((c) => { c.checked = false; });
        aplicar();
    });

    document.querySelectorAll('#filtroGrupo [data-filtro]').forEach((botao) => {
        botao.addEventListener('click', () => {
            filtro = botao.dataset.filtro;
            document.querySelectorAll('#filtroGrupo [data-filtro]').forEach((b) => b.classList.toggle('active', b === botao));
            aplicar();
        });
    });
    busca.addEventListener('input', aplicar);

    document.getElementById('baixarExcelVdi').addEventListener('click', () => {
        const dados = JSON.parse(document.getElementById('dadosExcelVdi').textContent);
        // Texto iniciado por = + - @ seria fórmula no Excel.
        const celula = (v) => {
            let t = String(v ?? '');
            if (/^[=+\-@]/.test(t)) {
                t = "'" + t;
            }
            return /[";\n]/.test(t) ? '"' + t.replace(/"/g, '""') + '"' : t;
        };
        const csv = '﻿' + dados.map((linha) => linha.map(celula).join(';')).join('\r\n');
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
        const revenda = (document.getElementById('dadosExcelVdi').dataset.revenda || '').toLowerCase();
        link.download = 'vdi-confere-' + (revenda ? revenda + '-' : '') + new Date().toISOString().slice(0, 10) + '.csv';
        document.body.appendChild(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    });
})();
