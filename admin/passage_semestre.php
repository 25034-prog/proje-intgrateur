<?php
session_start();
require_once '../config/database.php';
if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') { header('Location: ../login.php'); exit; }
$db = getDB();
require_once '../config/niveaux.php';
niveaux_installer($db);
$flash = $_SESSION['ps_flash'] ?? ['', '']; unset($_SESSION['ps_flash']);
[$message, $error] = $flash;
$retour = function (string $ok, string $err = '') { $_SESSION['ps_flash'] = [$ok, $err]; header('Location: passage_semestre.php'); exit; };

// ---------- Étape 1 : clôturer le semestre (archiver les équipes actuelles) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cloturer') {
    $lib = trim($_POST['libelle'] ?? '');
    if ($lib === '') $retour('', "Indiquez le nom du semestre (ex. 2026-2027 — Semestre 1).");
    if (empty($_POST['confirme'])) $retour('', "Cochez la case de confirmation.");
    $st = $db->prepare("UPDATE equipes SET archivee = 1, semestre_archive = ?, date_archivage = NOW() WHERE archivee = 0");
    $st->execute([mb_substr($lib, 0, 40)]);
    $retour("✅ Semestre « $lib » clôturé : " . $st->rowCount() . " équipe(s) archivée(s). Les étudiants peuvent former de nouvelles équipes ; leur historique est conservé.");
}
// ---------- Annuler une clôture (seulement s'il n'y a encore aucune nouvelle équipe) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'restaurer') {
    $actives = (int)$db->query("SELECT COUNT(*) FROM equipes WHERE archivee = 0")->fetchColumn();
    if ($actives > 0) $retour('', "Impossible : $actives nouvelle(s) équipe(s) existent déjà pour le semestre en cours.");
    $st = $db->prepare("UPDATE equipes SET archivee = 0, semestre_archive = NULL, date_archivage = NULL WHERE archivee = 1 AND semestre_archive = ?");
    $st->execute([$_POST['libelle'] ?? '']);
    $retour("Clôture annulée : " . $st->rowCount() . " équipe(s) restaurée(s).");
}
// ---------- Étape 2 : passage au semestre suivant ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'passage') {
    $n = 0;
    foreach ((array)($_POST['passer'] ?? []) as $eid => $cible) {
        if (in_array($cible, niveaux_liste(), true) && niveau_changer($db, (int)$eid, $cible, 'Passage de semestre')) $n++;
    }
    $retour($n ? "✅ $n étudiant(s) passé(s) au semestre suivant." : '', $n ? '' : "Aucun étudiant sélectionné.");
}

// ---------- Données ----------
$nb_actives = (int)$db->query("SELECT COUNT(*) FROM equipes WHERE archivee = 0")->fetchColumn();
$nb_actives_projet = (int)$db->query("SELECT COUNT(*) FROM equipes WHERE archivee = 0 AND projet_id IS NOT NULL")->fetchColumn();
$non_publiees = 0;
try { $non_publiees = (int)$db->query("SELECT COUNT(*) FROM notes_groupes ng JOIN equipes e ON e.id = ng.equipe_id WHERE e.archivee = 0 AND ng.statut <> 'publie'")->fetchColumn(); } catch (Exception $e) {}
$archives = $db->query("SELECT semestre_archive, COUNT(*) n, MAX(date_archivage) d FROM equipes WHERE archivee = 1 GROUP BY semestre_archive ORDER BY d DESC")->fetchAll();
$etudiants = $db->query("SELECT e.id, e.matricule, e.niveau, u.nom, u.prenom FROM etudiants e JOIN utilisateurs u ON u.id = e.utilisateur_id WHERE u.is_active = 1 ORDER BY u.nom, u.prenom")->fetchAll();
$par_niveau = [];
foreach ($etudiants as $et) $par_niveau[$et['niveau'] ?: '—'][] = $et;
uksort($par_niveau, fn($a, $b) => strnatcmp($a, $b));
$derniers = $db->query("SELECT h.*, u.nom, u.prenom, e.matricule FROM etudiants_niveaux h JOIN etudiants e ON e.id = h.etudiant_id JOIN utilisateurs u ON u.id = e.utilisateur_id ORDER BY h.id DESC LIMIT 10")->fetchAll();
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Fin de semestre — Administration</title>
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
    
.av-bar { height:14px; background:var(--bg); border:1px solid var(--border); border-radius:999px; overflow:hidden; }
.av-fill { height:100%; border-radius:999px; background:linear-gradient(90deg,#1a3a8f,#2db34a); transition:width .6s ease; }
.av-head { display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:10px; }
.av-pct { font-size:26px; font-weight:800; color:var(--text); }
.av-meta { font-size:12px; color:var(--text-muted); margin-top:6px; }
.av-form { margin-top:14px; padding-top:14px; border-top:1px dashed var(--border); display:grid; gap:10px; }
.av-form label { font-size:13px; font-weight:600; color:var(--text); }
.av-form select, .av-form textarea, .av-form input[type=number] { width:100%; padding:9px 12px; border:1.5px solid var(--border); border-radius:10px; background:var(--bg); color:var(--text); font-family:inherit; font-size:14px; }
.av-form input[type=range] { width:100%; accent-color:#2db34a; }
.av-row { display:flex; gap:12px; align-items:center; flex-wrap:wrap; }
.av-hist { margin-top:10px; font-size:13px; }
.av-hist summary { cursor:pointer; font-weight:600; color:var(--text); }
.av-hist li { margin:6px 0 0 18px; color:var(--text); }
.av-aide { background:var(--blue-light,#eef2fb); border:1px solid var(--border); border-radius:12px; padding:12px 16px; font-size:13px; margin-bottom:18px; color:var(--text); }
.av-aide ul { margin:6px 0 0 18px; }
.av-low { background:linear-gradient(90deg,#ef4444,#f59e0b); } .av-mid { background:linear-gradient(90deg,#f59e0b,#2db34a); }

.ps-step{border:1px solid var(--border);border-left:5px solid var(--blue-main);border-radius:var(--radius);padding:18px 20px;margin-bottom:18px;background:var(--surface)}
.ps-step h3{font-size:17px;margin-bottom:8px}
.ps-num{display:inline-flex;width:28px;height:28px;border-radius:50%;background:var(--blue-main);color:#fff;align-items:center;justify-content:center;font-weight:800;margin-right:8px}
.ps-niv{border:1px solid var(--border);border-radius:10px;margin:10px 0;overflow:hidden}
.ps-niv summary{cursor:pointer;padding:10px 14px;background:var(--bg);font-weight:700;display:flex;gap:10px;align-items:center}
.ps-list{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:6px;padding:10px 14px}
.ps-list label{display:flex;gap:8px;align-items:center;font-size:13px;padding:4px 6px;border-radius:6px}
.ps-list label:hover{background:var(--blue-light)}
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
            <div class="profile-name"><?= $h($_SESSION['user_nom'] ?? 'Admin') ?></div>
            <div class="profile-role">Administrateur</div>
        </div>
    </div>
    <?php require_once __DIR__ . '/../config/admin_menu.php'; admin_menu('passage_semestre.php', []); ?>
</div>
<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Fin de semestre</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info"><span><?= $h($_SESSION['user_nom'] ?? 'Admin') ?></span></div>
        </div>
    </nav>
    <div class="page-inner">
        <div class="page-title">Fin de semestre et passage des étudiants</div>
        <?php if ($message): ?><div class="alert alert-success"><?= $h($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= $h($error) ?></div><?php endif; ?>
        <p style="font-size:13px;color:var(--text-muted);margin-bottom:16px;">Un étudiant garde <b>le même compte</b> (même e-mail, même matricule) de S1 à S10. À chaque fin de semestre : <b>1)</b> on archive les équipes, <b>2)</b> on fait passer les étudiants au niveau suivant. Rien n'est supprimé : tout reste visible dans « Historique étudiants » et « Mon parcours ».</p>

        <div class="ps-step">
            <h3><span class="ps-num">1</span>Clôturer le semestre (archiver les équipes)</h3>
            <p style="font-size:13px;margin-bottom:10px;"><b><?= $nb_actives ?></b> équipe(s) en cours, dont <b><?= $nb_actives_projet ?></b> avec un projet.
                Après la clôture, elles passent dans l'historique (notes, rapports, fiches de suivi conservés) et les étudiants peuvent former une <b>nouvelle équipe</b>.</p>
            <?php if ($non_publiees): ?><div class="alert alert-error" style="margin-bottom:10px;">⚠ <?= $non_publiees ?> note(s) de groupe ne sont pas encore publiées. Publiez les notes et faites l'<b>export vers Lauréat</b> (Notes → Exporter) <b>avant</b> de clôturer : l'export ne concerne que le semestre en cours.</div><?php endif; ?>
            <form method="POST" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
                <input type="hidden" name="action" value="cloturer">
                <label style="font-size:13px;font-weight:600;">Nom du semestre</label>
                <input type="text" name="libelle" value="<?= $h(semestre_courant_libelle()) ?>" required maxlength="40" style="padding:8px 12px;border:1.5px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);min-width:260px;">
                <label style="font-size:13px;display:flex;gap:6px;align-items:center;"><input type="checkbox" name="confirme" value="1" required> Les notes sont publiées et exportées vers Lauréat</label>
                <button class="btn btn-primary" type="submit" <?= $nb_actives ? '' : 'disabled' ?> onclick="return confirm('Archiver les <?= $nb_actives ?> équipe(s) du semestre ?')"><i class="fas fa-archive"></i> Clôturer le semestre</button>
            </form>
            <?php if ($archives): ?>
            <details style="margin-top:12px;font-size:13px;"><summary style="cursor:pointer;font-weight:600;">Semestres déjà clôturés (<?= count($archives) ?>)</summary>
                <ul style="margin:8px 0 0 18px;">
                <?php foreach ($archives as $i => $a): ?>
                    <li><?= $h($a['semestre_archive'] ?: '—') ?> : <?= (int)$a['n'] ?> équipe(s), le <?= date('d/m/Y', strtotime($a['d'])) ?>
                    <?php if ($i === 0 && !$nb_actives): ?>
                        <form method="POST" style="display:inline;"><input type="hidden" name="action" value="restaurer"><input type="hidden" name="libelle" value="<?= $h($a['semestre_archive']) ?>">
                        <button class="btn btn-sm" style="background:var(--bg);border:1px solid var(--border);" onclick="return confirm('Annuler cette clôture ?')">Annuler la clôture</button></form>
                    <?php endif; ?></li>
                <?php endforeach; ?>
                </ul>
            </details>
            <?php endif; ?>
        </div>

        <div class="ps-step" style="border-left-color:var(--green-main);">
            <h3><span class="ps-num" style="background:var(--green-main);">2</span>Passer les étudiants au semestre suivant</h3>
            <p style="font-size:13px;margin-bottom:6px;">Cochés par défaut : tous les étudiants de S1 à S5 et de S7 à S9. <b>Décochez les redoublants.</b>
                Les étudiants de <b>S6</b> (fin de licence) ne sont pas cochés : cochez ceux admis en master (S7). <b>S10</b> = fin du master.</p>
            <p style="font-size:12px;color:var(--text-muted);margin-bottom:10px;">Autre possibilité : réimporter le fichier Excel du nouveau semestre (Utilisateurs → Importer) : pour un e-mail déjà connu, seul le niveau est mis à jour.</p>
            <form method="POST">
                <input type="hidden" name="action" value="passage">
                <?php foreach ($par_niveau as $niv => $liste): $suiv = niveau_suivant((string)$niv); $defaut = $suiv && !in_array($niv, ['S6'], true); ?>
                <details class="ps-niv" <?= count($par_niveau) <= 3 ? 'open' : '' ?>>
                    <summary><?= $h(niveau_libelle((string)$niv)) ?> <span class="badge badge-info"><?= count($liste) ?> étudiant(s)</span>
                        <?php if ($suiv): ?>→ <?= $h(niveau_libelle($suiv)) ?>
                            <span style="margin-left:auto;font-weight:400;font-size:12px;"><a href="#" onclick="psTout(this,true);return false;">tout cocher</a> · <a href="#" onclick="psTout(this,false);return false;">tout décocher</a></span>
                        <?php else: ?><span class="badge badge-success" style="margin-left:auto;">Fin de cursus</span><?php endif; ?>
                    </summary>
                    <?php if ($suiv): ?>
                    <div class="ps-list">
                        <?php foreach ($liste as $et): ?>
                            <label><input type="checkbox" name="passer[<?= (int)$et['id'] ?>]" value="<?= $h($suiv) ?>" <?= $defaut ? 'checked' : '' ?>>
                                <?= $h($et['prenom'] . ' ' . $et['nom']) ?> <small style="color:var(--text-muted);"><?= $h($et['matricule']) ?></small></label>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </details>
                <?php endforeach; ?>
                <?php if (!$etudiants): ?><p style="color:var(--text-muted);">Aucun étudiant.</p><?php endif; ?>
                <button class="btn btn-green" type="submit" style="margin-top:8px;" onclick="return confirm('Faire passer les étudiants cochés au semestre suivant ?')"><i class="fas fa-level-up-alt"></i> Valider le passage</button>
            </form>
            <?php if ($derniers): ?>
            <details style="margin-top:12px;font-size:13px;"><summary style="cursor:pointer;font-weight:600;">Derniers changements de niveau</summary>
                <ul style="margin:8px 0 0 18px;"><?php foreach ($derniers as $d): ?><li><?= $h($d['prenom'] . ' ' . $d['nom']) ?> (<?= $h($d['matricule']) ?>) : <?= $h($d['ancien_niveau']) ?> → <b><?= $h($d['nouveau_niveau']) ?></b> (<?= $h($d['source']) ?>, <?= date('d/m/Y', strtotime($d['date_changement'])) ?>)</li><?php endforeach; ?></ul>
            </details>
            <?php endif; ?>
        </div>
    </div>
</div>
<script>
function psTout(a, on) { a.closest('details').querySelectorAll('input[type=checkbox]').forEach(function (c) { c.checked = on; }); }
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
