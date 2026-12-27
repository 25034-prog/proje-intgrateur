/* SupNum — menu mobile/tablette + tableaux défilables */
(function () {
    var sidebar = document.getElementById('sidebar');
    if (!sidebar) return;
    var BP = 1024;
    var overlay = document.createElement('div');
    overlay.className = 'sb-overlay';
    document.body.appendChild(overlay);

    function petit() { return window.innerWidth <= BP; }
    function ouvrir() { sidebar.classList.add('mobile-open'); overlay.classList.add('show'); document.body.style.overflow = 'hidden'; }
    function fermer() { sidebar.classList.remove('mobile-open'); overlay.classList.remove('show'); document.body.style.overflow = ''; }

    // Le bouton ☰ ouvre/ferme le menu sur tablette et mobile (phase de capture : passe avant l'ancien comportement)
    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('#toggleBtn') : null;
        if (btn && petit()) {
            e.stopPropagation();
            e.preventDefault();
            sidebar.classList.contains('mobile-open') ? fermer() : ouvrir();
        }
    }, true);

    overlay.addEventListener('click', fermer);
    sidebar.addEventListener('click', function (e) {
        var a = e.target.closest ? e.target.closest('a.menu-item') : null;
        if (a && petit()) fermer();
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') fermer(); });
    window.addEventListener('resize', function () { if (!petit()) fermer(); });

    // Tableaux : on les entoure d'un conteneur défilable s'ils n'en ont pas déjà un
    function dejaDefilable(el) {
        for (var p = el.parentElement, i = 0; p && i < 3; p = p.parentElement, i++) {
            var ox = getComputedStyle(p).overflowX;
            if (ox === 'auto' || ox === 'scroll') return true;
        }
        return false;
    }
    document.querySelectorAll('table').forEach(function (t) {
        if (dejaDefilable(t)) return;
        var w = document.createElement('div');
        w.className = 'sb-scroll';
        t.parentNode.insertBefore(w, t);
        w.appendChild(t);
    });
})();

/* SupNum — messages de confirmation éphémères (disparaissent après quelques secondes) */
(function () {
    function ready(f){ if (document.readyState !== 'loading') f(); else document.addEventListener('DOMContentLoaded', f); }
    ready(function () {
        var oks = document.querySelectorAll('.alert-success, .alert.success, .alert-ok');
        if (!oks.length) return;
        oks.forEach(function (el) {
            el.style.transition = 'opacity .6s ease, max-height .6s ease, margin .6s ease, padding .6s ease';
            el.style.overflow = 'hidden'; el.style.maxHeight = el.offsetHeight + 'px';
            setTimeout(function () {
                el.style.opacity = '0'; el.style.maxHeight = '0'; el.style.marginTop = '0'; el.style.marginBottom = '0';
                el.style.paddingTop = '0'; el.style.paddingBottom = '0'; el.style.borderWidth = '0';
                setTimeout(function () { if (el.parentNode) el.parentNode.removeChild(el); }, 700);
            }, 5000);
        });
        // nettoie l'URL des actions déjà exécutées (supprimer, retirer…) : un rafraîchissement ne les rejoue pas
        try {
            var u = new URL(location.href), changed = false;
            ['supprimer','supprimer_groupe','retirer_membre','groupe','rejeter','valider','accepter','refuser','annuler','vider','lire','garder'].forEach(function (k) {
                if (u.searchParams.has(k)) { u.searchParams.delete(k); changed = true; }
            });
            if (changed) history.replaceState(null, '', u.pathname + (u.search || '') + u.hash);
        } catch (e) {}
    });
})();

/* SupNum — boîtes de confirmation aux couleurs de la plateforme (remplacent le "localhost indique") */
(function () {
    var css = '.sc-ov{position:fixed;inset:0;z-index:99999;display:flex;align-items:center;justify-content:center;padding:16px;background:rgba(13,36,97,.55);backdrop-filter:blur(3px);animation:scFade .18s ease}'
    + '.sc-box{width:100%;max-width:420px;background:var(--surface,#fff);color:var(--text,#0d2461);border:1px solid var(--border,#dbe3f5);border-radius:18px;overflow:hidden;box-shadow:0 20px 60px rgba(13,36,97,.35);animation:scPop .22s cubic-bezier(.2,1.3,.4,1)}'
    + '.sc-head{display:flex;align-items:center;gap:12px;padding:16px 20px;color:#fff;background:linear-gradient(135deg,#0d2461,#1a3a8f 60%,#1f8f45);font-weight:700;font-size:16px}'
    + '.sc-ic{width:34px;height:34px;border-radius:10px;background:rgba(255,255,255,.18);display:flex;align-items:center;justify-content:center;font-size:18px}'
    + '.sc-msg{padding:20px 22px 6px;font-size:15px;line-height:1.5}'
    + '.sc-act{display:flex;justify-content:flex-end;gap:10px;padding:16px 20px 20px}'
    + '.sc-btn{border:1px solid transparent;border-radius:10px;padding:9px 18px;font:600 14px inherit;font-family:inherit;cursor:pointer;transition:transform .15s,background .2s}'
    + '.sc-btn:hover{transform:translateY(-1px)}'
    + '.sc-no{background:var(--bg,#eef3fc);color:var(--text,#0d2461);border-color:var(--border,#dbe3f5)}'
    + '.sc-ok{background:#2db34a;color:#fff}.sc-ok:hover{background:#1a7a32}'
    + '.sc-ok.sc-danger{background:#ef4444}.sc-ok.sc-danger:hover{background:#b91c1c}'
    + '@keyframes scFade{from{opacity:0}to{opacity:1}}@keyframes scPop{from{opacity:0;transform:scale(.9) translateY(10px)}to{opacity:1;transform:none}}';
    var st = document.createElement('style'); st.textContent = css; document.head.appendChild(st);

    function supConfirm(msg, onOk) {
        var danger = /supprim|retir|rejet|vider|quitt|irr[ée]versible|effac/i.test(msg);
        var ov = document.createElement('div'); ov.className = 'sc-ov';
        ov.innerHTML = '<div class="sc-box" role="dialog" aria-modal="true"><div class="sc-head"><span class="sc-ic">' + (danger ? '⚠️' : '❓') + '</span>Confirmation</div>'
            + '<div class="sc-msg"></div><div class="sc-act"><button type="button" class="sc-btn sc-no">Annuler</button><button type="button" class="sc-btn sc-ok' + (danger ? ' sc-danger' : '') + '">Confirmer</button></div></div>';
        ov.querySelector('.sc-msg').textContent = msg;
        document.body.appendChild(ov);
        var ok = ov.querySelector('.sc-ok'); ok.focus();
        function close() { document.removeEventListener('keydown', key, true); ov.remove(); }
        function key(e) { if (e.key === 'Escape') { e.preventDefault(); close(); } }
        document.addEventListener('keydown', key, true);
        ov.querySelector('.sc-no').onclick = close;
        ov.addEventListener('click', function (e) { if (e.target === ov) close(); });
        ok.onclick = function () { close(); onOk(); };
    }
    window.supConfirm = supConfirm;

    // lit le message d'un attribut du type  return confirm('...')  sans l'exécuter pour de vrai
    function messageOf(code) {
        var m = null;
        try { new Function('confirm', code)(function (t) { m = t; return false; }); } catch (e) { return null; }
        return m;
    }
    document.addEventListener('click', function (e) {
        var el = e.target.closest ? e.target.closest('[onclick*="confirm("]') : null;
        if (!el) return;
        var msg = messageOf(el.getAttribute('onclick'));
        if (msg === null) return;
        e.preventDefault(); e.stopImmediatePropagation();
        supConfirm(msg, function () { el.removeAttribute('onclick'); el.click(); });
    }, true);
    document.addEventListener('submit', function (e) {
        var f = e.target;
        var code = f.getAttribute && f.getAttribute('onsubmit');
        var msg = null;
        if (code && code.indexOf('confirm(') > -1) msg = messageOf(code);
        else if (f.getAttribute && f.hasAttribute('data-confirm')) msg = f.getAttribute('data-confirm');
        if (msg === null) return;
        e.preventDefault(); e.stopImmediatePropagation();
        var sub = e.submitter;
        supConfirm(msg, function () {
            f.removeAttribute('onsubmit'); f.removeAttribute('data-confirm');
            if (f.requestSubmit) f.requestSubmit(sub || undefined); else f.submit();
        });
    }, true);
})();

/* SupNum — lien « Mon compte » ajouté dans le menu de chaque espace, juste avant « Déconnexion » */
(function () {
    var sidebar = document.getElementById('sidebar') || document.querySelector('.sidebar');
    if (!sidebar) return;
    var sortie = sidebar.querySelector('a[href$="logout.php"]');
    if (!sortie || sidebar.querySelector('a[href$="mon_compte.php"]')) return;
    var a = sortie.cloneNode(true);
    a.setAttribute('href', sortie.getAttribute('href').replace('logout.php', 'mon_compte.php'));
    a.classList.remove('active');
    var ico = a.querySelector('i');
    if (ico) ico.className = 'fas fa-user-cog';
    var txt = a.querySelector('span');
    if (txt) txt.textContent = 'Mon compte'; else a.textContent = 'Mon compte';
    sortie.parentNode.insertBefore(a, sortie);
})();
