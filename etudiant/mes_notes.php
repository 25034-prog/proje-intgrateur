<?php
session_start();
require_once '../config/database.php';
require_once __DIR__ . '/../config/identite_etudiant.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'etudiant') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
require_once '../config/soutenance.php';
sout_installer($db);
$user_id = $_SESSION['user_id'];

// Récupérer l'étudiant et son équipe
$stmt = $db->prepare("SELECT e.id as etudiant_id, e.niveau, eq.id as equipe_id, eq.nom as equipe_nom 
                      FROM etudiants e
                      LEFT JOIN membres_equipe me ON e.id = me.etudiant_id
                         AND me.equipe_id IN (SELECT id FROM equipes WHERE archivee = 0)
                      LEFT JOIN equipes eq ON me.equipe_id = eq.id
                      WHERE e.utilisateur_id = ?
                      ORDER BY me.id DESC LIMIT 1");
$stmt->execute([$user_id]);
$data = $stmt->fetch();
$etudiant_id = $data['etudiant_id'] ?? 0;
$equipe_id = $data['equipe_id'] ?? 0;
$equipe_nom = $data['equipe_nom'] ?? 'Aucune équipe';

// Retiré de la soutenance ?
$exclu_soutenance = false;
if ($equipe_id) {
    $q = $db->prepare("SELECT 1 FROM soutenance_exclusions WHERE equipe_id = ? AND etudiant_id = ?");
    $q->execute([$equipe_id, $etudiant_id]);
    $exclu_soutenance = (bool)$q->fetchColumn();
}

// Récupérer les notes publiées de l'équipe
$notes = [];
if ($equipe_id) {
    $stmt = $db->prepare("
        SELECT n.*, p.titre as projet_titre,
               u.nom as enseignant_nom, u.prenom as enseignant_prenom
        FROM notes_groupes n
        JOIN projets p ON n.projet_id = p.id
        JOIN enseignants e ON n.enseignant_id = e.id
        JOIN utilisateurs u ON e.utilisateur_id = u.id
        WHERE n.equipe_id = ? AND n.statut = 'publie'
        ORDER BY n.date_publication DESC
    ");
    $stmt->execute([$equipe_id]);
    $notes = $stmt->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mes notes — Étudiant</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* ===== STYLES (identiques) ===== */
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
        .badge-publie { background:#10b981; color:white; }
        .note-item { background:var(--bg); border:1px solid var(--border); border-radius:var(--radius-sm); padding:15px; margin-bottom:12px; border-left:4px solid var(--blue-main); }
        @media (max-width:768px) { .sidebar { transform:translateX(-100%); } .sidebar.mobile-open { transform:translateX(0); } .main-content { margin-left:0; } .page-inner { padding:16px; } }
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
        <div style="width:44px;height:44px;border-radius:50%;background:white;display:flex;align-items:center;justify-content:center;font-size:20px;font-weight:700;color:var(--blue-dark);">E</div>
        <div class="sidebar-text">
            <div class="profile-name"><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Étudiant') ?></div>
            <?= ie_ligne($db) ?>
            <div class="profile-role">Étudiant</div>
        </div>
    </div>
    <?php require_once __DIR__ . '/../config/etudiant_menu.php'; etudiant_menu('mes_notes.php'); ?>
</div>

<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Mes notes</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info"><span><?= htmlspecialchars(ie_nom($db)) ?></span></div>
        </div>
    </nav>
    <div class="page-inner">
        <div class="page-title">Mes notes</div>
        <div class="card">
            <div class="card-header">
                <span class="card-title"> Notes de mon équipe : <?= htmlspecialchars($equipe_nom) ?></span>
                <span class="badge badge-info"><?= count($notes) ?> note(s)</span>
            </div>
            <?php if ($exclu_soutenance): ?>
                <p style="padding:14px;border-radius:10px;background:#fee2e2;color:#991b1b;font-weight:600;">Vous avez été retiré de la soutenance de ce groupe : la note du groupe ne vous est pas attribuée.</p>
            <?php elseif (!empty($notes)): ?>
                <?php foreach ($notes as $n): ?>
                <div class="note-item">
                    <strong>Projet : <?= htmlspecialchars($n['projet_titre']) ?></strong>
                    <div style="margin-top:8px;display:flex;gap:30px;flex-wrap:wrap;">
                        <span><strong>Implémentation :</strong> <?= $n['note1'] ?? '—' ?> / 10</span>
                        <span><strong>Présentation :</strong> <?= $n['note2'] ?? '—' ?> / 4</span>
                        <span><strong>Réponses aux questions :</strong> <?= $n['note3'] ?? '—' ?> / 2</span>
                        <span><strong>Rapport :</strong> <?= $n['note4'] ?? '—' ?> / 4</span>
                        <span><strong>Total :</strong> <?= number_format(($n['note1'] ?? 0) + ($n['note2'] ?? 0) + ($n['note3'] ?? 0) + ($n['note4'] ?? 0), 2) ?> / 20</span>
                        <span style="color:var(--text-muted);font-size:13px;">
                            Enseignant : <?= htmlspecialchars($n['enseignant_prenom'] . ' ' . $n['enseignant_nom']) ?>
                        </span>
                    </div>
                    <div style="font-size:12px;color:var(--text-muted);margin-top:6px;">
                        Publié le <?= date('d/m/Y H:i', strtotime($n['date_publication'])) ?>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php else: ?>
                <p style="text-align:center;padding:30px;color:var(--text-muted);">Aucune note publiée pour votre équipe.</p>
            <?php endif; ?>
        </div>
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