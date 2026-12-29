<?php
// =====================================================================
// LISTAS DE TERMOS AGRUPADAS POR CLIENTE (com abrir / fechar)
// - <table data-agrupar-cliente>: as linhas do <tbody> com data-cliente="Nome" são juntadas por cliente
//   (ordem alfabética), cada cliente numa linha-cabeçalho que abre/fecha. Começam fechados, exceto se houver
//   poucos registos (até 10) ou se a tabela tiver data-agrupar-aberto (ex.: há uma pesquisa ativa).
// - Blocos já agrupados no servidor: [data-grupo-cliente] com [data-grupo-cab] (clique) e [data-grupo-corpo].
// - Por cima aparece uma barra: pesquisa (cliente ou qualquer texto do registo), «Expandir todos», «Recolher todos».
// - Pesquisas que já existiam na página: marcar o campo com data-pesquisa-lista → enquanto tiver texto, os
//   clientes com resultados abrem e os outros escondem-se.
// Incluir agruparClienteJs() uma vez, antes de </body>.
// =====================================================================

if (!function_exists('agruparClienteJs')) {
    function agruparClienteJs() {
        return <<<'HTML'
<style>
.grp-barra { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin: 0 0 12px; }
.grp-barra input { flex: 1; min-width: 200px; padding: 9px 12px; border: 1px solid #dcdde1; border-radius: 8px; font-size: 13px; font-family: inherit; }
.grp-barra button { padding: 9px 12px; border: 1px solid #dcdde1; background: #fff; border-radius: 8px; cursor: pointer; font-size: 12px; font-weight: 600; color: #576574; font-family: inherit; }
.grp-barra button:hover { background: #f4f6f8; }
.grp-barra .grp-conta { font-size: 12px; color: #95a5a6; }
tr.grp-cab td { background: #f4f6f8 !important; cursor: pointer; font-weight: 700; color: #2c3e50; padding: 11px 12px !important; border-top: 2px solid #e1e5ea; user-select: none; }
tr.grp-cab td::before { content: none !important; }
tr.grp-cab:hover td { background: #eaeef2 !important; }
tr.grp-cab .grp-seta { display: inline-block; width: 16px; transition: transform .15s; color: #7f8c8d; }
tr.grp-cab.aberto .grp-seta { transform: rotate(90deg); }
.grp-n { display: inline-block; margin-left: 8px; background: #fff; border: 1px solid #dcdde1; border-radius: 10px; padding: 1px 8px; font-size: 11px; color: #576574; font-weight: 600; }
tr.grp-fechado, .grp-escondido { display: none !important; }
[data-grupo-cab] { cursor: pointer; user-select: none; }
[data-grupo-cliente] .grp-seta { display: inline-block; width: 16px; transition: transform .15s; color: #7f8c8d; }
[data-grupo-cliente].aberto .grp-seta { transform: rotate(90deg); }
@media (max-width: 768px) {
    tr.grp-cab { display: block !important; width: 100%; border: none !important; box-shadow: none !important; background: transparent !important; padding: 0 !important; margin: 16px 0 8px !important; }
    tr.grp-cab td { display: block !important; width: 100%; text-align: left !important; justify-content: flex-start !important; border: 1px solid #e1e5ea !important; border-radius: 10px; }
}
</style>
<script>
(function () {
    const norm = s => String(s || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    const LIMITE_ABERTO = 10;

    // Cada grupo: { cab, linhas (tr ou corpo), nome, abrir(bool) }
    function prepararTabela(tab) {
        const tb = tab.tBodies[0]; if (!tb) return null;
        const linhas = [...tb.rows].filter(r => r.hasAttribute('data-cliente'));
        if (!linhas.length) return null;
        let ncol = 0;
        const ref = (tab.tHead && tab.tHead.rows[0]) || linhas[0];
        [...ref.cells].forEach(c => ncol += c.colSpan || 1);
        const mapa = new Map();
        linhas.forEach(r => { const n = (r.dataset.cliente || '').trim() || 'Sem cliente'; if (!mapa.has(n)) mapa.set(n, []); mapa.get(n).push(r); });
        const nomes = [...mapa.keys()].sort((a, b) => a.localeCompare(b, 'pt', { sensitivity: 'base' }));
        const abertoInicial = tab.hasAttribute('data-agrupar-aberto') || linhas.length <= LIMITE_ABERTO;
        const grupos = [];
        nomes.forEach(n => {
            const cab = document.createElement('tr');
            cab.className = 'grp-cab';
            const td = document.createElement('td'); td.colSpan = ncol;
            const rs = mapa.get(n);
            td.innerHTML = '<span class="grp-seta">&#9656;</span> <i class="fa-solid fa-user-tie" style="color:#b32a2a;"></i> ';
            td.appendChild(document.createTextNode(n));
            const b = document.createElement('span'); b.className = 'grp-n'; b.textContent = rs.length + (rs.length === 1 ? ' registo' : ' registos'); td.appendChild(b);
            cab.appendChild(td);
            tb.appendChild(cab);
            rs.forEach(r => tb.appendChild(r));
            const g = { cab, linhas: rs, nome: n, tipo: 'tabela' };
            cab.addEventListener('click', () => definir(g, !g.aberto));
            definir(g, abertoInicial);
            grupos.push(g);
        });
        return grupos;
    }
    function prepararBlocos(blocos) {
        const abertoInicial = blocos.length <= 3 || blocos.some(b => b.hasAttribute('data-agrupar-aberto'));
        return blocos.map(bl => {
            const cab = bl.querySelector('[data-grupo-cab]'), corpo = bl.querySelector('[data-grupo-corpo]');
            if (!cab || !corpo) return null;
            if (!cab.querySelector('.grp-seta')) cab.insertAdjacentHTML('afterbegin', '<span class="grp-seta">&#9656;</span> ');
            const g = { cab, linhas: [corpo], nome: bl.dataset.grupoCliente || cab.textContent, tipo: 'bloco', bloco: bl };
            cab.addEventListener('click', e => { if (e.target.closest('a, button')) return; definir(g, !g.aberto); });
            definir(g, abertoInicial);
            return g;
        }).filter(Boolean);
    }
    function definir(g, abrir) {
        g.aberto = abrir;
        if (g.tipo === 'tabela') { g.cab.classList.toggle('aberto', abrir); g.linhas.forEach(r => r.classList.toggle('grp-fechado', !abrir)); }
        else { g.bloco.classList.toggle('aberto', abrir); g.linhas.forEach(c => c.classList.toggle('grp-fechado', !abrir)); }
    }
    function estadoGuardado(grupos) { return grupos.map(g => g.aberto); }

    function criarBarra(antesDe, grupos) {
        const barra = document.createElement('div');
        barra.className = 'grp-barra';
        const total = grupos.reduce((s, g) => s + (g.tipo === 'tabela' ? g.linhas.length : 1), 0);
        barra.innerHTML = '<input type="search" placeholder="Pesquisar cliente, obra, nº…" aria-label="Pesquisar">'
            + '<button type="button" data-a="abrir"><i class="fa-solid fa-angles-down"></i> Expandir todos</button>'
            + '<button type="button" data-a="fechar"><i class="fa-solid fa-angles-up"></i> Recolher todos</button>'
            + '<span class="grp-conta"></span>';
        barra.querySelector('.grp-conta').textContent = grupos.length + (grupos.length === 1 ? ' cliente' : ' clientes') + (grupos[0] && grupos[0].tipo === 'tabela' ? ' · ' + total + ' registos' : '');
        antesDe.parentNode.insertBefore(barra, antesDe);
        const inp = barra.querySelector('input');
        let antes = null;
        inp.addEventListener('input', () => {
            const termos = norm(inp.value).split(/\s+/).filter(Boolean);
            if (termos.length && antes === null) antes = estadoGuardado(grupos);
            grupos.forEach((g, i) => {
                if (!termos.length) {
                    g.cab.classList.remove('grp-escondido'); if (g.bloco) g.bloco.classList.remove('grp-escondido');
                    g.linhas.forEach(r => r.classList.remove('grp-escondido'));
                    if (antes) definir(g, antes[i]);
                    return;
                }
                const nomeOk = termos.every(t => norm(g.nome).includes(t));
                let algum = false;
                g.linhas.forEach(r => {
                    const ok = nomeOk || termos.every(t => norm(g.nome + ' ' + r.textContent).includes(t));
                    r.classList.toggle('grp-escondido', !ok); if (ok) algum = true;
                });
                g.cab.classList.toggle('grp-escondido', !algum); if (g.bloco) g.bloco.classList.toggle('grp-escondido', !algum);
                if (algum) definir(g, true);
            });
            if (!termos.length) antes = null;
        });
        barra.querySelector('[data-a="abrir"]').addEventListener('click', () => grupos.forEach(g => definir(g, true)));
        barra.querySelector('[data-a="fechar"]').addEventListener('click', () => grupos.forEach(g => definir(g, false)));
        return grupos;
    }

    // Pesquisa que já existia na página (esconde linhas com style.display): abre os clientes com resultados
    function ligarPesquisaExterna(todos) {
        document.querySelectorAll('[data-pesquisa-lista]').forEach(inp => {
            let antes = null;
            const reagir = () => setTimeout(() => {
                const ativo = inp.value.trim() !== '';
                if (ativo && antes === null) antes = todos.map(g => g.aberto);
                todos.forEach((g, i) => {
                    if (!ativo) { g.cab.classList.remove('grp-escondido'); if (antes) definir(g, antes[i]); return; }
                    const algum = g.linhas.some(r => r.style.display !== 'none');
                    g.cab.classList.toggle('grp-escondido', !algum);
                    if (algum) definir(g, true);
                });
                if (!ativo) antes = null;
            }, 0);
            inp.addEventListener('input', reagir); inp.addEventListener('keyup', reagir);
        });
    }

    function iniciar() {
        const todos = [];
        document.querySelectorAll('table[data-agrupar-cliente]').forEach(tab => {
            const g = prepararTabela(tab); if (!g) return;
            criarBarra(tab.closest('.table-responsive, .tabela-wrap') || tab, g); todos.push(...g);
        });
        const blocos = [...document.querySelectorAll('[data-grupo-cliente]')];
        if (blocos.length) { const g = prepararBlocos(blocos); if (g.length) { criarBarra(blocos[0], g); todos.push(...g); } }
        ligarPesquisaExterna(todos);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', iniciar); else iniciar();
})();
</script>
HTML;
    }
}
