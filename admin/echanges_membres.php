<?php
session_start();
require_once '../config/database.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
require_once '../config/echange_membres.php';
em_installer($db);
$message = ''; $error = '';

// --- L'administrateur place lui-même un étudiant libre (sans groupe) dans un groupe ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ajouter_libre') {
    $eid = intval($_POST['etudiant_id'] ?? 0); $gid = intval($_POST['equipe_id'] ?? 0);
    $st = $db->prepare("SELECT niveau, utilisateur_id FROM etudiants WHERE id = ?"); $st->execute([$eid]); $et = $st->fetch();
    $st = $db->prepare("SELECT COUNT(*) FROM membres_equipe me JOIN equipes ea ON ea.id = me.equipe_id AND ea.archivee = 0 WHERE me.etudiant_id = ?"); $st->execute([$eid]); $deja = $st->fetchColumn();
    $st = $db->prepare("SELECT id, nom FROM equipes WHERE id = ?"); $st->execute([$gid]); $eq = $st->fetch();
    $st = $db->prepare("SELECT COUNT(*) FROM membres_equipe WHERE equipe_id = ?"); $st->execute([$gid]); $nb = (int)$st->fetchColumn();
    $st = $db->prepare("SELECT COUNT(*) FROM membres_equipe me JOIN etudiants x ON x.id = me.etudiant_id WHERE me.equipe_id = ? AND x.niveau = ?"); $st->execute([$gid, $et['niveau'] ?? '']); $meme_niv = $st->fetchColumn();
    if (!$et || !$eq) $error = "Étudiant ou groupe introuvable.";
    elseif ($deja) $error = "Cet étudiant est déjà dans un groupe.";
    elseif ($nb >= 8) $error = "Le groupe " . $eq['nom'] . " est plein (8 membres).";
    elseif ($nb > 0 && !$meme_niv) $error = "Le groupe n'est pas du même semestre que l'étudiant.";
    else {
        $db->prepare("INSERT INTO membres_equipe (equipe_id, etudiant_id, date_ajout) VALUES (?, ?, NOW())")->execute([$gid, $eid]);
        em_maj_chef($db, $gid);
        $db->prepare("UPDATE demandes_integration_equipe SET statut = 'refusee', date_reponse = NOW() WHERE destinataire_id = ? AND statut = 'en_attente'")->execute([$eid]);
        em_notifier($db, $et['utilisateur_id'], 'Ajouté à un groupe', "L'administrateur vous a ajouté au groupe " . $eq['nom'] . ".");
        em_notifier($db, em_user_chef($db, $gid), 'Nouveau membre dans votre groupe', "L'administrateur a ajouté " . em_nom_etudiant($db, $eid) . " à votre groupe (" . ($nb + 1) . " membres).");
        $message = "✅ " . em_nom_etudiant($db, $eid) . " ajouté au groupe " . $eq['nom'] . ".";
    }
}

if (isset($_GET['approuver']) || isset($_GET['rejeter'])) {
    $did = intval($_GET['approuver'] ?? $_GET['rejeter']);
    $q = $db->prepare("SELECT * FROM demandes_echange_membres WHERE id = ? AND statut = 'attente_admin'");
    $q->execute([$did]);
    $d = $q->fetch();
    if (!$d) {
        $error = "Demande introuvable ou déjà traitée.";
    } elseif (isset($_GET['approuver'])) {
        [$ok, $raison] = em_executer($db, $d);
        if ($ok) {
            $db->prepare("UPDATE demandes_echange_membres SET statut = 'approuvee', date_decision_admin = NOW() WHERE id = ?")->execute([$did]);
            em_notifier_fin($db, $d, "approuvé par l'administrateur");
            $message = "✅ Échange approuvé et effectué.";
        } else $error = $raison;
    } else {
        $db->prepare("UPDATE demandes_echange_membres SET statut = 'rejetee', date_decision_admin = NOW() WHERE id = ?")->execute([$did]);
        $txt = "L'administrateur a refusé l'échange de " . em_nom_etudiant($db, $d['etudiant_demandeur_id']) . " contre " . em_nom_etudiant($db, $d['etudiant_receveur_id']) . ".";
        em_notifier($db, em_user_chef($db, $d['equipe_demandeur_id']), 'Échange de membres refusé', $txt);
        em_notifier($db, em_user_chef($db, $d['equipe_receveur_id']), 'Échange de membres refusé', $txt);
        $message = "Échange refusé.";
    }
}
$libres = $db->query("SELECT et.id, et.matricule, et.niveau, u.nom, u.prenom FROM etudiants et JOIN utilisateurs u ON u.id = et.utilisateur_id
    WHERE et.niveau <> 'S1' AND et.id NOT IN (SELECT me.etudiant_id FROM membres_equipe me JOIN equipes ea ON ea.id = me.equipe_id AND ea.archivee = 0) ORDER BY et.niveau, u.nom")->fetchAll();
$groupes_dispo = $db->query("SELECT e.id, e.nom, e.statut, (SELECT COUNT(*) FROM membres_equipe WHERE equipe_id = e.id) AS nb,
    (SELECT MIN(x.niveau) FROM membres_equipe me JOIN etudiants x ON x.id = me.etudiant_id WHERE me.equipe_id = e.id) AS niveau FROM equipes e WHERE e.archivee = 0 ORDER BY e.nom")->fetchAll();
$attente = $db->query("SELECT * FROM demandes_echange_membres WHERE statut = 'attente_admin' ORDER BY id")->fetchAll();
$histo = $db->query("SELECT * FROM demandes_echange_membres WHERE statut IN ('approuvee','rejetee','acceptee','refusee','annulee') ORDER BY id DESC LIMIT 30")->fetchAll();
$fmt = fn($d) => $d ? date('d/m/Y H:i', strtotime($d)) : '';
$ligne = function ($d) use ($db) {
    return htmlspecialchars(em_nom_equipe($db, $d['equipe_demandeur_id'])) . ' : <strong>' . htmlspecialchars(em_nom_etudiant($db, $d['etudiant_demandeur_id'])) . '</strong> &#8644; '
         . htmlspecialchars(em_nom_equipe($db, $d['equipe_receveur_id'])) . ' : <strong>' . htmlspecialchars(em_nom_etudiant($db, $d['etudiant_receveur_id'])) . '</strong>';
};
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Échanges de membres — Administration</title>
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
    <?php require_once __DIR__ . '/../config/admin_menu.php'; admin_menu('echanges_membres.php', []); ?>
</div>

<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Échanges de membres</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
        <div class="page-title">Échanges de membres entre groupes</div>
        <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
        <div class="av-aide"><i class="fas fa-info-circle"></i> Avant la date de clôture, les deux groupes s'échangent des étudiants entre eux (accord des deux chefs) sans votre intervention. <strong>Après la clôture</strong>, l'échange accepté par les deux chefs arrive ici pour approbation.</div>

        <div class="card">
            <div class="card-header"><span class="card-title">Étudiants sans groupe (<?= count($libres) ?>)</span></div>
            <p style="font-size:13px;color:var(--text-muted);margin-bottom:10px;">Un étudiant libre ne peut plus entrer dans un groupe soumis après la clôture : c'est vous qui le placez dans le groupe de votre choix (8 membres maximum, même semestre).</p>
            <?php if (!$libres): ?><p style="color:var(--text-muted);">Aucun étudiant libre.</p><?php else: ?>
            <div class="table-wrap"><table>
                <thead><tr><th>Étudiant</th><th>Matricule</th><th>Semestre</th><th>Ajouter au groupe</th></tr></thead><tbody>
                <?php foreach ($libres as $l): ?>
                <tr><td><?= htmlspecialchars($l['prenom'] . ' ' . $l['nom']) ?></td><td><?= htmlspecialchars($l['matricule']) ?></td><td><?= htmlspecialchars($l['niveau']) ?></td>
                    <td><form method="POST" class="modif-form">
                        <input type="hidden" name="action" value="ajouter_libre"><input type="hidden" name="etudiant_id" value="<?= (int)$l['id'] ?>">
                        <select name="equipe_id" required style="padding:6px 10px;border:1.5px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);">
                            <option value="">Choisir un groupe…</option>
                            <?php foreach ($groupes_dispo as $g): if ($g['nb'] >= 8 || ($g['nb'] > 0 && $g['niveau'] !== $l['niveau'])) continue; ?>
                                <option value="<?= (int)$g['id'] ?>"><?= htmlspecialchars($g['nom']) ?> — <?= (int)$g['nb'] ?>/8 · <?= htmlspecialchars($g['statut']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button class="btn btn-green btn-sm" type="submit"><i class="fas fa-user-plus"></i> Ajouter</button>
                    </form></td></tr>
                <?php endforeach; ?></tbody></table></div>
            <?php endif; ?>
        </div>

        <div class="card">
            <div class="card-header"><span class="card-title">À valider (<?= count($attente) ?>)</span></div>
            <?php if (!$attente): ?><p style="color:var(--text-muted);">Aucune demande en attente.</p><?php else: ?>
            <div class="table-wrap"><table>
                <thead><tr><th>Date</th><th>Échange</th><th>Actions</th></tr></thead><tbody>
                <?php foreach ($attente as $d): ?>
                <tr><td><?= $fmt($d['date_demande']) ?></td><td><?= $ligne($d) ?></td>
                    <td><a href="?approuver=<?= (int)$d['id'] ?>" class="btn btn-green btn-sm"><i class="fas fa-check"></i> Approuver</a>
                        <a href="?rejeter=<?= (int)$d['id'] ?>" class="btn btn-danger btn-sm"><i class="fas fa-times"></i> Refuser</a></td></tr>
                <?php endforeach; ?></tbody></table></div>
            <?php endif; ?>
        </div>

        <div class="card">
            <div class="card-header"><span class="card-title">Historique</span></div>
            <?php if (!$histo): ?><p style="color:var(--text-muted);">Aucun échange pour le moment.</p><?php else: ?>
            <div class="table-wrap"><table>
                <thead><tr><th>Date</th><th>Échange</th><th>Résultat</th></tr></thead><tbody>
                <?php foreach ($histo as $d): [$lib, $cls] = em_statut_label($d['statut']); ?>
                <tr><td><?= $fmt($d['date_decision_admin'] ?: ($d['date_reponse'] ?: $d['date_demande'])) ?></td><td><?= $ligne($d) ?></td><td><span class="badge <?= $cls ?>"><?= $lib ?></span></td></tr>
                <?php endforeach; ?></tbody></table></div>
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
