<?php
session_start();
require_once '../config/database.php';
require_once __DIR__ . '/../config/identite_etudiant.php';
if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'etudiant') { header('Location: ../login.php'); exit; }
$db = getDB();
require_once '../config/offres_stage.php';
os_installer($db);
$user_id = (int)$_SESSION['user_id'];
$st = $db->prepare("SELECT id FROM etudiants WHERE utilisateur_id = ?");
$st->execute([$user_id]);
$etudiant_id = (int)$st->fetchColumn();
$message = ''; $error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['accepter', 'refuser'], true)) {
    $error = os_repondre($db, (int)($_POST['offre_id'] ?? 0), $etudiant_id, $_POST['action'] === 'accepter');
    if ($error === '') $message = $_POST['action'] === 'accepter' ? "✅ Offre acceptée. SupNum va valider votre stage." : "Offre refusée.";
}
$offres = $etudiant_id ? os_liste($db, 'o.etudiant_id = ?', [$etudiant_id]) : [];
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Offres des partenaires — Étudiant</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* ===== STYLES (inchangés) ===== */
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
        *,*::before,*::after { margin:0; padding:0; box-sizing:border-box; }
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
        .menu-badge { margin-left:auto; background:var(--green-main); color:white; font-size:10px; border-radius:12px; padding:1px 7px; }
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
        .badge { display:inline-flex; align-items:center; padding:3px 10px; border-radius:20px; font-size:11px; font-weight:600; }
        .badge-success { background:#d1fae5; color:#065f46; }
        .badge-warning { background:#fef3c7; color:#92400e; }
        .badge-danger { background:#fee2e2; color:#991b1b; }
        .badge-info { background:#dbeafe; color:#1e40af; }
        .badge-chef { background:#fbbf24; color:#78350f; }
        .btn { display:inline-flex; align-items:center; gap:5px; padding:6px 14px; border-radius:var(--radius-sm); border:none; cursor:pointer; font-size:12px; font-weight:600; transition:all .2s; text-decoration:none; }
        .btn-green { background:var(--green-main); color:white; }
        .btn-green:hover { background:var(--green-dark); }
        .btn-primary { background:var(--blue-main); color:white; }
        .btn-primary:hover { background:var(--blue-dark); }
        .btn-danger { background:#ef4444; color:white; }
        .btn-danger:hover { background:#dc2626; }
        .btn-sm { padding:4px 10px; font-size:11px; }
        .btn-outline { border:1.5px solid var(--border); background:transparent; color:var(--text); }
        .btn-outline:hover { background:var(--blue-light); }
        .alert { padding:12px 16px; border-radius:12px; margin-bottom:20px; font-size:13px; }
        .alert-success { background:#d1fae5; color:#065f46; border:1px solid #a7f3d0; }
        .alert-error { background:#fee2e2; color:#991b1b; border:1px solid #fecaca; }
        .alert-warning { background:#fef3c7; color:#92400e; border:1px solid #fde68a; }
        .info-semestre { background:var(--blue-light); padding:10px 16px; border-radius:var(--radius-sm); margin-bottom:20px; border-left:4px solid var(--green-main); }
        .info-semestre strong { color:var(--blue-main); }
        .info-equipe { background:var(--bg); padding:10px 16px; border-radius:var(--radius-sm); margin-bottom:20px; border:1px solid var(--border); }
        .drag-container { display:flex; gap:30px; flex-wrap:wrap; }
        .drag-column { flex:1; min-width:280px; background:var(--bg); border-radius:var(--radius-sm); padding:16px; border:2px dashed var(--border); min-height:200px; transition:border-color 0.3s, background 0.3s; }
        .drag-column.drag-over { border-color:var(--green-main); background:var(--blue-light); }
        .drag-column-title { font-weight:600; margin-bottom:12px; display:flex; justify-content:space-between; align-items:center; color:var(--text-sec); }
        .drag-item { background:var(--surface); border:1px solid var(--border); border-radius:8px; padding:10px 14px; margin-bottom:8px; cursor:grab; transition:all 0.2s; display:flex; justify-content:space-between; align-items:center; box-shadow:0 1px 4px rgba(0,0,0,0.05); }
        .drag-item:hover { border-color:var(--green-main); box-shadow:var(--shadow); }
        .drag-item:active { cursor:grabbing; }
        .drag-item.dragging { opacity:0.5; }
        .drag-item .priorite-badge { background:var(--blue-main); color:white; border-radius:50%; width:28px; height:28px; display:flex; align-items:center; justify-content:center; font-size:13px; font-weight:700; flex-shrink:0; margin-right:10px; }
        .drag-item .item-infos { flex:1; }
        .drag-item .item-infos .titre { font-weight:600; font-size:14px; }
        .drag-item .item-infos .detail { font-size:12px; color:var(--text-muted); }
        .drag-item .item-infos .description { font-size:12px; color:var(--text-sec); margin-top:3px; padding:4px 8px; background:var(--bg); border-radius:4px; display:inline-block; }
        .drag-item .btn-remove { background:none; border:none; color:var(--text-muted); cursor:pointer; font-size:16px; padding:4px; transition:color 0.2s; }
        .drag-item .btn-remove:hover { color:#ef4444; }
        .empty-message { color:var(--text-muted); text-align:center; padding:30px 10px; font-style:italic; }
        .btn-soumettre { margin-top:20px; padding:12px 30px; font-size:16px; }
        .btn-soumettre:disabled { opacity:0.5; cursor:not-allowed; }
        .projet-numero { display:inline-block; background:var(--blue-light); color:var(--blue-main); border-radius:50%; width:24px; height:24px; text-align:center; line-height:24px; font-size:12px; font-weight:700; margin-right:8px; }
        .voix-box { background:var(--bg); border-radius:var(--radius-sm); padding:12px 16px; margin-bottom:16px; border:1px solid var(--border); }
        .voix-box .badge { margin-right:4px; }
        .invitation-card { background:var(--bg); border:1px solid var(--border); border-radius:var(--radius-sm); padding:15px; margin-bottom:12px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; }
        .invitation-card:hover { border-color:var(--green-main); }
        .changer-projet-card { background:var(--blue-light); border-left:4px solid var(--green-main); }
        .bandeau-cloture { color:white; padding:12px 20px; border-radius:var(--radius-sm); margin-bottom:20px; display:flex; align-items:center; gap:12px; flex-wrap:wrap; }
        .bandeau-cloture i { font-size:20px; }
        .bandeau-cloture strong { font-weight:700; }
        @media (max-width:768px) { .sidebar { transform:translateX(-100%); } .sidebar.mobile-open { transform:translateX(0); } .main-content { margin-left:0; } .page-inner { padding:16px; } .drag-container { flex-direction:column; } }
    
        .badge-partner { background:#ede9fe; color:#5b21b6; }
        .pp-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(340px,1fr)); gap:18px; }
        .pp-card { background:var(--surface); border:1px solid var(--border); border-left:5px solid #7c3aed; border-radius:var(--radius); padding:20px; display:flex; flex-direction:column; gap:10px; box-shadow:var(--shadow); }
        .pp-card h3 { font-size:16px; line-height:1.35; }
        .pp-meta { display:flex; flex-wrap:wrap; gap:6px; align-items:center; }
        .pp-desc { font-size:13px; color:var(--text-sec); line-height:1.55; }
        .pp-actions { display:flex; gap:10px; margin-top:auto; padding-top:6px; }
        .pp-btn { flex:1; padding:10px; border-radius:var(--radius-sm); border:2px solid var(--border); background:var(--bg); color:var(--text-sec); font-weight:700; font-size:13px; cursor:pointer; transition:all .2s; font-family:inherit; }
        .pp-btn:hover { transform:translateY(-2px); box-shadow:var(--shadow); }
        .pp-btn.yes.on { background:var(--green-main); border-color:var(--green-main); color:#fff; }
        .pp-btn.no.on { background:#ef4444; border-color:#ef4444; color:#fff; }
        .pp-group { background:#ede9fe; color:#4c1d95; border-radius:var(--radius-sm); padding:10px 12px; font-size:13px; }
        .pp-group ul { margin:6px 0 0 18px; }
        details.pp-proj { background:var(--surface); border:1px solid var(--border); border-left:5px solid #7c3aed; border-radius:var(--radius); margin-bottom:14px; }
        details.pp-proj > summary { cursor:pointer; padding:14px 18px; font-weight:700; display:flex; flex-wrap:wrap; gap:8px; align-items:center; }
        .pp-body { padding:0 18px 18px; }
        .pp-inline { display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin:12px 0; }
        .pp-inline input[type=text] { padding:8px 12px; border:1.5px solid var(--border); border-radius:var(--radius-sm); background:var(--bg); color:var(--text); min-width:220px; font-family:inherit; }
    .badge-purple { background:#ede9fe; color:#5b21b6; }
.btn-green { background:var(--green-main); color:white; } .btn-primary { background:var(--blue-main); color:white; } .btn-danger { background:#ef4444; color:white; }
.btn-sm { padding:4px 10px; font-size:11px; }
</style>
<style>.table-wrap{overflow-x:auto} table{width:100%;border-collapse:collapse;font-size:14px} thead th{background:var(--blue-main);color:#fff;padding:10px 12px;text-align:left;font-size:13px} td{padding:10px 12px;border-bottom:1px solid var(--border)}</style>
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
        <div style="width:44px;height:44px;border-radius:50%;background:white;display:flex;align-items:center;justify-content:center;font-size:20px;font-weight:700;color:var(--blue-dark);">E</div>
        <div class="sidebar-text">
            <div class="profile-name"><?= $h($_SESSION['user_nom'] ?? 'Étudiant') ?></div>
            <?= ie_ligne($db) ?>
            <div class="profile-role">Étudiant</div>
        </div>
    </div>
    <?php require_once __DIR__ . '/../config/etudiant_menu.php'; etudiant_menu('offres_partenaires.php'); ?>
</div>

<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Offres des partenaires</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info"><span><?= $h(ie_nom($db)) ?></span></div>
        </div>
    </nav>
    <div class="page-inner">
        <div class="page-title">Offres de stage des partenaires</div>
        <?php if ($message): ?><div class="alert alert-success"><?= $h($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= $h($error) ?></div><?php endif; ?>
        <p style="font-size:13px;color:var(--text-muted);margin-bottom:14px;">Après un projet partenaire, l'organisation partenaire peut vous proposer un stage. Si vous acceptez, SupNum valide le stage : il apparaît ensuite dans votre page « Stages » (encadrant, convention, rapport).</p>
        <?php if (!$offres): ?><div class="card" style="text-align:center;color:var(--text-muted);padding:30px;">Aucune offre de stage pour le moment.</div><?php endif; ?>
        <?php foreach ($offres as $o): ?>
        <div class="card">
            <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:center;">
                <div><strong style="font-size:16px;"><?= $h($o['organisation'] ?: ($o['part_prenom'] . ' ' . $o['part_nom'])) ?></strong>
                    <div style="font-size:12px;color:var(--text-muted);">Suite du projet « <?= $h($o['titre']) ?> » · proposée le <?= date('d/m/Y', strtotime($o['date_offre'])) ?></div></div>
                <?= os_badge($o['statut']) ?>
            </div>
            <div style="margin:10px 0;font-size:14px;"><b>Sujet :</b> <?= nl2br($h($o['sujet'])) ?></div>
            <div style="font-size:13px;"><b>Période prévue :</b> <?= $o['date_debut'] ? date('d/m/Y', strtotime($o['date_debut'])) : 'à définir' ?> → <?= $o['date_fin'] ? date('d/m/Y', strtotime($o['date_fin'])) : 'à définir' ?></div>
            <?php if ($o['motif']): ?><div style="font-size:13px;color:#b91c1c;margin-top:6px;"><?= $h($o['motif']) ?></div><?php endif; ?>
            <?php if ($o['statut'] === 'proposee'): ?>
            <div style="display:flex;gap:8px;margin-top:12px;">
                <form method="POST"><input type="hidden" name="offre_id" value="<?= (int)$o['id'] ?>"><button name="action" value="accepter" class="btn btn-green" onclick="return confirm('Accepter ce stage ?')"><i class="fas fa-check"></i> Accepter</button></form>
                <form method="POST"><input type="hidden" name="offre_id" value="<?= (int)$o['id'] ?>"><button name="action" value="refuser" class="btn btn-danger" onclick="return confirm('Refuser cette offre ?')"><i class="fas fa-times"></i> Refuser</button></form>
            </div>
            <?php elseif ($o['statut'] === 'validee'): ?>
                <a href="stages.php" class="btn btn-primary btn-sm" style="margin-top:10px;"><i class="fas fa-briefcase"></i> Voir mon stage</a>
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
</script>
<script src="../assets/responsive.js"></script>
</body>
</html>
