<?php
// =====================================================================
// OBRAS / INSTALAÇÕES NAS LISTAS DE ESCOLHA E PESQUISAS — formato único
//   «26xxxx | Nome do cliente | Nome da obra/instalação»  (partes vazias omitidas)
// - obraRotulo(): o texto de cada opção (PHP). Em JavaScript: obraRotulo(ref, cliente, nome).
// - Qualquer <select data-pesquisa-obra> ganha uma caixa de pesquisa por cima, que encontra por
//   qualquer uma das três partes (sem ligar a acentos nem maiúsculas). Incluir obraPesquisaJs() uma vez.
// =====================================================================

if (!function_exists('obraRotulo')) {
    function obraRotulo($ref, $cliente, $nome) {
        return implode(' | ', array_filter([trim((string)$ref), trim((string)$cliente), trim((string)$nome)], 'strlen'));
    }
}

if (!function_exists('obraPesquisaJs')) {
    function obraPesquisaJs() {
        return <<<'JS'
<script>
function obraRotulo(ref, cliente, nome) { return [ref, cliente, nome].map(v => String(v || '').trim()).filter(Boolean).join(' | '); }
(function () {
    const norm = s => String(s || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    function filtrar(sel, txt) {
        const termos = norm(txt).split(/\s+/).filter(Boolean);
        sel.querySelectorAll('option').forEach(op => {
            if (op.value === '' || op.value === 'nova' || op.selected) { op.hidden = false; return; }   // fixas: «-- Selecione --», «+ Nova»
            const t = norm(op.textContent);
            op.hidden = termos.length > 0 && !termos.every(p => t.includes(p));
        });
        sel.querySelectorAll('optgroup').forEach(g => { g.hidden = ![...g.querySelectorAll('option')].some(o => !o.hidden); });
    }
    function ligar(sel) {
        if (sel.dataset.pesquisaLigada) return;
        sel.dataset.pesquisaLigada = '1';
        const inp = document.createElement('input');
        inp.type = 'search';
        inp.className = 'pesquisa-obra';
        inp.placeholder = 'Pesquisar: nº, cliente ou nome…';
        inp.setAttribute('aria-label', 'Pesquisar obra ou instalação');
        // O navegador não pode preencher esta caixa sozinho (ex.: o Edge punha o nome de utilizador
        // guardado quando há um campo de password a seguir) — senão a lista ficava vazia
        inp.autocomplete = 'off';
        inp.setAttribute('autocomplete', 'off');
        inp.setAttribute('data-lpignore', 'true');
        inp.setAttribute('data-form-type', 'other');
        let escrito = false;
        ['keydown', 'paste', 'drop'].forEach(ev => inp.addEventListener(ev, () => { escrito = true; }));
        inp.style.cssText = 'width:100%; box-sizing:border-box; padding:8px 10px; margin-bottom:6px; border:1px solid #dcdde1; border-radius:6px; font-size:13px; font-family:inherit;';
        sel.parentNode.insertBefore(inp, sel);
        const aoMudar = () => {
            if (!escrito && inp.value !== '') inp.value = '';   // preenchido pelo navegador, não pela pessoa
            filtrar(sel, inp.value);
        };
        inp.addEventListener('input', aoMudar);
        inp.addEventListener('change', aoMudar);
        // Para as janelas que reaproveitam a lista: limpar a pesquisa ao abrir
        sel.limparPesquisa = () => { inp.value = ''; escrito = false; filtrar(sel, ''); };
        // As opções podem ser refeitas (ex.: ao mudar o cliente): volta a aplicar a pesquisa
        new MutationObserver(() => filtrar(sel, inp.value)).observe(sel, { childList: true, subtree: true });
    }
    function ligarTodos() { document.querySelectorAll('select[data-pesquisa-obra]').forEach(ligar); }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', ligarTodos); else ligarTodos();
})();
</script>
JS;
    }
}
