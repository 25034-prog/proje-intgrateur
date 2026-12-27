<?php
session_start();
require_once '../config/database.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
require_once '../config/devlab.php';
dl_installer($db);
dp_notifier($db);
$message = '';
$error = '';
$saisie = [];   // grille refusée par la vérification : on garde ce qui a été écrit

$notifier = function ($user_id, $titre, $texte) use ($db) {
    $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu) VALUES (?, 'projet', ?, ?, 0)")->execute([$user_id, $titre, $texte]);
};

// ---------- Étape 2 : Analyse et sélection (grille + décision motivée) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'evaluer') {
    $pid = (int)($_POST['projet_id'] ?? 0);
    $st = $db->prepare("SELECT * FROM projets_partenariat WHERE id = ?");
    $st->execute([$pid]);
    $proj = $st->fetch();
    [$grille, $err_grille] = sel_lire_post($_POST);
    if (!$proj) {
        $error = "Projet introuvable.";
    } elseif ($err_grille !== '') {
        $error = $err_grille;
        $saisie[$pid] = $grille;
    } elseif ($grille['decision'] === 'refuse' && $proj['statut'] === 'approuve') {
        $error = "Ce projet est déjà publié aux étudiants : il ne peut plus être refusé.";
    } else {
        $statut = $proj['statut'];
        if ($grille['decision'] === 'refuse') $statut = 'rejete';
        elseif ($statut === 'rejete') $statut = 'en_attente';   // réexaminé puis retenu : il revient « à publier »
        $db->prepare("UPDATE projets_partenariat SET faisabilite = ?, maturite = ?, dispo_donnees = ?, nb_requis = ?, niveaux_cibles = ?, duree_semestres = ?, periode = ?, decision = ?, decision_motif = ?,
                      date_evaluation = NOW(), evalue_par = ?, statut = ? WHERE id = ?")
           ->execute([$grille['faisabilite'], $grille['maturite'], $grille['dispo_donnees'], $grille['nb_requis'], $grille['niveaux_cibles'], $grille['duree_semestres'], $grille['periode'],
                      $grille['decision'], $grille['decision_motif'], (int)$_SESSION['user_id'], $statut, $pid]);
        if ($grille['decision'] === 'retenu') {
            $notifier($proj['utilisateur_id'], 'Projet retenu',
                'Votre projet « ' . $proj['titre'] . ' » a été retenu (' . sel_equipe($grille) . ' · ' . sel_resume($grille) . '). Motif : ' . $grille['decision_motif']);
            $message = "✅ Avis enregistré : projet retenu. Étape suivante : invitez les étudiants.";
        } else {
            $notifier($proj['utilisateur_id'], 'Projet non retenu',
                'Votre projet « ' . $proj['titre'] . ' » n\'a pas été retenu. Motif : ' . $grille['decision_motif']);
            $message = "Avis enregistré : projet refusé. L'organisation a été prévenue avec le motif.";
        }
        $_POST['projet_id'] = $pid;   // garder le projet ouvert à l'affichage
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'supprimer') {
    cp_supprimer_projet($db, (int)($_POST['projet_id'] ?? 0));
    unset($_POST['projet_id']);
    $message = "Projet supprimé.";
}

// Les invitations, les réponses et les équipes sont gérées dans equipe_projet.php
// ---------- Données ----------
$tous = $db->query("
    SELECT p.*, u.nom AS u_nom, u.prenom AS u_prenom
    FROM projets_partenariat p JOIN utilisateurs u ON u.id = p.utilisateur_id
    ORDER BY p.date_proposition DESC")->fetchAll();
$en_attente = array_filter($tous, fn($p) => $p['statut'] === 'en_attente');
$publies    = array_filter($tous, fn($p) => $p['statut'] === 'approuve');
$rejetes    = array_filter($tous, fn($p) => $p['statut'] === 'rejete');

$reponses = [];   // projet => [invités, acceptées, refusées]
foreach ($db->query("SELECT d.projet_id, COUNT(*) AS invites, SUM(i.interet <=> 'interesse') AS oui, SUM(i.interet <=> 'pas_interesse') AS non
                     FROM destinataires_partenariat d JOIN etudiants e ON e.id = d.etudiant_id LEFT JOIN interets_partenariat i ON i.projet_id = d.projet_id AND i.etudiant_id = d.etudiant_id
                     GROUP BY d.projet_id") as $x) $reponses[$x['projet_id']] = [(int)$x['invites'], (int)$x['oui'], (int)$x['non']];
$details = array_column(dl_projets($db), null, 'id');
$bouton_supprimer = fn(array $p) => '<form method="POST" style="display:inline;" onsubmit="return confirm(\'Supprimer définitivement ce projet, ses réponses, ses équipes, ses documents et son journal ?\')"><input type="hidden" name="action" value="supprimer"><input type="hidden" name="projet_id" value="' . (int)$p['id'] . '"><button type="submit" class="btn btn-danger btn-sm"><i class="fas fa-trash"></i> Supprimer</button></form>';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Projets partenariat — Administration</title>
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
        details.pp-proj > summary { list-style:none; }
        details.pp-proj > summary::-webkit-details-marker { display:none; }
        details.pp-proj > summary::after { content:'Voir le détail'; margin-left:auto; font-size:12px; font-weight:600; color:var(--text-muted); padding-right:26px; background:no-repeat right center / 16px url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%237c3aed' stroke-width='3' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E"); }
        details.pp-proj[open] > summary::after { content:'Masquer'; background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%237c3aed' stroke-width='3' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M18 15l-6-6-6 6'/%3E%3C/svg%3E"); }
        details.pp-proj > summary:hover { background:rgba(124,58,237,.06); border-radius:var(--radius); }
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
    <?php require_once __DIR__ . '/../config/admin_menu.php'; admin_menu('projets_partenariat.php', []); ?>
</div>

<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Projets partenariat</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
        <div class="page-title">Projets partenariat</div>
        <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <!-- À valider -->
        <div class="card">
            <div class="card-header"><span class="card-title">Projets à valider</span><span class="badge badge-warning"><?= count($en_attente) ?></span></div>
            <?php if (empty($en_attente)): ?>
                <p style="color:var(--text-muted);">Aucun projet en attente.</p>
            <?php endif; ?>
            <?php foreach ($en_attente as $p): ?>
            <details class="pp-proj" <?= (int)($_POST['projet_id'] ?? 0) === (int)$p['id'] ? 'open' : '' ?>>
                <summary>
                    <span class="badge badge-partner">Partenariat</span>
                    <?= htmlspecialchars($p['reference']) ?> <small style="font-weight:400;color:var(--text-muted);"><?= htmlspecialchars($p['titre']) ?></small>
                    <span class="badge badge-warning"><?= htmlspecialchars($p['organisation'] ?: trim($p['u_prenom'] . ' ' . $p['u_nom'])) ?></span>
                    <?php if (sel_evalue($p)): ?><span class="badge badge-success">Retenu · maturité <?= (int)$p['maturite'] ?>/3 · <?= htmlspecialchars(implode(' · ', array_filter([sel_equipe($p), sel_resume($p)]))) ?></span>
                    <?php else: ?><span class="badge badge-info">À analyser</span><?php endif; ?>
                </summary>
                <div class="pp-body">
                    <a href="fiche_projet.php?id=<?= (int)$p['id'] ?>" class="btn btn-primary btn-sm" style="margin-bottom:8px;"><i class="fas fa-id-card"></i> Carte du projet</a>
                    <p style="font-size:13px;margin-bottom:6px;"><?= nl2br(htmlspecialchars($p['description'])) ?></p>
                    <?= fd_bloc($p) ?>
                    <?= dp_bloc($p, dp_fichiers($db, (int)$p['id']), true) ?>
                    <p style="font-size:12px;color:var(--text-muted);">Entreprise partenaire : <strong><?= htmlspecialchars($p['organisation'] ?: trim($p['u_prenom'] . ' ' . $p['u_nom'])) ?></strong> · Domaine : <?= htmlspecialchars($p['domaine'] ?: '—') ?> · Proposé le <?= date('d/m/Y', strtotime($p['date_proposition'])) ?></p>
                    <h4 style="margin:14px 0 4px;">Étape 1 — Étude du projet</h4>
                    <?php if (sel_evalue($p)): ?>
                        <?= sel_bloc($p) ?>
                        <details style="margin-bottom:8px;" <?= isset($saisie[(int)$p['id']]) ? 'open' : '' ?>><summary style="cursor:pointer;font-size:13px;font-weight:600;color:var(--blue-main);">Modifier l'avis</summary><?= sel_formulaire(($saisie[(int)$p['id']] ?? []) + $p) ?></details>
                        <h4 style="margin:14px 0 8px;">Étape 2 — Inviter les étudiants</h4>
                        <a href="equipe_projet.php?id=<?= (int)$p['id'] ?>" class="btn btn-green"><i class="fas fa-paper-plane"></i> Choisir et inviter les étudiants</a>
                    <?php else: ?>
                        <?= sel_formulaire(($saisie[(int)$p['id']] ?? []) + $p) ?>
                        <p style="font-size:12px;color:var(--text-muted);"><i class="fas fa-info-circle"></i> Une fois le projet retenu, vous pourrez inviter les étudiants.</p>
                    <?php endif; ?>
                </div>
            </details>
            <?php endforeach; ?>
        </div>

        <!-- Proposés aux étudiants : une ligne par projet, le détail est dans equipe_projet.php et fiche_projet.php -->
        <div class="card">
            <div class="card-header"><span class="card-title">Projets proposés aux étudiants</span><span class="badge badge-success"><?= count($publies) ?></span></div>
            <?php if (empty($publies)): ?><p style="color:var(--text-muted);">Aucun projet proposé aux étudiants.</p><?php else: ?>
            <div class="table-wrap"><table class="tri">
                <thead><tr><th>Projet</th><th>Partenaire</th><th>Invités</th><th>Acceptées</th><th>Refusées</th><th>Sans réponse</th><th>Équipes</th><th>Situation</th><th class="no-tri"></th></tr></thead>
                <tbody>
                <?php foreach ($publies as $p): $d = $details[$p['id']]; [$nb, $oui, $non] = $reponses[$p['id']] ?? [0, 0, 0]; ?>
                    <tr>
                        <td><a href="fiche_projet.php?id=<?= (int)$p['id'] ?>" style="color:var(--text-sec);font-weight:700;"><?= htmlspecialchars($p['reference']) ?></a><br><small style="color:var(--text-muted);"><?= htmlspecialchars($p['titre']) ?></small></td>
                        <td><?= htmlspecialchars($d['organisation_nom']) ?></td>
                        <td><?= $nb ?></td><td><?= $oui ?></td><td><?= $non ?></td><td><?= $nb - $oui - $non ?></td>
                        <td><?= $d['nb_groupes'] ?></td>
                        <td><?= cp_badge_situation($d['situation']) ?></td>
                        <td><div style="display:flex;gap:6px;flex-wrap:wrap;"><a href="equipe_projet.php?id=<?= (int)$p['id'] ?>" class="btn btn-green btn-sm">Invitations et équipe</a> <?= $bouton_supprimer($p) ?></div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        </div>

<?php if (!empty($rejetes)): ?>
        <div class="card">
            <div class="card-header"><span class="card-title">Projets rejetés</span><span class="badge badge-danger"><?= count($rejetes) ?></span></div>
            <?php foreach ($rejetes as $p): ?>
            <details class="pp-proj">
                <summary><?= htmlspecialchars($p['titre']) ?> <span class="badge badge-warning"><?= htmlspecialchars($p['organisation'] ?: trim($p['u_prenom'] . ' ' . $p['u_nom'])) ?></span></summary>
                <div class="pp-body">
                    <?= sel_bloc($p) ?>
                    <details style="margin-bottom:8px;"><summary style="cursor:pointer;font-size:13px;font-weight:600;color:var(--blue-main);">Voir la fiche de demande</summary><?= fd_bloc($p) ?></details>
                    <details style="margin-bottom:8px;"><summary style="cursor:pointer;font-size:13px;font-weight:600;color:var(--blue-main);">Réexaminer le projet</summary><?= sel_formulaire(($saisie[(int)$p['id']] ?? []) + $p) ?></details>
                    <?= $bouton_supprimer($p) ?>
                </div>
            </details>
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
<?= sel_script() ?>
<?= se_script() ?>
</body>
</html>
