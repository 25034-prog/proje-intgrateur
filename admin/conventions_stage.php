<?php
session_start();
require_once '../config/database.php';
require_once '../config/convention_stage.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') { header('Location: ../login.php'); exit; }

$db = getDB();
cs_installer($db);
$message = $_GET['msg'] ?? '';
$error = '';
$statuts = cs_statuts();
$fmt = fn($d) => date('d/m/Y', strtotime($d));

if (isset($_GET['telecharger'])) {
    $c = cs_get($db, (int)$_GET['telecharger']);
    if ($c) cs_telecharger($c);
    http_response_code(404); exit('Introuvable.');
}
function cs_retour(string $msg) { header('Location: conventions_stage.php?msg=' . urlencode($msg)); exit; }

// ---------- Générer ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'generer') {
    $sid = (int)($_POST['stage_id'] ?? 0);
    $deb = trim($_POST['date_debut'] ?? ''); $fin = trim($_POST['date_fin'] ?? '');
    $sujet = trim($_POST['sujet'] ?? '');
    $tn = trim($_POST['tuteur_nom'] ?? ''); $tm = trim($_POST['tuteur_email'] ?? ''); $tt = trim($_POST['tuteur_tel'] ?? '');
    $grat = trim($_POST['gratification'] ?? '') ?: 'Aucune';
    $sign = trim($_POST['signataire_supnum'] ?? '');
    $q = $db->prepare("SELECT sa.id, en.utilisateur_id AS ent_uid FROM stages_admin sa LEFT JOIN entreprises en ON en.id = sa.entreprise_id WHERE sa.id = ? AND sa.statut = 'valide'"); $q->execute([$sid]); $sa = $q->fetch();
    $q = $db->prepare("SELECT 1 FROM conventions_stage WHERE stage_admin_id = ?"); $q->execute([$sid]); $deja = $q->fetchColumn();
    $okd = fn($v) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $v);
    if (!$sa) $error = "Ce stage n'est pas un stage validé.";
    elseif ($deja) $error = "Une convention existe déjà pour ce stage.";
    elseif (empty($sa['ent_uid'])) $error = "Cette entreprise n'a pas de compte sur la plateforme : elle ne pourrait pas signer la convention.";
    elseif (!$okd($deb) || !$okd($fin) || $fin < $deb) $error = "Dates de stage invalides (la fin doit suivre le début).";
    elseif ($tn === '' || $sign === '') $error = "Le nom du tuteur en entreprise et le représentant de SUPNUM sont obligatoires.";
    elseif ($tm !== '' && !filter_var($tm, FILTER_VALIDATE_EMAIL)) $error = "Adresse e-mail du tuteur invalide.";
    else {
        $db->prepare("INSERT INTO conventions_stage (stage_admin_id, date_debut, date_fin, sujet, tuteur_nom, tuteur_email, tuteur_tel, gratification, signataire_supnum) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
           ->execute([$sid, $deb, $fin, $sujet ?: null, $tn, $tm ?: null, $tt ?: null, mb_substr($grat, 0, 150), $sign]);
        $cid = (int)$db->lastInsertId();
        $c = cs_get($db, $cid);
        cs_notifier($db, (int)$c['ent_uid'], 'Convention de stage à signer', "La convention de stage de " . $c['etu_prenom'] . ' ' . $c['etu_nom'] . ' (' . $c['matricule'] . ") attend votre signature (rubrique Conventions stage).", 'conventions_stage.php');
        cs_retour("✅ Convention de stage générée. Signez-la ; l'entreprise est notifiée pour la signer aussi. Elle sera publiée chez l'étudiant dès que vous aurez signé tous les deux.");
    }
}
// ---------- Signer (administrateur) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'signer') {
    $c0 = cs_get($db, (int)($_POST['id'] ?? 0));
    $err = $c0 ? cs_signer_admin($db, $c0, $_POST['nom_signataire'] ?? '') : "Convention introuvable.";
    if ($err === '') { $c1 = cs_get($db, (int)$c0['id']); cs_retour($c1['statut'] === 'publiee' ? "✅ Convention signée et publiée chez l'étudiant." : "✅ Vous avez signé. En attente de la signature de l'entreprise."); }
    $error = $err;
}
// ---------- Archiver ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'archiver') {
    $c = cs_get($db, (int)($_POST['id'] ?? 0));
    if ($c && in_array($c['statut'], ['publiee', 'signee'], true)) {
        $db->prepare("UPDATE conventions_stage SET statut = 'archivee', date_archivage = NOW() WHERE id = ?")->execute([$c['id']]);
        cs_retour("✅ Convention archivée.");
    }
    $error = "Seule une convention publiée peut être archivée.";
}
// ---------- Supprimer (avant publication) ----------
if (isset($_GET['supprimer'])) {
    $c = cs_get($db, (int)$_GET['supprimer']);
    if ($c && $c['statut'] === 'en_attente') {
        $db->prepare("DELETE FROM conventions_stage WHERE id = ?")->execute([$c['id']]);
        cs_supprimer_fichiers($c);
        cs_retour("Convention supprimée.");
    }
    $error = "Impossible : la convention est déjà publiée.";
}

// ---------- Données ----------
$sans = $db->query("SELECT sa.id, sa.type_stage, sa.date_debut, sa.date_fin, sa.description, sa.enseignant_id,
        u.nom, u.prenom, e.matricule, en.nom_entreprise, en.responsable, en.email AS ent_email, en.telephone AS ent_tel,
        uens.nom AS ens_nom, uens.prenom AS ens_prenom, en.utilisateur_id AS ent_uid
    FROM stages_admin sa JOIN etudiants e ON e.id = sa.etudiant_id JOIN utilisateurs u ON u.id = e.utilisateur_id
    LEFT JOIN entreprises en ON en.id = sa.entreprise_id
    LEFT JOIN enseignants ens ON ens.id = sa.enseignant_id LEFT JOIN utilisateurs uens ON uens.id = ens.utilisateur_id
    WHERE sa.statut = 'valide' AND sa.id NOT IN (SELECT stage_admin_id FROM conventions_stage) ORDER BY u.nom, u.prenom")->fetchAll();
$conventions = [];
foreach ($db->query("SELECT id FROM conventions_stage ORDER BY id DESC")->fetchAll(PDO::FETCH_COLUMN) as $__id) $conventions[] = cs_get($db, (int)$__id);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Conventions de stage — Administration</title>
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

.cv-card { border:1.5px solid var(--border); border-left:5px solid #1a3a8f; border-radius:12px; padding:16px 18px; margin-top:14px; background:var(--surface); color:var(--text); }
.cv-head { display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:6px; }
.cv-steps { display:flex; gap:6px; margin:12px 0; flex-wrap:wrap; }
.cv-step { flex:1; min-width:90px; text-align:center; padding:7px 4px; border-radius:8px; font-size:12px; font-weight:700; background:var(--bg); border:1px solid var(--border); color:var(--text-muted); }
.cv-step.ok { background:#d1fae5; color:#065f46; border-color:#a7f3d0; } .cv-step.now { background:#1a3a8f; color:#fff; border-color:#1a3a8f; }
.cv-actions { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-top:10px; }
.cv-actions form { display:inline-flex; gap:6px; align-items:center; flex-wrap:wrap; }
.cv-actions input[type=file] { font-size:12px; max-width:230px; }
.cv-meta { font-size:12px; color:var(--text-muted); }
.cv-gen summary { cursor:pointer; font-weight:700; color:var(--text); padding:6px 0; }
.cv-form { display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:10px; margin-top:10px; }
.cv-form label { font-size:12px; font-weight:600; color:var(--text); display:flex; flex-direction:column; gap:4px; }
.cv-form input, .cv-form select { padding:8px 10px; border:1.5px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); font-family:inherit; }
.cv-sig { display:grid; grid-template-columns:repeat(auto-fit,minmax(260px,1fr)); gap:14px; margin-top:12px; }
.cv-sig .bx { border:1.5px dashed var(--border); border-radius:12px; padding:12px; background:var(--bg); }
.cv-sig .bx h4 { font-size:14px; margin-bottom:8px; color:var(--text); }
.cv-sig .bx img { max-height:90px; max-width:100%; background:#fff; border:1px solid var(--border); border-radius:8px; padding:6px; display:block; margin-bottom:8px; }
.cv-sig .bx form { display:flex; gap:6px; flex-wrap:wrap; align-items:center; margin-top:6px; }
.cv-sig input[type=file] { font-size:12px; max-width:220px; }
.cv-esign { display:inline-flex; align-items:center; gap:5px; background:#d1fae5; color:#065f46; border:1px solid #a7f3d0; border-radius:999px; padding:2px 10px; font-size:11px; font-weight:700; margin-top:6px; }
.cv-actions input[type=text] { padding:5px 9px; border:1.5px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); font-size:12px; font-family:inherit; min-width:180px; }
.cv-retard { background:#fee2e2; color:#991b1b; border:1px solid #fecaca; border-radius:999px; padding:2px 10px; font-size:12px; font-weight:700; }
.badge-purple { background:#ede9fe; color:#5b21b6; }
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
    <?php require_once __DIR__ . '/../config/admin_menu.php'; admin_menu('conventions_stage.php', []); ?>
</div>

<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Conventions de stage</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
<style>
.cv-card { border:1.5px solid var(--border); border-left:5px solid #1a3a8f; border-radius:12px; padding:16px 18px; margin-top:14px; background:var(--surface); color:var(--text); }
.cv-head { display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:6px; }
.cv-steps { display:flex; gap:6px; margin:12px 0; flex-wrap:wrap; }
.cv-step { flex:1; min-width:90px; text-align:center; padding:7px 4px; border-radius:8px; font-size:12px; font-weight:700; background:var(--bg); border:1px solid var(--border); color:var(--text-muted); }
.cv-step.ok { background:#d1fae5; color:#065f46; border-color:#a7f3d0; } .cv-step.now { background:#1a3a8f; color:#fff; border-color:#1a3a8f; }
.cv-actions { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-top:10px; }
.cv-actions form { display:inline-flex; gap:6px; align-items:center; flex-wrap:wrap; }
.cv-actions input[type=file] { font-size:12px; max-width:230px; }
.cv-actions input[type=text] { padding:5px 9px; border:1.5px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); font-size:12px; font-family:inherit; min-width:180px; }
.cv-meta { font-size:12px; color:var(--text-muted); }
.cv-sg { display:flex; gap:8px; flex-wrap:wrap; margin-top:8px; }
.cv-chip { display:inline-flex; align-items:center; gap:5px; border-radius:999px; padding:3px 11px; font-size:11px; font-weight:700; }
.cv-chip.ok { background:#d1fae5; color:#065f46; border:1px solid #a7f3d0; } .cv-chip.wait { background:#fef3c7; color:#92400e; border:1px solid #fde68a; }
.cv-gen summary { cursor:pointer; font-weight:700; color:var(--text); padding:6px 0; }
.cv-form { display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:10px; margin-top:10px; }
.cv-form label { font-size:12px; font-weight:600; color:var(--text); display:flex; flex-direction:column; gap:4px; }
.cv-form input, .cv-form textarea { padding:8px 10px; border:1.5px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); font-family:inherit; }
.cv-sign { background:var(--blue-light); border:1.5px solid var(--border); border-radius:12px; padding:14px 16px; margin-top:12px; width:100%; }
.cv-sign h4 { font-size:14px; margin-bottom:8px; color:var(--text); }
.cv-sign label.chk { display:flex; gap:8px; align-items:flex-start; font-size:13px; color:var(--text); margin-bottom:8px; }
.cv-sign input[type=text] { padding:8px 12px; border:1.5px solid var(--border); border-radius:8px; background:var(--surface); color:var(--text); font-family:inherit; min-width:240px; }
.cv-aide { background:var(--blue-light); border:1px solid var(--border); border-radius:12px; padding:12px 16px; font-size:13px; margin-bottom:6px; color:var(--text); }
.badge-purple { background:#ede9fe; color:#5b21b6; }
</style>

<?= '' ?>
        <div class="page-title">Conventions de stage</div>
        <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <div class="cv-aide"><strong>Comment ça marche ?</strong> 1) Générez la convention d'un stage validé. 2) Vous la signez (signature et tampon enregistrés dans <a href="conventions.php">Conventions</a>) et l'entreprise la signe aussi depuis son espace. 3) Elle est publiée automatiquement chez l'étudiant, qui l'imprime et la signe.</div>

        <div class="card">
            <div class="card-header"><span class="card-title"><i class="fas fa-file-circle-plus"></i> Stages validés sans convention</span><span class="badge badge-warning"><?= count($sans) ?></span></div>
            <?php if (empty($sans)): ?><p style="color:var(--text-muted);">Aucun stage validé en attente de convention. Les stages sont validés dans la page Stages.</p><?php endif; ?>
            <?php foreach ($sans as $s): ?>
            <details class="cv-card cv-gen">
                <summary><?= htmlspecialchars($s['prenom'] . ' ' . $s['nom']) ?> (<?= htmlspecialchars((string)$s['matricule']) ?>) <span class="cv-meta">— <?= htmlspecialchars($s['nom_entreprise'] ?? 'Entreprise ?') ?> · <?= htmlspecialchars($s['type_stage']) ?></span>
                    <?php if ($s['ent_uid']): ?><span class="badge badge-info">Générer la convention</span><?php else: ?><span class="badge badge-warning">Entreprise sans compte</span><?php endif; ?></summary>
                <?php if (!$s['ent_uid']): ?>
                    <p class="cv-meta" style="margin-top:8px;">Cette entreprise n'a pas de compte sur la plateforme : elle ne peut pas signer la convention.</p>
                <?php else: ?>
                <form method="POST" class="cv-form">
                    <input type="hidden" name="action" value="generer"><input type="hidden" name="stage_id" value="<?= (int)$s['id'] ?>">
                    <label>Début du stage *<input type="date" name="date_debut" required value="<?= htmlspecialchars((string)$s['date_debut']) ?>"></label>
                    <label>Fin du stage *<input type="date" name="date_fin" required value="<?= htmlspecialchars((string)$s['date_fin']) ?>"></label>
                    <label>Tuteur en entreprise *<input type="text" name="tuteur_nom" required value="<?= htmlspecialchars((string)$s['responsable']) ?>"></label>
                    <label>E-mail du tuteur<input type="email" name="tuteur_email" value="<?= htmlspecialchars((string)$s['ent_email']) ?>"></label>
                    <label>Téléphone du tuteur<input type="text" name="tuteur_tel" value="<?= htmlspecialchars((string)$s['ent_tel']) ?>"></label>
                    <label>Gratification<input type="text" name="gratification" value="Aucune" placeholder="Aucune, ou ex. 5 000 MRU par mois"></label>
                    <label>Représentant de SUPNUM *<input type="text" name="signataire_supnum" required value="Le Directeur de SUPNUM"></label>
                    <label style="grid-column:1/-1;">Sujet / missions du stage<textarea name="sujet" rows="3"><?= htmlspecialchars((string)$s['description']) ?></textarea></label>
                    <div><button type="submit" class="btn btn-green"><i class="fas fa-file-contract"></i> Générer</button> <?php if ($s['ens_nom']): ?><span class="cv-meta">Encadrant pédagogique : <?= htmlspecialchars($s['ens_prenom'] . ' ' . $s['ens_nom']) ?></span><?php endif; ?></div>
                </form>
                <?php endif; ?>
            </details>
            <?php endforeach; ?>
        </div>

        <div class="card">
            <div class="card-header"><span class="card-title"><i class="fas fa-file-contract"></i> Conventions de stage</span><span class="badge badge-info"><?= count($conventions) ?></span></div>
            <?php if (empty($conventions)): ?><p style="color:var(--text-muted);">Aucune convention de stage pour le moment.</p><?php endif; ?>
            <?php foreach ($conventions as $c): [$lib, $cls] = $statuts[$c['statut']]; ?>
            <div class="cv-card">
                <div class="cv-head">
                    <div><strong><?= cs_ref((int)$c['id']) ?></strong> — <?= htmlspecialchars($c['etu_prenom'] . ' ' . $c['etu_nom']) ?> (<?= htmlspecialchars($c['matricule']) ?>)<br>
                        <span class="cv-meta"><?= htmlspecialchars((string)$c['nom_entreprise']) ?> · <?= htmlspecialchars($c['type_stage']) ?> · <?= $c['date_debut'] ? $fmt($c['date_debut']) : '?' ?> → <?= $c['date_fin'] ? $fmt($c['date_fin']) : '?' ?> <?= $c['ens_nom'] ? ' · Encadrant : ' . htmlspecialchars(trim($c['ens_prenom'] . ' ' . $c['ens_nom'])) : '' ?></span></div>
                    <span class="badge <?= $cls ?>"><?= $lib ?></span>
                </div>
                <div class="cv-steps"><?php $__o = ['en_attente' => 0, 'publiee' => 1, 'signee' => 2, 'archivee' => 3]; $__i = $__o[$c['statut']];
                    foreach (['Signatures', 'Publiée', 'Signée par l\'étudiant', 'Archivée'] as $__k => $__l): ?><div class="cv-step <?= $__k < $__i ? 'ok' : ($__k === $__i ? 'now' : '') ?>"><?= $__l ?></div><?php endforeach; ?></div>
                <div class="cv-sg">
                    <span class="cv-chip <?= $c['sig_admin_date'] ? 'ok' : 'wait' ?>"><?= $c['sig_admin_date'] ? '✔ Administrateur : ' . htmlspecialchars($c['sig_admin_par']) . ' le ' . date('d/m/Y H:i', strtotime($c['sig_admin_date'])) : '⏳ Administrateur : à signer' ?></span>
                    <span class="cv-chip <?= $c['sig_ent_date'] ? 'ok' : 'wait' ?>"><?= $c['sig_ent_date'] ? '✔ Entreprise : ' . htmlspecialchars($c['sig_ent_par']) . ' le ' . date('d/m/Y H:i', strtotime($c['sig_ent_date'])) : '⏳ Entreprise : à signer' ?></span>
                </div>
                <?php if (!empty($c['sig_etu_date'])): ?><div class="cv-sg"><span class="cv-chip ok">✔ Étudiant (électronique) : <?= htmlspecialchars($c['sig_etu_par']) ?> le <?= date('d/m/Y H:i', strtotime($c['sig_etu_date'])) ?></span></div><?php endif; ?>
                <div class="cv-actions">
                    <a class="btn btn-primary btn-sm" href="convention_stage_doc.php?id=<?= (int)$c['id'] ?>" target="_blank"><i class="fas fa-print"></i> Ouvrir / imprimer</a>
                    <?php if ($c['statut'] === 'en_attente' && !$c['sig_admin_date']): ?>
                        <form method="POST"><input type="hidden" name="action" value="signer"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                            <input type="text" name="nom_signataire" required minlength="3" value="<?php require_once __DIR__ . '/../config/signature_perso.php'; echo htmlspecialchars(sp_nom_get((int)$_SESSION['user_id']) ?: ($_SESSION['user_nom'] ?? '')); ?>" title="Nom du signataire SUPNUM" placeholder="Nom du signataire">
                            <button class="btn btn-green btn-sm" type="submit"><i class="fas fa-signature"></i> Signer</button></form>
                    <?php endif; ?>
                    <?php if ($c['fichier_signe']): ?><a class="btn btn-primary btn-sm" href="?telecharger=<?= (int)$c['id'] ?>"><i class="fas fa-download"></i> Scan signé</a><?php endif; ?>
                    <?php if (in_array($c['statut'], ['publiee', 'signee'], true)): ?>
                        <form method="POST"><input type="hidden" name="action" value="archiver"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><button class="btn btn-green btn-sm" type="submit"><i class="fas fa-box-archive"></i> Archiver</button></form>
                    <?php endif; ?>
                    <?php if ($c['statut'] === 'en_attente'): ?>
                        <a class="btn btn-danger btn-sm" style="margin-left:auto;" href="?supprimer=<?= (int)$c['id'] ?>" onclick="return confirm('Supprimer cette convention de stage ?')"><i class="fas fa-trash"></i></a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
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
