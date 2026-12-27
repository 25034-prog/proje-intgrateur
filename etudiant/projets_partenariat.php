<?php
session_start();
require_once '../config/database.php';
require_once __DIR__ . '/../config/identite_etudiant.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'etudiant') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
require_once '../config/devlab.php';
dl_installer($db);
dp_notifier($db);
$user_id = $_SESSION['user_id'];

$stmt = $db->prepare("SELECT id, niveau FROM etudiants WHERE utilisateur_id = ?");
$stmt->execute([$user_id]);
$etu = $stmt->fetch();
if (!$etu) {
    header('Location: dashboard.php?error=semestre_manquant');
    exit;
}
$etudiant_id = (int)$etu['id'];
$semestre_etudiant = $etu['niveau'];

$message = '';
$error = '';

// ---------- Réponse : intéressé / pas intéressé ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'interet') {
    $pid = (int)($_POST['projet_id'] ?? 0);
    $val = $_POST['valeur'] ?? '';
    if (!in_array($val, ['interesse', 'pas_interesse'], true)) {
        $error = "Réponse invalide.";
    } else {
        $st = $db->prepare("SELECT p.id FROM projets_partenariat p JOIN destinataires_partenariat d ON d.projet_id = p.id AND d.etudiant_id = ? WHERE p.id = ? AND p.statut = 'approuve'");
        $st->execute([$etudiant_id, $pid]);
        if (!$st->fetch()) {
            $error = "Ce projet ne vous est pas proposé.";
        } else {
            $st = $db->prepare("SELECT 1 FROM groupes_partenariat g JOIN groupes_partenariat_membres gm ON gm.groupe_id = g.id WHERE g.projet_id = ? AND gm.etudiant_id = ?");
            $st->execute([$pid, $etudiant_id]);
            if ($st->fetch()) {
                $error = "Vous êtes déjà dans l'équipe de ce projet : votre réponse ne peut plus être modifiée.";
            } else {
                $st = $db->prepare("INSERT INTO interets_partenariat (projet_id, etudiant_id, interet, date_reponse) VALUES (?, ?, ?, NOW())
                                    ON DUPLICATE KEY UPDATE interet = VALUES(interet), date_reponse = NOW()");
                $st->execute([$pid, $etudiant_id, $val]);
                $message = $val === 'interesse' ? "✅ Vous avez accepté l'invitation." : "Vous avez refusé l'invitation.";
            }
        }
    }
}

// ---------- Projets partenaires publiés pour mon semestre ----------
$st = $db->prepare("
    SELECT p.*, u.nom AS u_nom, u.prenom AS u_prenom,
           (SELECT i.interet FROM interets_partenariat i WHERE i.projet_id = p.id AND i.etudiant_id = ?) AS mon_interet
    FROM projets_partenariat p
    JOIN utilisateurs u ON u.id = p.utilisateur_id
    JOIN destinataires_partenariat d ON d.projet_id = p.id AND d.etudiant_id = ?
    WHERE p.statut = 'approuve'
    ORDER BY p.date_approbation DESC, p.id DESC");
$st->execute([$etudiant_id, $etudiant_id]);
$projets = $st->fetchAll();

$q_groupe = $db->prepare("SELECT g.id, g.nom FROM groupes_partenariat g JOIN groupes_partenariat_membres gm ON gm.groupe_id = g.id WHERE g.projet_id = ? AND gm.etudiant_id = ?");
$q_membres = $db->prepare("SELECT us.prenom, us.nom, e.matricule FROM groupes_partenariat_membres gm JOIN etudiants e ON e.id = gm.etudiant_id JOIN utilisateurs us ON us.id = e.utilisateur_id WHERE gm.groupe_id = ? ORDER BY us.nom");
foreach ($projets as &$p) {
    $q_groupe->execute([$p['id'], $etudiant_id]);
    $p['groupe'] = $q_groupe->fetch();
    $p['membres'] = [];
    if ($p['groupe']) {
        $q_membres->execute([$p['groupe']['id']]);
        $p['membres'] = $q_membres->fetchAll();
    }
}
unset($p);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Projets partenaires — Étudiant</title>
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
    </style>
    <?= cp_css() ?>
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
    <?php require_once __DIR__ . '/../config/etudiant_menu.php'; etudiant_menu('projets_partenariat.php'); ?>
</div>

<!-- MAIN CONTENT -->
<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Projets partenaires</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars(ie_nom($db)) ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
        <div class="page-title">Projets partenaires</div>
        <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <div class="card" style="border-left:5px solid #7c3aed;">
            <i class="fas fa-handshake" style="color:#7c3aed;"></i>
            Vous êtes invité à ces projets de nos partenaires. <strong>Acceptez</strong> ou <strong>refusez</strong> chaque invitation :
            l'administration crée ensuite l'équipe avec des étudiants qui ont accepté. Vous pouvez changer d'avis tant que vous n'êtes pas dans l'équipe.
        </div>

        <?php if (empty($projets)): ?>
            <div class="card"><p style="text-align:center;color:var(--text-muted);padding:24px;">Aucun projet partenaire ne vous est proposé pour le moment.</p></div>
        <?php else: ?>
        <div class="pp-grid">
            <?php foreach ($projets as $p): $verrou = !empty($p['groupe']); ?>
            <div class="pp-card" id="p<?= (int)$p['id'] ?>">
                <div class="pp-meta">
                    <span class="badge badge-partner"><i class="fas fa-handshake" style="margin-right:4px;"></i>Partenariat</span>
                    <?php if ($p['domaine']): ?><span class="badge badge-warning"><?= htmlspecialchars($p['domaine']) ?></span><?php endif; ?>
                    <?php if (sel_resume($p)): ?><span class="badge badge-info"><i class="fas fa-calendar-alt" style="margin-right:4px;"></i><?= htmlspecialchars(sel_resume($p)) ?></span><?php endif; ?>
                    <?php if (sel_equipe($p)): ?><span class="badge badge-info"><i class="fas fa-users" style="margin-right:4px;"></i><?= htmlspecialchars(sel_equipe($p)) ?></span><?php endif; ?>
                </div>
                <h3><?= htmlspecialchars($p['titre']) ?></h3>
                <div style="font-size:12px;color:var(--text-muted);"><?= htmlspecialchars($p['reference']) ?><?= $p['date_fin'] ? ' · du ' . cp_date($p['date_debut']) . ' au <b>' . cp_date($p['date_fin']) . '</b>' : '' ?></div>
                <div style="font-size:12px;color:var(--text-muted);">Proposé par <strong><?= htmlspecialchars($p['organisation'] ?: trim($p['u_prenom'] . ' ' . $p['u_nom'])) ?></strong></div>
                <div class="pp-desc"><?= nl2br(htmlspecialchars($p['description'])) ?></div>
                <details style="margin:6px 0;"><summary style="cursor:pointer;font-size:12px;font-weight:600;color:var(--blue-main);">Besoin, données et confidentialité</summary><?= fd_bloc($p) ?></details>
                <?php $fich = dp_fichiers($db, (int)$p['id']); if ($verrou): ?>
                    <?= dp_bloc($p, $fich, dp_disponible($p)) ?>
                    <?php if (dp_disponible($p)) foreach (cp_liens($db, (int)$p['id']) as $l): ?><div style="font-size:13px;"><a class="cp-lien" href="<?= htmlspecialchars($l['url']) ?>" target="_blank" rel="noopener noreferrer"><?= htmlspecialchars($l['titre']) ?></a></div><?php endforeach; ?>
                <?php elseif ($fich): ?>
                    <div style="font-size:12px;color:var(--text-muted);margin:6px 0;"><i class="fas fa-lock"></i> <?= count($fich) ?> fichier(s) de données : réservé(s) à l'équipe qui réalisera ce projet.</div>
                <?php endif; ?>

                <?php if ($verrou): ?>
                    <div class="pp-group">
                        <strong><i class="fas fa-users"></i> Vous êtes dans l'équipe « <?= htmlspecialchars($p['groupe']['nom']) ?> »</strong>
                        <ul><?php foreach ($p['membres'] as $m): ?><li><?= htmlspecialchars($m['prenom'] . ' ' . $m['nom']) ?> (<?= htmlspecialchars($m['matricule']) ?>)</li><?php endforeach; ?></ul>
                        <?php if ($p['contact_nom']): ?><div style="margin-top:6px;">Point focal du partenaire : <b><?= htmlspecialchars($p['contact_nom']) ?></b> — <?= htmlspecialchars(implode(' · ', array_filter([$p['contact_email'], $p['contact_tel'], $p['contact_autre']]))) ?></div><?php endif; ?>
                    </div>
                <?php else: ?>
                    <form method="POST" class="pp-actions">
                        <input type="hidden" name="action" value="interet">
                        <input type="hidden" name="projet_id" value="<?= (int)$p['id'] ?>">
                        <button type="submit" name="valeur" value="interesse" class="pp-btn yes <?= $p['mon_interet'] === 'interesse' ? 'on' : '' ?>"><i class="fas fa-check"></i> <?= $p['mon_interet'] === 'interesse' ? 'Acceptée' : 'Accepter' ?></button>
                        <button type="submit" name="valeur" value="pas_interesse" class="pp-btn no <?= $p['mon_interet'] === 'pas_interesse' ? 'on' : '' ?>"><i class="fas fa-times"></i> <?= $p['mon_interet'] === 'pas_interesse' ? 'Refusée' : 'Refuser' ?></button>
                    </form>
                    <?php if ($p['mon_interet'] === 'interesse'): ?><div style="font-size:12px;color:var(--green-dark);"><i class="fas fa-check-circle"></i> Invitation acceptée. Vous serez prévenu si vous êtes choisi dans l'équipe.</div><?php endif; ?>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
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

</script>
<script src="../assets/responsive.js"></script>
</body>
</html>
