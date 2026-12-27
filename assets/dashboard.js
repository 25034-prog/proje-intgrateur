/* SupNum — animations du bandeau Bienvenue (salutation, horloge, reflets) */
(function () {
    var h = new Date().getHours();
    var g = h < 12 ? 'Bonjour' : (h < 18 ? 'Bon après-midi' : 'Bonsoir');
    var el = document.getElementById('heroGreet'); if (el) el.textContent = g;
    function tick() {
        var d = new Date();
        var a = document.getElementById('heroDate'), b = document.getElementById('heroTime');
        if (a) a.textContent = d.toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
        if (b) b.textContent = d.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    }
    tick(); setInterval(tick, 1000);
    document.querySelectorAll('.quick-card').forEach(function (c) {
        c.addEventListener('mousemove', function (e) {
            var r = c.getBoundingClientRect();
            c.style.setProperty('--mx', (e.clientX - r.left) + 'px');
            c.style.setProperty('--my', (e.clientY - r.top) + 'px');
        });
    });
    var hero = document.getElementById('hero');
    if (hero) hero.addEventListener('mousemove', function (e) {
        var r = hero.getBoundingClientRect();
        var x = (e.clientX - r.left) / r.width - .5, y = (e.clientY - r.top) / r.height - .5;
        hero.querySelectorAll('.hero-blob').forEach(function (b, i) { var k = i ? -30 : 40; b.style.translate = (x * k) + 'px ' + (y * k) + 'px'; });
    });
})();
