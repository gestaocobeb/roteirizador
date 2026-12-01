/**
 * Kick off:
 * - troca de mês (campo Mês e lista de meses salvos);
 * - recalcula na tela, enquanto digita, os campos calculados da planilha
 *   (Vol.Medio Diario, Cap TT, % e TT); o servidor recalcula ao salvar;
 * - "Gerar imagem": PNG 16:9 (1920x1080) para apresentação, nas cores da logo,
 *   com os valores que estão na tela. Desenho em <canvas>, JavaScript puro.
 */
(function () {
    'use strict';

    // Troca de mês: abre o Kick off do mês escolhido.
    const formMes = document.getElementById('formMesKickOff');
    if (formMes) {
        const campoMes = document.getElementById('mesKickOff');
        const mesSalvo = document.getElementById('mesSalvoKickOff');
        campoMes.addEventListener('change', function () {
            if (campoMes.value) {
                formMes.submit();
            }
        });
        if (mesSalvo) {
            mesSalvo.addEventListener('change', function () {
                if (mesSalvo.value) {
                    campoMes.value = mesSalvo.value;
                    formMes.submit();
                }
            });
        }
    }

    // Frota: adicionar / remover linhas novas antes de salvar.
    document.querySelectorAll('form[data-frota]').forEach(function (formFrota) {
        const corpo = formFrota.querySelector('[data-linhas]');
        const modelo = formFrota.querySelector('template[data-modelo]');
        let proximo = 1;

        formFrota.querySelector('[data-adicionar-linha]').addEventListener('click', function () {
            const html = modelo.innerHTML.replace(/__N__/g, String(proximo++));
            corpo.insertAdjacentHTML('beforeend', html);
            const placa = corpo.lastElementChild.querySelector('input');
            if (placa) {
                placa.focus();
            }
        });

        corpo.addEventListener('click', function (evento) {
            const botao = evento.target.closest('[data-remover-linha]');
            if (botao) {
                botao.closest('tr').remove();
            }
        });
    });

    // Aba da Frota escolhida volta aberta depois de salvar (#frota).
    if (window.location.hash === '#frota') {
        const frota = document.getElementById('frota');
        if (frota) {
            frota.scrollIntoView();
        }
    }

    const form = document.getElementById('formKickOff');
    if (!form) {
        return;
    }

    // ---------------------------------------------------------------------
    // Recalculo na tela
    // ---------------------------------------------------------------------

    // "28.230" / "15.596,19" => número; vazio ou inválido => null.
    function numero(texto) {
        const limpo = String(texto).replace(/\s/g, '').replace(/\./g, '').replace(',', '.');
        if (limpo === '') {
            return null;
        }
        const valor = Number(limpo);
        return Number.isFinite(valor) ? valor : null;
    }

    function soma(valores) {
        const preenchidos = valores.filter(function (v) { return v !== null; });
        return preenchidos.length ? preenchidos.reduce(function (a, b) { return a + b; }, 0) : null;
    }

    function fmt(valor) {
        return valor === null ? '' : Math.round(valor).toLocaleString('pt-BR');
    }

    function recalcular(revenda) {
        const linhas = form.querySelectorAll('tr[data-revenda="' + revenda + '"]');
        const v = {};
        linhas.forEach(function (tr) {
            tr.querySelectorAll('.kickoff-campo').forEach(function (input) {
                v[input.dataset.campo] = numero(input.value);
            });
        });

        const medio = v.dias_entrega && v.volume_mes !== null ? v.volume_mes / v.dias_entrega : null;

        // Cap Not + Rec = % Not + Rec × (Cap FF + Cap Van / Moto × 3); sem o %, vale a digitada.
        const campoNotRec = form.querySelector('tr[data-revenda="' + revenda + '"] .kickoff-campo[data-campo="cap_noturna_recarga"]');
        if (campoNotRec && v.pct_noturna_recarga !== undefined) {
            const calculada = v.pct_noturna_recarga !== null;
            if (calculada) {
                v.cap_noturna_recarga = v.cap_ff === null && v.cap_van === null
                    ? null
                    : Math.round(((v.cap_ff || 0) + (v.cap_van || 0) * 3) * v.pct_noturna_recarga / 100);
                campoNotRec.value = v.cap_noturna_recarga === null ? '' : v.cap_noturna_recarga.toLocaleString('pt-BR');
            }
            campoNotRec.readOnly = calculada;
            campoNotRec.classList.toggle('kickoff-frota', calculada);
            campoNotRec.title = calculada ? '% Not + Rec × (Cap FF + Cap Van / Moto × 3)' : '';
        }

        const capTt = soma([v.cap_ff, v.cap_van, v.cap_noturna_recarga]);
        const pct = medio && capTt !== null ? capTt / medio - 1 : null;
        const tt = soma([v.viagem_ff, v.van, v.moto, v.recarga, v.noturna]);

        linhas.forEach(function (tr) {
            const celula = function (nome) { return tr.querySelector('[data-calc="' + nome + '"]'); };
            if (celula('volume_medio_diario')) {
                celula('volume_medio_diario').textContent = fmt(medio);
            }
            if (celula('cap_tt')) {
                celula('cap_tt').textContent = fmt(capTt);
            }
            if (celula('percentual')) {
                const td = celula('percentual');
                td.textContent = pct === null ? '' : Math.round(pct * 100).toLocaleString('pt-BR') + '%';
                td.classList.toggle('text-success', pct !== null && pct >= 0);
                td.classList.toggle('text-danger', pct !== null && pct < 0);
            }
            if (celula('tt')) {
                celula('tt').textContent = fmt(tt);
            }
        });
    }

    form.addEventListener('input', function (evento) {
        const tr = evento.target.closest('tr[data-revenda]');
        if (tr && evento.target.classList.contains('kickoff-campo')) {
            recalcular(tr.dataset.revenda);
        }
    });

    // ---------------------------------------------------------------------
    // Imagem para apresentação
    // ---------------------------------------------------------------------

    const botaoImagem = document.getElementById('imagemKickOff');
    if (!botaoImagem) {
        return;
    }

    // Cores da logo COBEB (as mesmas de app.css: --cobeb-azul, --cobeb-amarelo...).
    const COR = {
        fundo: '#ffffff',
        azul: '#0a4fa0',
        azulEscuro: '#083d7c',
        azulProfundo: '#062c5a',
        azulClaro: '#e8f0fa',
        azulSuave: '#f3f7fc',
        amarelo: '#f2b820',
        amareloClaro: '#fdf5dc',
        texto: '#1f2937',
        obs: '#6b7280',
        borda: '#d5deea',
        positivo: '#198754',
        negativo: '#c62828',
    };

    // Slide 16:9: desenho em 1280x720 com escala 1,5 => PNG 1920x1080.
    const LARGURA = 1280;
    const ALTURA = 720;
    const ESCALA = 1.5;
    const MARGEM = 48;
    const ALTURA_FAIXA = 112;
    const FONTE = 'Segoe UI, Roboto, Arial, sans-serif';

    function carregarImagem(src) {
        return new Promise(function (resolve) {
            const img = new Image();
            img.onload = function () { resolve(img); };
            img.onerror = function () { resolve(null); };
            img.src = src;
        });
    }

    function retangulo(ctx, x, y, w, h, r, cor) {
        ctx.fillStyle = cor;
        ctx.beginPath();
        ctx.moveTo(x + r, y);
        ctx.arcTo(x + w, y, x + w, y + h, r);
        ctx.arcTo(x + w, y + h, x, y + h, r);
        ctx.arcTo(x, y + h, x, y, r);
        ctx.arcTo(x, y, x + w, y, r);
        ctx.closePath();
        ctx.fill();
    }

    // Quebra o texto do cabeçalho em até 2 linhas que caibam na largura.
    function linhasDoTexto(ctx, texto, larguraMax) {
        if (ctx.measureText(texto).width <= larguraMax) {
            return [texto];
        }
        const palavras = texto.split(' ');
        let melhor = [texto];
        for (let i = 1; i < palavras.length; i++) {
            const a = palavras.slice(0, i).join(' ');
            const b = palavras.slice(i).join(' ');
            if (ctx.measureText(a).width <= larguraMax && ctx.measureText(b).width <= larguraMax) {
                return [a, b];
            }
            melhor = [a, b];
        }
        return melhor;
    }

    // Lê uma tabela da tela: título do cartão, cabeçalho e linhas (valor do input ou texto).
    // Colunas com data-fora-imagem no cabeçalho (ex.: % Not + Rec) não vão para a imagem.
    function lerTabela(tabela) {
        const titulo = tabela.closest('.card').querySelector('h2').textContent.trim();
        const ths = Array.from(tabela.querySelectorAll('thead th'));
        const fora = ths.map(function (th) { return th.hasAttribute('data-fora-imagem'); });
        const naImagem = function (_, i) { return !fora[i]; };
        const cabecalho = ths.filter(naImagem).map(function (th) {
            return { texto: th.textContent.trim(), destaque: th.hasAttribute('data-destaque') };
        });
        const linhas = Array.from(tabela.querySelectorAll('tbody tr')).map(function (tr) {
            return Array.from(tr.children).filter(naImagem).map(function (celula) {
                const input = celula.querySelector('input');
                const texto = (input ? input.value : celula.textContent).trim();
                let cor = null;
                if (celula.dataset.calc === 'percentual' && texto !== '') {
                    cor = texto.charAt(0) === '-' ? COR.negativo : COR.positivo;
                }
                return { texto: texto, cor: cor };
            });
        });
        return { titulo: titulo, cabecalho: cabecalho, linhas: linhas };
    }

    function desenharTabela(ctx, tabela, y) {
        const larguraTotal = LARGURA - 2 * MARGEM;
        const larguraRevenda = 120;
        const colunas = tabela.cabecalho.length;
        const larguraCol = (larguraTotal - larguraRevenda) / (colunas - 1);
        const alturaCabecalho = 56;
        const alturaLinha = 48;
        const xCol = function (i) { return MARGEM + (i === 0 ? 0 : larguraRevenda + (i - 1) * larguraCol); };
        const wCol = function (i) { return i === 0 ? larguraRevenda : larguraCol; };

        // Título da tabela com marcador amarelo.
        ctx.fillStyle = COR.amarelo;
        ctx.fillRect(MARGEM, y, 6, 26);
        ctx.fillStyle = COR.azulProfundo;
        ctx.font = 'bold 22px ' + FONTE;
        ctx.textAlign = 'left';
        ctx.fillText(tabela.titulo, MARGEM + 16, y + 13);
        y += 40;

        const altura = alturaCabecalho + tabela.linhas.length * alturaLinha;
        retangulo(ctx, MARGEM, y, larguraTotal, altura, 10, COR.borda);
        retangulo(ctx, MARGEM + 1, y + 1, larguraTotal - 2, altura - 2, 9, COR.fundo);

        // Cabeçalho: azul; colunas de total em amarelo.
        ctx.save();
        ctx.beginPath();
        ctx.rect(MARGEM, y, larguraTotal, altura);
        ctx.clip();
        retangulo(ctx, MARGEM, y, larguraTotal, alturaCabecalho + 10, 10, COR.azul);
        tabela.cabecalho.forEach(function (col, i) {
            if (col.destaque) {
                ctx.fillStyle = COR.amarelo;
                ctx.fillRect(xCol(i), y, wCol(i), alturaCabecalho);
            }
        });
        ctx.textAlign = 'center';
        ctx.font = 'bold 16px ' + FONTE;
        tabela.cabecalho.forEach(function (col, i) {
            ctx.fillStyle = col.destaque ? COR.azulProfundo : '#ffffff';
            const linhas = linhasDoTexto(ctx, col.texto, wCol(i) - 12);
            const cx = xCol(i) + wCol(i) / 2;
            if (linhas.length === 1) {
                ctx.fillText(linhas[0], cx, y + alturaCabecalho / 2);
            } else {
                ctx.fillText(linhas[0], cx, y + alturaCabecalho / 2 - 10);
                ctx.fillText(linhas[1], cx, y + alturaCabecalho / 2 + 10);
            }
        });

        // Linhas: revenda em azul escuro, zebra azul suave, totais em amarelo claro.
        tabela.linhas.forEach(function (linha, r) {
            const yl = y + alturaCabecalho + r * alturaLinha;
            ctx.fillStyle = r % 2 ? COR.azulSuave : COR.fundo;
            ctx.fillRect(MARGEM, yl, larguraTotal, alturaLinha);
            tabela.cabecalho.forEach(function (col, i) {
                if (col.destaque) {
                    ctx.fillStyle = COR.amareloClaro;
                    ctx.fillRect(xCol(i), yl, wCol(i), alturaLinha);
                }
            });
            ctx.fillStyle = COR.azulEscuro;
            ctx.fillRect(MARGEM, yl, larguraRevenda, alturaLinha);

            linha.forEach(function (celula, i) {
                const cx = xCol(i) + wCol(i) / 2;
                const cy = yl + alturaLinha / 2;
                if (i === 0) {
                    ctx.fillStyle = '#ffffff';
                    ctx.font = 'bold 20px ' + FONTE;
                } else {
                    ctx.fillStyle = celula.cor || COR.texto;
                    ctx.font = (tabela.cabecalho[i].destaque ? 'bold ' : '') + '20px ' + FONTE;
                }
                ctx.fillText(celula.texto === '' ? '–' : celula.texto, cx, cy);
            });

            // Divisória entre linhas.
            ctx.fillStyle = COR.borda;
            ctx.fillRect(MARGEM + larguraRevenda, yl + alturaLinha - 1, larguraTotal - larguraRevenda, 1);
        });

        // Divisórias entre colunas.
        ctx.fillStyle = COR.borda;
        for (let i = 2; i < colunas; i++) {
            ctx.fillRect(xCol(i), y + alturaCabecalho, 1, altura - alturaCabecalho);
        }
        ctx.restore();

        return y + altura;
    }

    async function desenhar() {
        const canvas = document.createElement('canvas');
        canvas.width = LARGURA * ESCALA;
        canvas.height = ALTURA * ESCALA;
        const ctx = canvas.getContext('2d');
        ctx.scale(ESCALA, ESCALA);
        ctx.textBaseline = 'middle';

        ctx.fillStyle = COR.fundo;
        ctx.fillRect(0, 0, LARGURA, ALTURA);

        // Faixa azul com a logo (num cartão branco) e o título; linha amarela embaixo.
        ctx.fillStyle = COR.azul;
        ctx.fillRect(0, 0, LARGURA, ALTURA_FAIXA);
        ctx.fillStyle = COR.amarelo;
        ctx.fillRect(0, ALTURA_FAIXA, LARGURA, 8);

        let xTitulo = MARGEM;
        const logo = await carregarImagem(botaoImagem.dataset.logo);
        if (logo) {
            const alturaLogo = 56;
            const larguraLogo = logo.width * (alturaLogo / logo.height);
            retangulo(ctx, MARGEM, (ALTURA_FAIXA - alturaLogo - 16) / 2, larguraLogo + 24, alturaLogo + 16, 12, '#ffffff');
            ctx.drawImage(logo, MARGEM + 12, (ALTURA_FAIXA - alturaLogo) / 2, larguraLogo, alturaLogo);
            xTitulo = MARGEM + larguraLogo + 56;
        }

        const titulo = (document.getElementById('tituloMesKickOff') || {}).textContent || 'Kick off';
        ctx.textAlign = 'left';
        ctx.fillStyle = '#ffffff';
        ctx.font = 'bold 38px ' + FONTE;
        ctx.fillText(titulo.replace(/\s+/g, ' ').trim(), xTitulo, 44);
        ctx.font = '20px ' + FONTE;
        ctx.fillStyle = COR.azulClaro;
        ctx.fillText('Capacidade x volume médio diário e veículos por revenda', xTitulo, 82);

        let y = ALTURA_FAIXA + 40;
        form.querySelectorAll('.kickoff-tabela').forEach(function (tabela) {
            y = desenharTabela(ctx, lerTabela(tabela), y) + 36;
        });

        // Rodapé.
        const agora = new Date();
        ctx.textAlign = 'right';
        ctx.fillStyle = COR.obs;
        ctx.font = '14px ' + FONTE;
        ctx.fillText(
            'Gerado em ' + agora.toLocaleDateString('pt-BR') + ' ' + agora.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' }) + ' · Roteirizador COBEB',
            LARGURA - MARGEM,
            ALTURA - 24
        );
        ctx.fillStyle = COR.amarelo;
        ctx.fillRect(0, ALTURA - 6, LARGURA, 6);

        return canvas;
    }

    async function baixar(canvas, nome) {
        const blob = await new Promise(function (resolve) { canvas.toBlob(resolve, 'image/png'); });
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = nome;
        document.body.appendChild(link);
        link.click();
        link.remove();
        setTimeout(function () { URL.revokeObjectURL(link.href); }, 1000);
    }

    botaoImagem.addEventListener('click', async function () {
        botaoImagem.disabled = true;
        try {
            await baixar(await desenhar(), botaoImagem.dataset.arquivo || 'kick-off.png');
        } finally {
            botaoImagem.disabled = false;
        }
    });
})();
