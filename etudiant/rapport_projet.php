<?php
session_start();
require_once '../config/database.php';
require_once __DIR__ . '/../config/identite_etudiant.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'etudiant') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
$user_id = $_SESSION['user_id'];
$message = '';
$error = '';

$stmt = $db->prepare("SELECT id, niveau FROM etudiants WHERE utilisateur_id = ?");
$stmt->execute([$user_id]);
$etu = $stmt->fetch();
if (!$etu) {
    header('Location: dashboard.php?error=semestre_manquant');
    exit;
}
$etudiant_id = (int)$etu['id'];
$semestre_etudiant = $etu['niveau'];

// Dossier de stockage (protégé par .htaccess, accès uniquement via cette page)
$dossier = __DIR__ . '/../uploads/rapports_projets/';
if (!is_dir($dossier)) { @mkdir($dossier, 0755, true); }
if (!file_exists($dossier . '.htaccess')) {
    @file_put_contents($dossier . '.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
}
$ext_ok = ['pdf', 'doc', 'docx', 'xls', 'xlsx'];
$taille_max = 10 * 1024 * 1024; // 10 Mo

// ---------- Mon équipe ----------
$stmt = $db->prepare("SELECT e.id, e.nom, e.chef_equipe_id, e.projet_id, p.titre AS projet_titre
                      FROM membres_equipe me
                      JOIN equipes e ON e.id = me.equipe_id AND e.archivee = 0
                      LEFT JOIN projets p ON p.id = e.projet_id
                      WHERE me.etudiant_id = ? ORDER BY me.id DESC LIMIT 1");
$stmt->execute([$etudiant_id]);
$equipe = $stmt->fetch();
$equipe_id = $equipe ? (int)$equipe['id'] : 0;
$est_chef = $equipe && (int)$equipe['chef_equipe_id'] === $etudiant_id;
$a_projet = $equipe && !empty($equipe['projet_id']);

$rapport = null;
$membres = [];
if ($equipe_id) {
    $st = $db->prepare("SELECT * FROM rapports_projet WHERE equipe_id = ?");
    $st->execute([$equipe_id]);
    $rapport = $st->fetch();
    $st = $db->prepare("SELECT e.id, e.matricule, u.nom, u.prenom FROM membres_equipe me JOIN etudiants e ON e.id = me.etudiant_id JOIN utilisateurs u ON u.id = e.utilisateur_id WHERE me.equipe_id = ? ORDER BY e.matricule");
    $st->execute([$equipe_id]);
    $membres = $st->fetchAll();
}

// ---------- Téléchargement du rapport (membres de l'équipe) ----------
if (isset($_GET['telecharger']) && $rapport) {
    $chemin = $dossier . basename($rapport['fichier']);
    if (is_file($chemin)) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', $rapport['nom_original']) . '"');
        header('Content-Length: ' . filesize($chemin));
        readfile($chemin);
        exit;
    }
    $error = "Le fichier est introuvable sur le serveur.";
}

// ---------- Dépôt du rapport (chef uniquement) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'deposer') {
    if (!$est_chef) {
        $error = "Seul le chef du groupe peut déposer le rapport.";
    } elseif (!$a_projet) {
        $error = "Aucun projet n'est encore attribué à votre groupe.";
    } elseif (!isset($_FILES['rapport']) || $_FILES['rapport']['error'] === UPLOAD_ERR_NO_FILE) {
        $error = "Choisissez d'abord un fichier avec le bouton « Importer le rapport ».";
    } elseif ($_FILES['rapport']['error'] !== UPLOAD_ERR_OK) {
        $error = ($_FILES['rapport']['error'] === UPLOAD_ERR_INI_SIZE || $_FILES['rapport']['error'] === UPLOAD_ERR_FORM_SIZE)
            ? "Le fichier est trop volumineux (maximum 10 Mo)." : "Erreur pendant l'envoi du fichier. Réessayez.";
    } else {
        $f = $_FILES['rapport'];
        $nom_original = mb_substr(basename($f['name']), 0, 200);
        $ext = strtolower(pathinfo($nom_original, PATHINFO_EXTENSION));
        if (!in_array($ext, $ext_ok, true)) {
            $error = "Format non accepté. Formats autorisés : PDF, Word (.doc, .docx), Excel (.xls, .xlsx).";
        } elseif ($f['size'] > $taille_max) {
            $error = "Le fichier est trop volumineux (maximum 10 Mo).";
        } else {
            $nouveau = 'rp_' . $equipe_id . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            if (!move_uploaded_file($f['tmp_name'], $dossier . $nouveau)) {
                $error = "Impossible d'enregistrer le fichier sur le serveur.";
            } else {
                $commentaire = trim($_POST['commentaire'] ?? '');
                if ($rapport) {
                    $ancien = $dossier . basename($rapport['fichier']);
                    if (is_file($ancien)) { @unlink($ancien); }
                    $db->prepare("UPDATE rapports_projet SET projet_id = ?, depose_par = ?, fichier = ?, nom_original = ?, taille = ?, commentaire = ?, date_depot = NOW(), lu_admin = 0 WHERE equipe_id = ?")
                       ->execute([$equipe['projet_id'], $etudiant_id, $nouveau, $nom_original, (int)$f['size'], $commentaire, $equipe_id]);
                    $message = "✅ Rapport mis à jour et envoyé à l'administration.";
                } else {
                    $db->prepare("INSERT INTO rapports_projet (equipe_id, projet_id, depose_par, fichier, nom_original, taille, commentaire) VALUES (?, ?, ?, ?, ?, ?, ?)")
                       ->execute([$equipe_id, $equipe['projet_id'], $etudiant_id, $nouveau, $nom_original, (int)$f['size'], $commentaire]);
                    $message = "✅ Rapport soumis : il a été envoyé directement à l'administration.";
                }
                $st = $db->prepare("SELECT * FROM rapports_projet WHERE equipe_id = ?");
                $st->execute([$equipe_id]);
                $rapport = $st->fetch();
            }
        }
    }
}

function rp_taille($o) { return $o >= 1048576 ? round($o / 1048576, 1) . ' Mo' : max(1, round($o / 1024)) . ' Ko'; }
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rapport du projet — Étudiant</title>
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

<!-- SIDEBAR -->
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
            <div class="profile-role">Étudiant <?= $semestre_etudiant ?></div>
        </div>
    </div>
    <?php require_once __DIR__ . '/../config/etudiant_menu.php'; etudiant_menu('rapport_projet.php'); ?>
</div>

<!-- MAIN CONTENT -->
<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Rapport du projet</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars(ie_nom($db)) ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
        <div class="page-title">Rapport du projet</div>
        <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <?php if (!$equipe): ?>
            <div class="alert alert-warning">Vous ne faites partie d'aucun groupe. Le rapport est déposé par le chef du groupe.</div>
        <?php else: ?>

        <div class="card" style="border-left:5px solid var(--blue-main);">
            <div class="card-header"><span class="card-title"><i class="fas fa-users"></i> Mon groupe</span>
                <span class="badge <?= $est_chef ? 'badge-warning' : 'badge-info' ?>"><?= $est_chef ? 'Vous êtes le chef' : 'Membre' ?></span></div>
            <div class="rp-info">
                <div><small>Groupe</small><b><?= htmlspecialchars($equipe['nom']) ?></b></div>
                <div><small>Projet</small><b><?= $a_projet ? htmlspecialchars($equipe['projet_titre']) : 'Pas encore attribué' ?></b></div>
            </div>
            <ul class="rp-members">
                <?php foreach ($membres as $m): ?>
                    <li class="<?= (int)$m['id'] === (int)$equipe['chef_equipe_id'] ? 'chef' : '' ?>"><?= htmlspecialchars($m['prenom'] . ' ' . $m['nom'] . ' (' . $m['matricule'] . ')') ?><?= (int)$m['id'] === (int)$equipe['chef_equipe_id'] ? ' (chef)' : '' ?></li>
                <?php endforeach; ?>
            </ul>
        </div>

        <div class="card">
            <div class="card-header"><span class="card-title"><i class="fas fa-file-alt"></i> Rapport de travail</span>
                <?php if ($rapport): ?><span class="badge badge-success"><i class="fas fa-check"></i> Envoyé à l'administration</span>
                <?php else: ?><span class="badge badge-warning">Pas encore soumis</span><?php endif; ?></div>

            <?php if ($rapport): ?>
            <div class="rp-rapport" style="margin:0 0 16px;">
                <div><i class="fas fa-file"></i> <b><?= htmlspecialchars($rapport['nom_original']) ?></b>
                    <small style="display:block;opacity:.85;"><?= rp_taille((int)$rapport['taille']) ?> · déposé le <?= date('d/m/Y à H:i', strtotime($rapport['date_depot'])) ?></small>
                    <?php if (!empty($rapport['commentaire'])): ?><small style="display:block;margin-top:4px;">Commentaire : <?= htmlspecialchars($rapport['commentaire']) ?></small><?php endif; ?></div>
                <a class="btn btn-primary btn-sm" href="?telecharger=1"><i class="fas fa-download"></i> Télécharger</a>
            </div>
            <?php endif; ?>

            <?php if ($est_chef && $a_projet): ?>
            <form method="POST" enctype="multipart/form-data" id="formRapport">
                <input type="hidden" name="action" value="deposer">
                <input type="file" name="rapport" id="fichierRapport" accept=".pdf,.doc,.docx,.xls,.xlsx" style="display:none;">
                <div class="rp-box">
                    <i class="fas fa-cloud-upload-alt big"></i>
                    <div style="font-weight:700;margin-bottom:4px;"><?= $rapport ? 'Remplacer le rapport' : 'Importez le rapport de votre projet' ?></div>
                    <div style="font-size:13px;color:var(--text-muted);">Formats acceptés : PDF, Word (.doc, .docx) ou Excel (.xls, .xlsx) — 10 Mo maximum</div>
                    <div class="rp-file" id="nomFichier"></div>
                    <div style="margin-top:12px;"><input type="text" name="commentaire" maxlength="500" placeholder="Commentaire (facultatif)" style="padding:8px 12px;border:1.5px solid var(--border);border-radius:var(--radius-sm);background:var(--surface);color:var(--text);min-width:280px;font-family:inherit;"></div>
                    <div class="rp-actions">
                        <button type="button" class="btn btn-primary" onclick="document.getElementById('fichierRapport').click()"><i class="fas fa-file-import"></i> Importer le rapport</button>
                        <button type="submit" class="btn" id="btnSoumettre" disabled style="background:var(--green-main);color:#fff;opacity:.5;"><i class="fas fa-paper-plane"></i> Soumettre à l'administration</button>
                    </div>
                </div>
            </form>
            <?php elseif ($est_chef && !$a_projet): ?>
                <div class="alert alert-warning" style="margin:0;">Le dépôt sera possible dès qu'un projet sera attribué à votre groupe.</div>
            <?php elseif (!$rapport): ?>
                <div class="alert alert-warning" style="margin:0;">Seul le chef du groupe (<?php foreach ($membres as $m) { if ((int)$m['id'] === (int)$equipe['chef_equipe_id']) echo htmlspecialchars($m['prenom'] . ' ' . $m['nom'] . ', ' . $m['matricule']); } ?>) peut importer le rapport.</div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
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

var fr = document.getElementById('fichierRapport');
if (fr) fr.addEventListener('change', function () {
    var ok = fr.files.length > 0;
    document.getElementById('nomFichier').textContent = ok ? '📄 ' + fr.files[0].name : '';
    var b = document.getElementById('btnSoumettre'); b.disabled = !ok; b.style.opacity = ok ? '1' : '.5';
});
</script>
<script src="../assets/responsive.js"></script>
</body>
</html>
