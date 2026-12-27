/* SupNum GPIS — application installable (PWA)
 * Enregistre le service worker et gère le bouton « Installer l'application » (présent sur la page de connexion).
 */
(function () {
    var racine = (document.currentScript && document.currentScript.src) ? document.currentScript.src.replace(/assets\/pwa\.js.*$/, '') : '/';
    if ('serviceWorker' in navigator && (location.protocol === 'https:' || location.hostname === 'localhost' || location.hostname === '127.0.0.1')) {
        window.addEventListener('load', function () { navigator.serviceWorker.register(racine + 'sw.js', { scope: racine }).catch(function () {}); });
    }
    var bouton = document.getElementById('btnInstaller');
    if (!bouton) return;
    var dejaInstallee = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
    if (dejaInstallee) return;
    var ios = /iphone|ipad|ipod/i.test(navigator.userAgent);
    var invite = null;
    window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); invite = e; bouton.style.display = ''; });
    window.addEventListener('appinstalled', function () { bouton.style.display = 'none'; });
    if (ios) bouton.style.display = '';   // iPhone : pas d'invite automatique, on explique la marche à suivre
    bouton.addEventListener('click', function () {
        if (invite) { invite.prompt(); invite.userChoice.finally(function () { invite = null; }); return; }
        var aide = document.getElementById('aideInstaller');
        if (aide) aide.style.display = aide.style.display === 'none' ? '' : 'none';
    });
})();
