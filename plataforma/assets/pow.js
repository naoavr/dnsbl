/* DNSBL v2.11 — prova de trabalho dos pedidos de remoção (página pública)
 * O browser procura um número «n» tal que SHA-256(desafio + ":" + n) comece por N bits a zero.
 * Para uma pessoa demora alguns segundos, sem dar por isso; para quem envia centenas de pedidos
 * automáticos, cada um custa o mesmo trabalho. Sem serviços de terceiros. */
(function () {
    'use strict';

    // SHA-256 compacto (texto ASCII), devolve os 32 bytes num Uint8Array
    var K = new Uint32Array([
        0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
        0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
        0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
        0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
        0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
        0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
        0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
        0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2
    ]);
    var W = new Uint32Array(64);
    var out = new Uint8Array(32);

    function sha256(str) {
        var len = str.length, nBlocks = ((len + 9 + 63) >> 6), total = nBlocks * 64;
        var buf = new Uint8Array(total), i;
        for (i = 0; i < len; i++) { buf[i] = str.charCodeAt(i) & 0xff; }
        buf[len] = 0x80;
        var bits = len * 8;
        buf[total - 4] = (bits >>> 24) & 0xff; buf[total - 3] = (bits >>> 16) & 0xff;
        buf[total - 2] = (bits >>> 8) & 0xff;  buf[total - 1] = bits & 0xff;
        var h0 = 0x6a09e667, h1 = 0xbb67ae85, h2 = 0x3c6ef372, h3 = 0xa54ff53a,
            h4 = 0x510e527f, h5 = 0x9b05688c, h6 = 0x1f83d9ab, h7 = 0x5be0cd19;
        for (var b = 0; b < total; b += 64) {
            for (i = 0; i < 16; i++) {
                var j = b + i * 4;
                W[i] = (buf[j] << 24) | (buf[j + 1] << 16) | (buf[j + 2] << 8) | buf[j + 3];
            }
            for (i = 16; i < 64; i++) {
                var x = W[i - 15], y = W[i - 2];
                var s0 = ((x >>> 7) | (x << 25)) ^ ((x >>> 18) | (x << 14)) ^ (x >>> 3);
                var s1 = ((y >>> 17) | (y << 15)) ^ ((y >>> 19) | (y << 13)) ^ (y >>> 10);
                W[i] = (W[i - 16] + s0 + W[i - 7] + s1) | 0;
            }
            var a = h0, bb = h1, c = h2, d = h3, e = h4, f = h5, g = h6, h = h7;
            for (i = 0; i < 64; i++) {
                var S1 = ((e >>> 6) | (e << 26)) ^ ((e >>> 11) | (e << 21)) ^ ((e >>> 25) | (e << 7));
                var t1 = (h + S1 + ((e & f) ^ (~e & g)) + K[i] + W[i]) | 0;
                var S0 = ((a >>> 2) | (a << 30)) ^ ((a >>> 13) | (a << 19)) ^ ((a >>> 22) | (a << 10));
                var t2 = (S0 + ((a & bb) ^ (a & c) ^ (bb & c))) | 0;
                h = g; g = f; f = e; e = (d + t1) | 0; d = c; c = bb; bb = a; a = (t1 + t2) | 0;
            }
            h0 = (h0 + a) | 0; h1 = (h1 + bb) | 0; h2 = (h2 + c) | 0; h3 = (h3 + d) | 0;
            h4 = (h4 + e) | 0; h5 = (h5 + f) | 0; h6 = (h6 + g) | 0; h7 = (h7 + h) | 0;
        }
        var hs = [h0, h1, h2, h3, h4, h5, h6, h7];
        for (i = 0; i < 8; i++) {
            out[i * 4] = hs[i] >>> 24; out[i * 4 + 1] = (hs[i] >>> 16) & 0xff;
            out[i * 4 + 2] = (hs[i] >>> 8) & 0xff; out[i * 4 + 3] = hs[i] & 0xff;
        }
        return out;
    }

    function zeros(h, bits) {
        var full = bits >> 3, rest = bits & 7, i;
        for (i = 0; i < full; i++) { if (h[i] !== 0) { return false; } }
        return rest === 0 || (h[full] >> (8 - rest)) === 0;
    }

    function resolver(desafio, bits, progresso, fim) {
        var n = 0, prefixo = desafio + ':';
        (function lote() {
            var limite = n + 20000;
            for (; n < limite; n++) {
                if (zeros(sha256(prefixo + n), bits)) { fim(String(n)); return; }
            }
            progresso(n);
            setTimeout(lote, 0);
        })();
    }

    // Exposto para testes (node)
    if (typeof module !== 'undefined') { module.exports = { sha256: sha256, zeros: zeros, resolver: resolver }; return; }

    // Dentro de um Web Worker (v2.11): o cálculo corre fora da página, sem a prender em telemóveis lentos
    if (typeof document === 'undefined' && typeof self !== 'undefined' && typeof self.postMessage === 'function') {
        self.onmessage = function (ev) {
            var d = ev.data || {};
            resolver(String(d.desafio || ''), parseInt(d.bits, 10) || 20, function () {}, function (n) { self.postMessage({ n: n }); });
        };
        return;
    }
    var scriptUrl = document.currentScript ? document.currentScript.src : 'assets/pow.js';

    document.querySelectorAll('form[data-pow]').forEach(function (form) {
        var desafio = form.getAttribute('data-pow');
        var bits    = parseInt(form.getAttribute('data-pow-bits'), 10) || 20;
        var campo   = form.querySelector('input[name="pow"]');
        var botao   = form.querySelector('button[type="submit"]');
        var estado  = form.querySelector('.pow-estado');
        var texto   = estado ? estado.querySelector('.pow-texto') : null;
        if (!campo || !botao) { return; }
        botao.disabled = true;
        if (estado) { estado.hidden = false; }
        var t0 = Date.now();
        var concluir = function (n) {
            campo.value = n;
            botao.disabled = false;
            if (estado) { estado.classList.add('pow-ok'); }
            if (texto) { texto.textContent = 'Verificação concluída. / Verification complete.'; }
            if (window.console) { console.log('Prova de trabalho: ' + ((Date.now() - t0) / 1000).toFixed(1) + ' s'); }
        };
        var w = null;
        try { w = new Worker(scriptUrl); } catch (e) { w = null; }
        if (w) {
            w.onmessage = function (ev) { concluir(String(ev.data.n)); w.terminate(); };
            w.onerror = function () { w.terminate(); resolver(desafio, bits, function () {}, concluir); };
            w.postMessage({ desafio: desafio, bits: bits });
        } else {
            resolver(desafio, bits, function () {}, concluir);
        }
    });
})();
