<?php
session_start();
require_once '../config/database.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
$message = '';
$error = '';
$dossier = __DIR__ . '/../uploads/rapports_projets/';

// ---------- Téléchargement ----------
if (isset($_GET['telecharger'])) {
    $st = $db->prepare("SELECT * FROM rapports_projet WHERE id = ?");
    $st->execute([(int)$_GET['telecharger']]);
    if ($r = $st->fetch()) {
        $chemin = $dossier . basename($r['fichier']);
        if (is_file($chemin)) {
            $db->prepare("UPDATE rapports_projet SET lu_admin = 1 WHERE id = ?")->execute([$r['id']]);
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . str_replace('"', '', $r['nom_original']) . '"');
            header('Content-Length: ' . filesize($chemin));
            readfile($chemin);
            exit;
        }
        $error = "Le fichier est introuvable sur le serveur.";
    }
}

// ---------- Supprimer un rapport (pour demander un nouveau dépôt) ----------
if (isset($_GET['supprimer'])) {
    $st = $db->prepare("SELECT * FROM rapports_projet WHERE id = ?");
    $st->execute([(int)$_GET['supprimer']]);
    if ($r = $st->fetch()) {
        $chemin = $dossier . basename($r['fichier']);
        if (is_file($chemin)) { @unlink($chemin); }
        $db->prepare("DELETE FROM rapports_projet WHERE id = ?")->execute([$r['id']]);
        $message = "Rapport supprimé : le chef du groupe pourra en déposer un nouveau.";
    }
}

// ---------- Groupes avec projet (ou ayant déjà un rapport) ----------
$groupes = $db->query("
    SELECT eq.id, eq.nom, eq.chef_equipe_id, eq.projet_id, p.titre AS projet_titre,
           r.id AS rid, r.nom_original, r.taille, r.commentaire, r.date_depot, r.lu_admin
    FROM equipes eq
    LEFT JOIN projets p ON p.id = eq.projet_id
    LEFT JOIN rapports_projet r ON r.equipe_id = eq.id
    WHERE eq.archivee = 0 AND (eq.projet_id IS NOT NULL OR r.id IS NOT NULL)
    ORDER BY (r.id IS NULL), r.lu_admin ASC, r.date_depot DESC, eq.nom
")->fetchAll();
$st_m = $db->prepare("SELECT e.id, e.matricule, u.nom, u.prenom FROM membres_equipe me JOIN etudiants e ON e.id = me.etudiant_id JOIN utilisateurs u ON u.id = e.utilisateur_id WHERE me.equipe_id = ? ORDER BY e.matricule");
$nb_recus = 0; $nb_nouveaux = 0;
foreach ($groupes as &$g) {
    $st_m->execute([$g['id']]);
    $g['membres'] = $st_m->fetchAll();
    if ($g['rid']) { $nb_recus++; if (!$g['lu_admin']) $nb_nouveaux++; }
}
unset($g);
$nb_attente = count($groupes) - $nb_recus;

function rp_taille($o) { return $o >= 1048576 ? round($o / 1048576, 1) . ' Mo' : max(1, round($o / 1024)) . ' Ko'; }
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rapports des projets — Administration</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --blue-dark: #0d2461;
            --blue-main: #1a3a8f;
            --blue-light: #eef2fb;
            --green-main: #2db34a;
            --green-dark: #1a7a32;
            --bg: #f0f4fb;
            --surface: #ffffff;
            --border: #c8d4f0;
            --text: #0d2461;
            --text-sec: #1a3a8f;
            --text-muted: #5a74b5;
            --shadow: 0 2px 12px rgba(13,36,97,0.10);
            --shadow-lg: 0 8px 30px rgba(13,36,97,0.15);
            --radius: 14px;
            --radius-sm: 8px;
            --sidebar-w: 270px;
        }
        [data-theme="dark"] { --bg: #0a0f1a; --surface: #111827; --border: #2db34a; --text: #2db34a; --text-sec: #39d353; --text-muted: #1a7a32; }
        *, *::before, *::after { margin:0; padding:0; box-sizing:border-box; }
        body { font-family: 'Inter', sans-serif; background: var(--bg); color: var(--text); transition: background .3s, color .3s; }
        .sidebar { position:fixed; left:0; top:0; width:var(--sidebar-w); height:100vh; background:var(--surface); border-right:2px solid var(--border); display:flex; flex-direction:column; z-index:1000; overflow-y:auto; transition:width .3s; box-shadow:var(--shadow); }
        .sidebar.collapsed { width:72px; }
        .sidebar.collapsed .s-label, .sidebar.collapsed .menu-item span, .sidebar.collapsed .sidebar-text, .sidebar.collapsed .profile-section { display:none; }
        .sidebar.collapsed .menu-item { justify-content:center; padding:13px; }
        .sidebar-header { padding:16px; background:var(--blue-dark); display:flex; flex-direction:column; align-items:center; gap:6px; }
        .sidebar-logo-title { font-size:18px; font-weight:800; color:white; }
        .sidebar-logo-title span { color:var(--green-main); }
        .sidebar-logo-sub { font-size:10px; color:rgba(255,255,255,0.65); text-align:center; }
        .profile-section { padding:14px 16px; background:var(--blue-light); border-bottom:1px solid var(--border); display:flex; align-items:center; gap:10px; }
        .profile-name { font-size:13px; font-weight:700; color:var(--text); }
        .profile-role { font-size:11px; color:var(--text-muted); }
        .s-label { font-size:10px; font-weight:700; text-transform:uppercase; letter-spacing:.08em; color:var(--text-muted); padding:12px 16px 4px; }
        .nav-menu { padding:8px 0; flex:1; }
        .menu-item { display:flex; align-items:center; gap:12px; padding:11px 14px; margin:2px 8px; border-radius:var(--radius-sm); cursor:pointer; color:var(--text-sec); font-size:14px; font-weight:500; transition:all .2s; text-decoration:none; }
        .menu-item:hover { background:var(--blue-light); color:var(--blue-main); transform:translateX(4px); }
        .menu-item.active { background:var(--blue-light); color:var(--blue-main); font-weight:600; border-left:3px solid var(--green-main); padding-left:11px; }
        .menu-item i { width:22px; font-size:17px; text-align:center; }
        .main-content { margin-left:var(--sidebar-w); min-height:100vh; transition:margin-left .3s; }
        .main-content.expanded { margin-left:72px; }
        .navbar { position:sticky; top:0; z-index:999; background:var(--blue-dark); border-bottom:3px solid var(--green-main); padding:0 24px; height:60px; display:flex; align-items:center; justify-content:space-between; }
        .navbar-left { display:flex; align-items:center; gap:14px; }
        .navbar-right { display:flex; align-items:center; gap:10px; }
        .toggle-btn { background:rgba(255,255,255,.12); border:none; cursor:pointer; width:36px; height:36px; border-radius:8px; color:white; font-size:17px; }
        .toggle-btn:hover { background:rgba(255,255,255,.22); }
        .breadcrumb { font-size:13px; font-weight:600; color:rgba(255,255,255,.75); }
        .breadcrumb span { color:var(--green-main); }
        .user-info { display:flex; align-items:center; gap:8px; padding:5px 10px; border-radius:8px; background:rgba(255,255,255,.1); cursor:pointer; }
        .user-info span { font-size:13px; color:white; }
        .page-inner { padding:24px 28px; }
        .page-title { font-size:24px; font-weight:700; color:var(--text); margin-bottom:22px; }
        .card { background:var(--surface); border:1px solid var(--border); border-radius:var(--radius); padding:20px; margin-bottom:18px; }
        .card-header { display:flex; justify-content:space-between; align-items:center; margin-bottom:16px; padding-bottom:12px; border-bottom:2px solid var(--border); }
        .card-title { font-size:18px; font-weight:700; color:var(--text); }
        .table-wrap { overflow-x:auto; }
        table { width:100%; border-collapse:collapse; font-size:14px; }
        thead th { background:var(--blue-main); color:white; padding:11px 14px; text-align:left; font-size:13px; font-weight:600; }
        td { padding:11px 14px; border-bottom:1px solid var(--border); vertical-align:middle; }
        tr:hover td { background:var(--blue-light); }
        .badge { display:inline-flex; align-items:center; padding:3px 10px; border-radius:20px; font-size:11px; font-weight:600; }
        .badge-success { background:#d1fae5; color:#065f46; }
        .badge-warning { background:#fef3c7; color:#92400e; }
        .badge-danger { background:#fee2e2; color:#991b1b; }
        .badge-info { background:#dbeafe; color:#1e40af; }
        .btn { display:inline-flex; align-items:center; gap:5px; padding:6px 14px; border-radius:var(--radius-sm); border:none; cursor:pointer; font-size:12px; font-weight:600; transition:all .2s; text-decoration:none; }
        .btn-green { background:var(--green-main); color:white; }
        .btn-green:hover { background:var(--green-dark); }
        .btn-primary { background:var(--blue-main); color:white; }
        .btn-primary:hover { background:var(--blue-dark); }
        .btn-danger { background:#ef4444; color:white; }
        .btn-danger:hover { background:#dc2626; }
        .btn-sm { padding:4px 10px; font-size:11px; }
        .alert { padding:12px 16px; border-radius:12px; margin-bottom:20px; font-size:13px; }
        .alert-success { background:#d1fae5; color:#065f46; border:1px solid #a7f3d0; }
        .alert-error { background:#fee2e2; color:#991b1b; border:1px solid #fecaca; }
        .tab-container { display:flex; gap:10px; margin-bottom:20px; border-bottom:2px solid var(--border); padding-bottom:10px; flex-wrap:wrap; }
        .tab-btn { padding:8px 20px; border:none; background:var(--bg); border-radius:var(--radius-sm); cursor:pointer; font-size:14px; font-weight:600; color:var(--text-muted); transition:all .2s; }
        .tab-btn:hover { background:var(--blue-light); color:var(--blue-main); }
        .tab-btn.active { background:var(--blue-main); color:white; }
        .tab-content { display:none; }
        .tab-content.active { display:block; }
        .filtre-semestre { display:flex; align-items:center; gap:10px; margin-bottom:15px; flex-wrap:wrap; }
        .filtre-semestre label { font-weight:600; color:var(--text-sec); font-size:14px; }
        .filtre-semestre select { padding:6px 12px; border:1.5px solid var(--border); border-radius:var(--radius-sm); background:var(--bg); color:var(--text); font-size:14px; }
        .projets-voix { font-size:13px; line-height:1.8; }
        .projets-voix .badge { font-size:11px; margin:2px; }
        .matricules-list { font-size:13px; color:var(--text-muted); font-family:monospace; }
        .modif-form { display:flex; flex-wrap:wrap; gap:8px; align-items:center; }
        .modif-form select { padding:6px 10px; border:1.5px solid var(--border); border-radius:var(--radius-sm); background:var(--bg); color:var(--text); font-size:13px; }
        .col-num { text-align:center; width:50px; font-weight:600; color:var(--text-muted); }
        @media (max-width:768px) { .sidebar { transform:translateX(-100%); } .sidebar.mobile-open { transform:translateX(0); } .main-content { margin-left:0; } .page-inner { padding:16px; } .modif-form { flex-direction:column; align-items:stretch; } }
            .jr-list { max-height:340px; overflow:auto; display:grid; grid-template-columns:repeat(auto-fill,minmax(260px,1fr)); gap:8px; border:1px solid var(--border); border-radius:10px; padding:12px; background:var(--bg); }
        .jr-item { display:flex; gap:10px; align-items:center; font-size:13px; cursor:pointer; padding:6px 8px; border-radius:8px; }
        .jr-item:hover { background:var(--blue-light); }
        .jr-row { display:flex; gap:14px; flex-wrap:wrap; align-items:flex-end; margin:14px 0; }
        .jr-row label { display:block; font-size:12px; font-weight:600; margin-bottom:4px; color:var(--text-sec); }
        .jr-row input[type=datetime-local], .jr-row input[type=text] { padding:8px 12px; border:1.5px solid var(--border); border-radius:var(--radius-sm); background:var(--bg); color:var(--text); font-family:inherit; }
        .badge-purple { background:#ede9fe; color:#5b21b6; }

        .rp-box { border:2px dashed var(--border); border-radius:var(--radius); padding:26px; text-align:center; background:var(--bg); }
        .rp-box i.big { font-size:38px; color:var(--blue-main); margin-bottom:10px; display:block; }
        .rp-file { margin-top:10px; font-size:14px; font-weight:600; color:var(--blue-main); min-height:20px; }
        .rp-actions { display:flex; gap:12px; justify-content:center; flex-wrap:wrap; margin-top:14px; }
        .rp-info { display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:14px; margin-bottom:6px; }
        .rp-info div small { display:block; font-size:11px; text-transform:uppercase; letter-spacing:.06em; color:var(--text-muted); font-weight:700; }
        .rp-info div b { font-size:15px; }
        .rp-members { list-style:none; display:flex; flex-wrap:wrap; gap:8px; margin-top:8px; }
        .rp-members li { background:var(--blue-light); border:1px solid var(--border); border-radius:20px; padding:4px 12px; font-size:13px; }
        .rp-members li.chef { background:#fef3c7; border-color:#fde68a; font-weight:700; }
        .rp-search { padding:8px 12px; border:1.5px solid var(--border); border-radius:var(--radius-sm); background:var(--bg); color:var(--text); min-width:240px; font-family:inherit; }
        .rp-bar { display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:16px; }
        .rp-fbtn { padding:7px 16px; border:none; border-radius:var(--radius-sm); background:var(--bg); color:var(--text-muted); font-weight:600; cursor:pointer; font-family:inherit; }
        .rp-fbtn.active { background:var(--blue-main); color:#fff; }
        .rp-group { background:var(--surface); border:1px solid var(--border); border-left:5px solid var(--green-main); border-radius:var(--radius); padding:18px 20px; margin-bottom:14px; box-shadow:var(--shadow); }
        .rp-group.sans { border-left-color:#f59e0b; }
        .rp-group h3 { font-size:17px; display:flex; flex-wrap:wrap; gap:8px; align-items:center; }
        .rp-rapport { margin-top:12px; padding:12px 14px; border-radius:var(--radius-sm); background:#ecfdf5; color:#065f46; display:flex; flex-wrap:wrap; gap:12px; align-items:center; justify-content:space-between; }
        .rp-rapport.vide { background:#fef3c7; color:#92400e; }
    </style>
    <link rel="stylesheet" href="../assets/responsive.css">
    <link rel="stylesheet" href="../assets/theme.css">
<link rel="manifest" href="../manifest.json">
<meta name="theme-color" content="#0d2461">
<link rel="icon" type="image/png" href="../assets/icons/favicon-32.png">
<link rel="apple-touch-icon" href="../assets/icons/apple-touch-icon.png">
<script src="../assets/pwa.js" defer></script>
</head>
<body>
<div class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <div class="sb-brand"><img src="logo.png" alt="Logo SupNum" class="sb-logo">
        <div class="sb-brand-text"><div class="sidebar-logo-title">Sup<span>Num</span> <small class="sb-gpis">GPIS</small></div>
        <div class="sidebar-logo-sub">Institut Supérieur du Numérique</div></div></div>
    </div>
    <div class="profile-section">
        <div style="width:44px;height:44px;border-radius:50%;background:white;display:flex;align-items:center;justify-content:center;font-size:20px;font-weight:700;color:var(--blue-dark);">A</div>
        <div class="sidebar-text">
            <div class="profile-name"><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></div>
            <div class="profile-role">Administrateur</div>
        </div>
    </div>
    <?php require_once __DIR__ . '/../config/admin_menu.php'; admin_menu('rapports_projets.php', []); ?>
</div>

<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Rapports des projets</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
        <div class="page-title">Rapports des projets</div>
        <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <div class="rp-bar">
            <input type="text" id="rpSearch" class="rp-search" placeholder="Rechercher un groupe, un projet, un étudiant..." oninput="rpFiltre()">
            <button type="button" class="rp-fbtn active" data-f="tous">Tous (<?= count($groupes) ?>)</button>
            <button type="button" class="rp-fbtn" data-f="recus">Rapports reçus (<?= $nb_recus ?>)<?= $nb_nouveaux ? ' · ' . $nb_nouveaux . ' nouveau(x)' : '' ?></button>
            <button type="button" class="rp-fbtn" data-f="attente">En attente (<?= $nb_attente ?>)</button>
        </div>

        <?php if (empty($groupes)): ?>
            <div class="card" style="text-align:center;color:var(--text-muted);">Aucun groupe n'a encore de projet attribué.</div>
        <?php endif; ?>

        <?php foreach ($groupes as $g):
            $noms = array_map(fn($m) => $m['prenom'] . ' ' . $m['nom'] . ' ' . $m['matricule'], $g['membres']);
            $search = mb_strtolower($g['nom'] . ' ' . $g['projet_titre'] . ' ' . implode(' ', $noms));
        ?>
        <div class="rp-group <?= $g['rid'] ? '' : 'sans' ?>" data-search="<?= htmlspecialchars($search) ?>" data-recu="<?= $g['rid'] ? '1' : '0' ?>">
            <h3><i class="fas fa-users"></i> <?= htmlspecialchars($g['nom']) ?>
                <?php if ($g['rid'] && !$g['lu_admin']): ?><span class="badge badge-danger">Nouveau</span><?php endif; ?>
                <span class="badge badge-info"><?= count($g['membres']) ?> membres</span></h3>
            <div style="font-size:14px;margin-top:6px;"><b>Projet :</b> <?= htmlspecialchars($g['projet_titre'] ?? '—') ?></div>
            <ul class="rp-members">
                <?php foreach ($g['membres'] as $m): $chef = (int)$m['id'] === (int)$g['chef_equipe_id']; ?>
                    <li class="<?= $chef ? 'chef' : '' ?>"><?= htmlspecialchars($m['prenom'] . ' ' . $m['nom'] . ' (' . $m['matricule'] . ')') ?><?= $chef ? ' (chef)' : '' ?></li>
                <?php endforeach; ?>
            </ul>
            <?php if ($g['rid']): ?>
            <div class="rp-rapport">
                <div><i class="fas fa-file-alt"></i> <b><?= htmlspecialchars($g['nom_original']) ?></b>
                    <small style="display:block;opacity:.85;"><?= rp_taille((int)$g['taille']) ?> · soumis le <?= date('d/m/Y à H:i', strtotime($g['date_depot'])) ?></small>
                    <?php if (!empty($g['commentaire'])): ?><small style="display:block;margin-top:4px;">Commentaire : <?= htmlspecialchars($g['commentaire']) ?></small><?php endif; ?></div>
                <div style="display:flex;gap:8px;">
                    <a class="btn btn-primary btn-sm" href="?telecharger=<?= (int)$g['rid'] ?>"><i class="fas fa-download"></i> Télécharger le rapport</a>
                    <a class="btn btn-danger btn-sm" href="?supprimer=<?= (int)$g['rid'] ?>" onclick="return confirm('Supprimer ce rapport ? Le groupe devra le redéposer.')"><i class="fas fa-trash"></i></a>
                </div>
            </div>
            <?php else: ?>
            <div class="rp-rapport vide"><div><i class="fas fa-hourglass-half"></i> Rapport pas encore soumis par le chef du groupe</div></div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
</div>

<script>
document.getElementById('toggleBtn').addEventListener('click', function() {
    document.getElementById('sidebar').classList.toggle('collapsed');
    document.getElementById('mainContent').classList.toggle('expanded');
});
const themeBtn = document.getElementById('themeBtn');
if (localStorage.getItem('supnum_theme') === 'dark') { document.documentElement.setAttribute('data-theme', 'dark'); themeBtn.innerHTML = '<i class="fas fa-sun"></i>'; }
themeBtn.addEventListener('click', function() {
    const dark = document.documentElement.getAttribute('data-theme') === 'dark';
    if (dark) { document.documentElement.removeAttribute('data-theme'); localStorage.setItem('supnum_theme', 'light'); themeBtn.innerHTML = '<i class="fas fa-moon"></i>'; }
    else { document.documentElement.setAttribute('data-theme', 'dark'); localStorage.setItem('supnum_theme', 'dark'); themeBtn.innerHTML = '<i class="fas fa-sun"></i>'; }
});
function rpFiltre() {
    var q = document.getElementById('rpSearch').value.toLowerCase();
    var mode = document.querySelector('.rp-fbtn.active').dataset.f;
    document.querySelectorAll('.rp-group').forEach(function (g) {
        var okTxt = g.dataset.search.indexOf(q) >= 0;
        var okF = mode === 'tous' || (mode === 'recus' && g.dataset.recu === '1') || (mode === 'attente' && g.dataset.recu === '0');
        g.style.display = (okTxt && okF) ? '' : 'none';
    });
}
document.querySelectorAll('.rp-fbtn').forEach(function (b) {
    b.addEventListener('click', function () {
        document.querySelectorAll('.rp-fbtn').forEach(function (x) { x.classList.remove('active'); });
        b.classList.add('active'); rpFiltre();
    });
});
</script>
<script src="../assets/responsive.js"></script>
</body>
</html>
