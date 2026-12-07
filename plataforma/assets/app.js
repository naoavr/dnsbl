/* DNSBL v2.9 — comportamento do backoffice */
(function () {
    'use strict';

    // Tabelas em cartões no telemóvel: cada célula recebe o nome da coluna.
    // O conteúdo da célula é envolvido num <span> (os elementos são movidos, não copiados).
    document.querySelectorAll('table.table').forEach(function (table) {
        var ths = table.querySelectorAll('thead th');
        if (!ths.length) { return; }
        var labels = Array.prototype.map.call(ths, function (th) { return th.textContent.trim(); });
        table.classList.add('table-cards');
        table.querySelectorAll('tbody tr').forEach(function (tr) {
            var col = 0, titulo = false;
            Array.prototype.forEach.call(tr.children, function (td) {
                var label = labels[col] || '';
                col += td.colSpan || 1;
                if (td.colSpan > 1) { td.classList.add('td-total'); return; }
                if (label === '' && td.querySelector('input[type="checkbox"]')) { label = 'Escolher'; }
                td.setAttribute('data-label', label);
                if (!titulo && label !== '' && !td.querySelector('input[type="checkbox"]')) { td.classList.add('td-titulo'); titulo = true; }
                if (td.textContent.trim() === '' && !td.querySelector('input, button, a, svg, img')) { td.classList.add('td-vazio'); }
                var v = document.createElement('span');
                v.className = 'td-v';
                while (td.firstChild) { v.appendChild(td.firstChild); }
                td.appendChild(v);
            });
        });
    });

    // Menus do canto superior direito (Definições e utilizador): só um aberto de cada vez
    var menus = document.querySelectorAll('.user-menu');
    var fecharMenus = function (exceto) {
        menus.forEach(function (m) {
            if (m === exceto) { return; }
            m.classList.remove('is-open');
            var b = m.querySelector('[data-user-menu]');
            if (b) { b.setAttribute('aria-expanded', 'false'); }
        });
    };
    menus.forEach(function (m) {
        var b = m.querySelector('[data-user-menu]');
        if (!b) { return; }
        b.addEventListener('click', function (e) {
            e.stopPropagation();
            fecharMenus(m);
            var open = m.classList.toggle('is-open');
            b.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    });
    var menu = menus.length ? menus[0] : null;
    if (menu) {
        document.addEventListener('click', function (e) {
            var dentro = false;
            menus.forEach(function (m) { if (m.contains(e.target)) { dentro = true; } });
            if (!dentro) { fecharMenus(null); }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                fecharMenus(null);
                document.body.classList.remove('sidebar-open');
            }
        });
    }

    // Menu lateral em ecrãs pequenos
    var toggles = document.querySelectorAll('[data-toggle-sidebar]');
    var setSidebar = function (open) {
        document.body.classList.toggle('sidebar-open', open);
        toggles.forEach(function (t) { t.setAttribute('aria-expanded', open ? 'true' : 'false'); });
    };
    toggles.forEach(function (el) {
        el.addEventListener('click', function () { setSidebar(!document.body.classList.contains('sidebar-open')); });
    });
    document.querySelectorAll('[data-close-sidebar]').forEach(function (el) {
        el.addEventListener('click', function () { setSidebar(false); });
    });
    // Fecha o menu ao escolher uma página e ao passar para ecrã largo
    document.querySelectorAll('.sidebar .nav-link').forEach(function (el) {
        el.addEventListener('click', function () { setSidebar(false); });
    });
    if (window.matchMedia) {
        var largo = window.matchMedia('(min-width: 901px)');
        var aoMudar = function () { if (largo.matches) { setSidebar(false); } };
        if (largo.addEventListener) { largo.addEventListener('change', aoMudar); } else if (largo.addListener) { largo.addListener(aoMudar); }
    }

    // Separadores com deslocamento horizontal (telemóvel): mostra o separador ativo
    document.querySelectorAll('.tabs').forEach(function (nav) {
        var act = nav.querySelector('.tab.is-active');
        if (act && nav.scrollWidth > nav.clientWidth) {
            nav.scrollLeft = act.offsetLeft - (nav.clientWidth - act.offsetWidth) / 2;
        }
    });

    // Verifica, a partir do browser, se a pasta data/ está acessível pela web
    var content = document.querySelector('.content');
    if (content && window.fetch) {
        fetch('data/acesso-teste.txt?' + Date.now(), { cache: 'no-store', credentials: 'omit' })
            .then(function (r) { return r.ok ? r.text() : ''; })
            .then(function (t) {
                if (t.indexOf('DNSBL-TESTE-ACESSO') === -1) { return; }
                var a = document.createElement('div');
                a.className = 'alert alert-error';
                a.setAttribute('role', 'alert');
                a.innerHTML = '<strong>A pasta data/ está acessível pela web.</strong> A base de dados, com as palavras-passe cifradas e o token de exportação, pode ser descarregada por qualquer pessoa. Bloqueie o acesso às pastas app/, bin/, config/, data/ e rbldnsd/ (ver INSTALAR.md, passo 1.2).';
                content.insertBefore(a, content.firstChild);
            })
            .catch(function () {});
    }

    // Atualização automática enquanto há uma operação em curso
    var auto = document.querySelector('[data-auto-refresh]');
    if (auto) {
        setTimeout(function () { window.location.reload(); }, (parseInt(auto.getAttribute('data-auto-refresh'), 10) || 3) * 1000);
    }

    // Confirmação quando um campo sensível é alterado
    document.querySelectorAll('[data-confirm-if-changed]').forEach(function (input) {
        if (!input.form) { return; }
        input.form.addEventListener('submit', function (e) {
            if (input.value.trim() !== input.defaultValue.trim() && !window.confirm(input.getAttribute('data-confirm-if-changed'))) {
                e.preventDefault();
            }
        });
    });

    // Confirmação num botão específico de um formulário com vários botões
    document.querySelectorAll('button[data-confirm-click]').forEach(function (b) {
        b.addEventListener('click', function (e) {
            if (!window.confirm(b.getAttribute('data-confirm-click'))) {
                e.preventDefault();
            }
        });
    });

    // Confirmação antes de ações irreversíveis
    document.querySelectorAll('form[data-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            if (!window.confirm(form.getAttribute('data-confirm'))) {
                e.preventDefault();
            }
        });
    });

    // Campo de data na expiração
    document.querySelectorAll('select[data-expiry]').forEach(function (sel) {
        var wrap = sel.form && sel.form.querySelector('[data-expiry-date]');
        if (!wrap) { return; }
        var sync = function () {
            var show = sel.value === 'data';
            wrap.hidden = !show;
            var input = wrap.querySelector('input');
            if (input) { input.required = show; }
        };
        sel.addEventListener('change', sync);
        sync();
    });

    // Copiar para a área de transferência
    document.querySelectorAll('[data-copy]').forEach(function (b) {
        b.addEventListener('click', function () {
            var target = document.querySelector(b.getAttribute('data-copy'));
            if (!target) { return; }
            var text = target.value || target.textContent;
            var done = function () {
                var old = b.innerHTML;
                b.textContent = 'Copiado';
                setTimeout(function () { b.innerHTML = old; }, 1500);
            };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(done);
            } else {
                target.select();
                document.execCommand('copy');
                done();
            }
        });
    });

    // Listas que enviam o formulário ao mudar (substitui onchange="…", proibido pela Content-Security-Policy)
    document.querySelectorAll('[data-envia-ao-mudar]').forEach(function (el) {
        el.addEventListener('change', function () { if (el.form) { el.form.submit(); } });
    });

    // Código QR da verificação em dois passos (assets/vendor/qrcode.js, só carregado na página da conta)
    document.querySelectorAll('[data-qr]').forEach(function (el) {
        if (typeof window.qrcode !== 'function') { return; }
        try {
            var q = window.qrcode(0, 'M');
            q.addData(el.getAttribute('data-qr'));
            q.make();
            el.innerHTML = q.createSvgTag({ cellSize: 5, margin: 4, scalable: true });
        } catch (e) { /* fica a chave em texto, por baixo */ }
    });
})();
