<?php
session_start();
require_once '../config/database.php';
if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'enseignant') { header('Location: ../login.php'); exit; }
$db = getDB();
require_once __DIR__ . '/../config/jury.php';
require_once __DIR__ . '/../config/soutenance.php';
require_once __DIR__ . '/../config/co_encadrants.php';
sout_installer($db);
$est_jury = est_jury($db, (int)$_SESSION['user_id']);
$user_id = (int)$_SESSION['user_id'];
$message = $_GET['msg'] ?? '';
$error = '';
$st = $db->prepare("SELECT id FROM enseignants WHERE utilisateur_id = ?");
$st->execute([$user_id]);
$enseignant_id = (int)($st->fetchColumn() ?: 0);
if (!$enseignant_id) { die("Profil enseignant incomplet."); }
$fmt = fn($d) => date('d/m/Y H:i', strtotime($d));
$motifs = ['Malade', 'Ne fait plus partie du groupe', 'Pas encore prêt', 'Absent / indisponible', 'Autre'];
function dec_admins(PDO $db, string $titre, string $msg, string $lien = 'jury.php') {
    foreach ($db->query("SELECT id FROM utilisateurs WHERE role = 'administrateur'")->fetchAll(PDO::FETCH_COLUMN) as $aid)
        $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu, lien) VALUES (?, 'soutenance', ?, ?, 0, ?)")->execute([$aid, $titre, $msg, $lien]);
}

// ---------- Actions (uniquement sur les groupes dont je suis l'encadrant) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $eq = (int)($_POST['equipe_id'] ?? 0);
    $q = $db->prepare("SELECT eq.nom, p.titre FROM equipes eq JOIN projets p ON p.id = eq.projet_id WHERE eq.id = ? AND " . ce_condition($db, $enseignant_id));
    $q->execute([$eq]);
    $g = $q->fetch();
    $msg = "❌ Ce groupe ne fait pas partie de vos projets.";
    if ($g && $action === 'pret_soutenance') {
        $db->prepare("INSERT IGNORE INTO soutenance_pret (equipe_id, enseignant_id) VALUES (?, ?)")->execute([$eq, $enseignant_id]);
        $nb = (int)$db->query("SELECT COUNT(*) FROM membres_equipe WHERE equipe_id = $eq AND etudiant_id NOT IN (SELECT etudiant_id FROM soutenance_exclusions WHERE equipe_id = $eq)")->fetchColumn();
        dec_admins($db, 'Groupe prêt à soutenir', 'Le groupe « ' . $g['nom'] . ' » (projet : ' . $g['titre'] . ') est prêt à soutenir avec ' . $nb . ' membre(s). L\'enseignant demande l\'autorisation de le faire soutenir.');
        $msg = "✅ Le groupe « " . $g['nom'] . " » est déclaré prêt à soutenir : l'administrateur peut maintenant l'inscrire à la soutenance.";
    } elseif ($g && $action === 'annuler_pret') {
        $db->prepare("DELETE FROM soutenance_pret WHERE equipe_id = ?")->execute([$eq]);   // déclaré par moi ou par un autre encadrant du projet
        $db->prepare("DELETE FROM jury_groupes WHERE equipe_id = ?")->execute([$eq]);
        $db->prepare("DELETE FROM soutenance_creneaux WHERE equipe_id = ?")->execute([$eq]);
        $msg = "Le groupe « " . $g['nom'] . " » n'est plus déclaré prêt à soutenir.";
    } elseif ($g && in_array($action, ['retirer_membre', 'reintegrer_membre'], true)) {
        $et = (int)($_POST['etudiant_id'] ?? 0);
        $m = $db->prepare("SELECT et.utilisateur_id, et.matricule, u.nom, u.prenom FROM membres_equipe me JOIN etudiants et ON et.id = me.etudiant_id JOIN utilisateurs u ON u.id = et.utilisateur_id WHERE me.equipe_id = ? AND et.id = ?");
        $m->execute([$eq, $et]);
        $info = $m->fetch();
        if (!$info) { $msg = "❌ Cet étudiant n'est pas membre du groupe."; }
        elseif ($action === 'retirer_membre') {
            $restants = (int)$db->query("SELECT COUNT(*) FROM membres_equipe WHERE equipe_id = $eq AND etudiant_id <> $et AND etudiant_id NOT IN (SELECT etudiant_id FROM soutenance_exclusions WHERE equipe_id = $eq)")->fetchColumn();
            if ($restants < 1) { $msg = "❌ Impossible : il doit rester au moins un membre dans la soutenance. Annulez plutôt la déclaration du groupe."; }
            else {
                $motif = trim($_POST['motif'] ?? ''); $motif = in_array($motif, $motifs, true) ? $motif : 'Autre';
                $prec = trim($_POST['precision'] ?? ''); if ($prec !== '') $motif .= ' — ' . mb_substr($prec, 0, 150);
                $db->prepare("INSERT INTO soutenance_exclusions (equipe_id, etudiant_id, exclu_par, motif) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE motif = VALUES(motif), exclu_par = VALUES(exclu_par)")->execute([$eq, $et, $user_id, $motif]);
                $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu) VALUES (?, 'soutenance', ?, ?, 0)")
                   ->execute([$info['utilisateur_id'], 'Retiré de la soutenance', "Votre encadrant vous a retiré de la soutenance du groupe « " . $g['nom'] . " » (" . $motif . ")."]);
                dec_admins($db, 'Soutenance : groupe incomplet', "L'étudiant " . $info['matricule'] . " (" . $info['prenom'] . ' ' . $info['nom'] . ") est retiré de la soutenance du groupe « " . $g['nom'] . " » : " . $motif . ".");
                $msg = "✅ " . $info['prenom'] . ' ' . $info['nom'] . ' (' . $info['matricule'] . ") est retiré de la soutenance du groupe « " . $g['nom'] . " ». Il ne figurera pas dans la liste des étudiants qui soutiennent.";
            }
        } else {
            $db->prepare("DELETE FROM soutenance_exclusions WHERE equipe_id = ? AND etudiant_id = ?")->execute([$eq, $et]);
            $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu) VALUES (?, 'soutenance', ?, ?, 0)")
               ->execute([$info['utilisateur_id'], 'Rétabli dans la soutenance', "Vous êtes de nouveau inscrit à la soutenance du groupe « " . $g['nom'] . " »."]);
            dec_admins($db, 'Soutenance : membre rétabli', "L'étudiant " . $info['matricule'] . " (" . $info['prenom'] . ' ' . $info['nom'] . ") est rétabli dans la soutenance du groupe « " . $g['nom'] . " ».");
            $msg = "✅ " . $info['prenom'] . ' ' . $info['nom'] . ' (' . $info['matricule'] . ") est rétabli dans la soutenance.";
        }
    }
    header('Location: declaration.php?msg=' . urlencode($msg)); exit;
}

// ---------- Mes groupes ----------
$q = $db->prepare("SELECT eq.id, eq.nom, p.titre, (SELECT date_declaration FROM soutenance_pret WHERE equipe_id = eq.id) AS pret_le
    FROM equipes eq JOIN projets p ON p.id = eq.projet_id WHERE " . ce_condition($db, $enseignant_id) . " AND eq.archivee = 0 ORDER BY eq.nom");
$q->execute();
$groupes = $q->fetchAll();
foreach ($groupes as &$g) {
    $m = $db->prepare("SELECT et.id, et.matricule, u.nom, u.prenom, x.motif, x.date_exclusion, (x.id IS NOT NULL) AS exclu
        FROM membres_equipe me JOIN etudiants et ON et.id = me.etudiant_id JOIN utilisateurs u ON u.id = et.utilisateur_id
        LEFT JOIN soutenance_exclusions x ON x.equipe_id = me.equipe_id AND x.etudiant_id = et.id
        WHERE me.equipe_id = ? ORDER BY u.nom, u.prenom");
    $m->execute([$g['id']]);
    $g['membres'] = $m->fetchAll();
}
unset($g);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Déclaration de soutenance — Enseignant</title>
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
[data-theme="dark"] {
  --bg: #0a0f1a;
  --surface: #111827;
  --border: #2db34a;
  --text: #2db34a;
  --text-sec: #39d353;
  --text-muted: #1a7a32;
}
*,*::before,*::after { margin:0; padding:0; box-sizing:border-box; }
body {
  font-family: 'Inter', sans-serif;
  background: var(--bg);
  color: var(--text);
  transition: background .3s, color .3s;
}
.sidebar {
  position: fixed; left: 0; top: 0;
  width: var(--sidebar-w); height: 100vh;
  background: var(--surface);
  border-right: 2px solid var(--border);
  display: flex; flex-direction: column;
  z-index: 1000; overflow-y: auto;
  transition: width .3s;
  box-shadow: var(--shadow);
}
.sidebar.collapsed { width: 72px; }
.sidebar.collapsed .s-label,
.sidebar.collapsed .menu-item span,
.sidebar.collapsed .sidebar-text,
.sidebar.collapsed .profile-section { display: none; }
.sidebar.collapsed .menu-item { justify-content: center; padding: 13px; }
.sidebar-header {
  padding: 16px;
  background: var(--blue-dark);
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 6px;
}
.sidebar-logo-title { font-size: 18px; font-weight: 800; color: white; }
.sidebar-logo-title span { color: var(--green-main); }
.sidebar-logo-sub { font-size: 10px; color: rgba(255,255,255,0.65); text-align: center; }
.profile-section {
  padding: 14px 16px;
  background: var(--blue-light);
  border-bottom: 1px solid var(--border);
  display: flex;
  align-items: center;
  gap: 10px;
}
.profile-name { font-size: 13px; font-weight: 700; color: var(--text); }
.profile-role { font-size: 11px; color: var(--text-muted); }
.s-label {
  font-size: 10px; font-weight: 700;
  text-transform: uppercase; letter-spacing: .08em;
  color: var(--text-muted);
  padding: 12px 16px 4px;
}
.nav-menu { padding: 8px 0; flex: 1; }
.menu-item {
  display: flex; align-items: center; gap: 12px;
  padding: 11px 14px; margin: 2px 8px;
  border-radius: var(--radius-sm);
  cursor: pointer; color: var(--text-sec);
  font-size: 14px; font-weight: 500;
  transition: all .2s;
  text-decoration: none;
}
.menu-item:hover {
  background: var(--blue-light);
  color: var(--blue-main);
  transform: translateX(4px);
}
.menu-item.active {
  background: var(--blue-light);
  color: var(--blue-main);
  font-weight: 600;
  border-left: 3px solid var(--green-main);
  padding-left: 11px;
}
.menu-item i { width: 22px; font-size: 17px; text-align: center; }
.menu-badge {
  margin-left: auto;
  background: var(--green-main);
  color: white;
  font-size: 10px;
  border-radius: 12px;
  padding: 1px 7px;
}
.main-content {
  margin-left: var(--sidebar-w);
  min-height: 100vh;
  transition: margin-left .3s;
}
.main-content.expanded { margin-left: 72px; }
.navbar {
  position: sticky; top: 0; z-index: 999;
  background: var(--blue-dark);
  border-bottom: 3px solid var(--green-main);
  padding: 0 24px; height: 60px;
  display: flex; align-items: center; justify-content: space-between;
}
.navbar-left { display: flex; align-items: center; gap: 14px; }
.navbar-right { display: flex; align-items: center; gap: 10px; }
.toggle-btn {
  background: rgba(255,255,255,.12); border: none; cursor: pointer;
  width: 36px; height: 36px; border-radius: 8px;
  color: white; font-size: 17px;
}
.toggle-btn:hover { background: rgba(255,255,255,.22); }
.breadcrumb { font-size: 13px; font-weight: 600; color: rgba(255,255,255,.75); }
.breadcrumb span { color: var(--green-main); }
.user-info {
  display: flex; align-items: center; gap: 8px;
  padding: 5px 10px; border-radius: 8px;
  background: rgba(255,255,255,.1); cursor: pointer;
}
.user-info span { font-size: 13px; color: white; }
.page-inner { padding: 24px 28px; }
.page-title { font-size: 22px; font-weight: 700; color: var(--text); margin-bottom: 22px; }
.card {
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius);
  padding: 20px;
  margin-bottom: 18px;
}
.card-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 16px;
  padding-bottom: 12px;
  border-bottom: 2px solid var(--border);
}
.card-title { font-size: 16px; font-weight: 700; color: var(--text); }
.badge {
  display: inline-flex; align-items: center;
  padding: 3px 10px; border-radius: 20px;
  font-size: 11px; font-weight: 600;
}
.badge-success { background: #d1fae5; color: #065f46; }
.badge-warning { background: #fef3c7; color: #92400e; }
.badge-danger { background: #fee2e2; color: #991b1b; }
.badge-info { background: #dbeafe; color: #1e40af; }
.btn {
  display: inline-flex; align-items: center; gap: 5px;
  padding: 6px 14px; border-radius: var(--radius-sm);
  border: none; cursor: pointer;
  font-size: 12px; font-weight: 600;
  transition: all .2s;
  text-decoration: none;
}
.btn-green { background: var(--green-main); color: white; }
.btn-green:hover { background: var(--green-dark); }
.btn-primary { background: var(--blue-main); color: white; }
.btn-primary:hover { background: var(--blue-dark); }
.btn-danger { background: #ef4444; color: white; }
.btn-danger:hover { background: #dc2626; }
.btn-sm { padding: 4px 10px; font-size: 11px; }
.alert {
  padding: 12px 16px;
  border-radius: 12px;
  margin-bottom: 20px;
  font-size: 13px;
}
.alert-success { background: #d1fae5; color: #065f46; border: 1px solid #a7f3d0; }
.team-card {
  background: var(--bg);
  border: 1px solid var(--border);
  border-radius: var(--radius-sm);
  padding: 15px;
  margin-bottom: 12px;
  transition: all .2s;
}
.team-card:hover { transform: translateX(5px); border-left: 3px solid var(--green-main); }
.flex-between { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; }
@media (max-width: 768px) {
  .sidebar { transform: translateX(-100%); }
  .sidebar.mobile-open { transform: translateX(0); }
  .main-content { margin-left: 0; }
  .page-inner { padding: 16px; }
}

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
.av-pret { margin-top:14px; padding:12px 14px; border-radius:12px; background:var(--bg); border:1px dashed var(--border); display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; font-size:13px; color:var(--text); }
.av-pret-ok { background:#d1fae5; border:1px solid #a7f3d0; color:#065f46; }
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
    <div style="width:44px;height:44px;border-radius:50%;background:white;display:flex;align-items:center;justify-content:center;font-size:20px;font-weight:700;color:var(--blue-dark);">P</div>
    <div class="sidebar-text">
      <div class="profile-name"><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Enseignant') ?></div>
      <div class="profile-role">Enseignant</div>
    </div>
  </div>
  <div class="nav-menu">
    <div class="s-label">Enseignant</div>
    <a href="dashboard.php" class="menu-item"><i class="fas fa-tachometer-alt"></i><span>Tableau de bord</span></a>
    <a href="projets.php" class="menu-item"><i class="fas fa-project-diagram"></i><span>Mes projets</span></a>
    <a href="equipes.php" class="menu-item"><i class="fas fa-users"></i><span>Équipes</span></a>
    <a href="projets_partenaires.php" class="menu-item"><i class="fas fa-handshake"></i><span>Projets partenaires</span></a>
    <a href="avancement.php" class="menu-item"><i class="fas fa-clipboard-list"></i><span>Suivi des équipes</span></a>
    <a href="declaration.php" class="menu-item active"><i class="fas fa-flag-checkered"></i><span>Déclaration soutenance</span></a>
    <a href="emploi_du_temps.php" class="menu-item"><i class="fas fa-calendar-alt"></i><span>Emploi du temps</span></a>
    <a href="stages.php" class="menu-item"><i class="fas fa-briefcase"></i><span>Stages</span></a>
        <?php if (!empty($est_jury)): ?><a href="notes.php" class="menu-item"><i class="fas fa-pen"></i><span>Note du jury</span></a><?php endif; ?>
    <?php if (est_jury_stage($db, (int)$_SESSION['user_id'])): ?><a href="notes_stage.php" class="menu-item"><i class="fas fa-user-tie"></i><span>Note jury stage</span></a><?php endif; ?>
    <div class="s-label">Compte</div>
    <a href="../logout.php" class="menu-item"><i class="fas fa-sign-out-alt"></i><span>Déconnexion</span></a>
  </div>
</div>

<div class="main-content" id="mainContent">
  <nav class="navbar">
    <div class="navbar-left">
      <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
      <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Déclaration de soutenance</span></div></div>
    </div>
    <div class="navbar-right">
      <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
      <div class="user-info">
        <span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Enseignant') ?></span>
      </div>
    </div>
  </nav>

  <div class="page-inner">

    <div class="page-title">Déclaration de soutenance</div>
    <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
<style>
.dc-card { background:var(--surface); border:1px solid var(--border); border-left:5px solid #1a3a8f; border-radius:14px; padding:18px 20px; margin-bottom:18px; }
.dc-head { display:flex; justify-content:space-between; gap:12px; flex-wrap:wrap; align-items:center; }
.dc-head h3 { font-size:17px; color:var(--text); margin:0; }
.dc-sub { font-size:12px; color:var(--text-muted); }
.dc-etat { display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin:12px 0; padding:10px 14px; border-radius:12px; background:var(--bg); border:1px dashed var(--border); font-size:13px; color:var(--text); }
.dc-etat.ok { background:#d1fae5; border:1px solid #a7f3d0; color:#065f46; }
.dc-tab { width:100%; border-collapse:collapse; margin-top:6px; }
.dc-tab th { text-align:left; font-size:11px; text-transform:uppercase; color:var(--text-muted); padding:6px 8px; border-bottom:1px solid var(--border); }
.dc-tab td { padding:8px; border-bottom:1px solid var(--border); font-size:13px; color:var(--text); vertical-align:middle; }
.dc-tab tr.exclu td { opacity:.65; }
.dc-tab form { display:flex; gap:6px; flex-wrap:wrap; align-items:center; }
.dc-tab select, .dc-tab input[type=text] { padding:5px 8px; border:1.5px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); font-size:12px; font-family:inherit; }
.dc-bad { display:inline-block; padding:2px 10px; border-radius:999px; font-size:11px; font-weight:700; }
.dc-bad.ok { background:#d1fae5; color:#065f46; } .dc-bad.no { background:#fee2e2; color:#991b1b; } .dc-bad.warn { background:#fef3c7; color:#92400e; }
</style>
    <div class="card" style="border-left:5px solid #2db34a;"><p style="margin:0;color:var(--text);">Ici vous déclarez qu'un groupe est <strong>prêt à soutenir</strong> et vous gérez ses membres. Si un étudiant n'est pas prêt (malade, ne fait plus partie du groupe…), retirez-le : il ne figurera pas dans la liste des étudiants qui soutiennent, et le groupe passe en <strong>« incomplet »</strong>. Vous pouvez le rétablir à tout moment.</p></div>
    <?php if (!$groupes): ?><div class="card"><p style="margin:0;color:var(--text-muted);">Aucun groupe n'est encore inscrit à l'un de vos projets.</p></div><?php endif; ?>
    <?php foreach ($groupes as $g): $tot = count($g['membres']); $nbx = count(array_filter($g['membres'], fn($m) => $m['exclu'])); $nbs = $tot - $nbx; ?>
    <div class="dc-card">
        <div class="dc-head">
            <div><h3><i class="fas fa-users"></i> <?= htmlspecialchars($g['nom']) ?> — <?= htmlspecialchars($g['titre']) ?></h3>
                <div class="dc-sub"><?= $nbs ?> membre(s) soutiennent sur <?= $tot ?></div></div>
            <div>
                <?php if ($nbx > 0): ?><span class="dc-bad warn">Groupe incomplet (<?= $nbs ?>/<?= $tot ?>)</span><?php else: ?><span class="dc-bad ok">Groupe complet</span><?php endif; ?>
            </div>
        </div>
        <div class="dc-etat <?= $g['pret_le'] ? 'ok' : '' ?>">
            <?php if ($g['pret_le']): ?>
                <span><i class="fas fa-check-circle"></i> <strong>Prêt à soutenir</strong> — déclaré le <?= $fmt($g['pret_le']) ?>. L'administrateur peut l'inscrire à la soutenance.</span>
                <form method="POST"><input type="hidden" name="action" value="annuler_pret"><input type="hidden" name="equipe_id" value="<?= (int)$g['id'] ?>">
                    <button type="submit" class="btn btn-danger btn-sm" onclick="return confirm('Retirer la déclaration « prêt à soutenir » de ce groupe ?')">Annuler la déclaration</button></form>
            <?php else: ?>
                <span><i class="fas fa-graduation-cap"></i> Ce groupe est prêt à soutenir ? Envoyez la déclaration à l'administrateur (<?= $nbs ?> membre(s) concerné(s)).</span>
                <form method="POST"><input type="hidden" name="action" value="pret_soutenance"><input type="hidden" name="equipe_id" value="<?= (int)$g['id'] ?>">
                    <button type="submit" class="btn btn-primary" onclick="return confirm('Déclarer ce groupe prêt à soutenir ? L\'administrateur sera prévenu.')"><i class="fas fa-flag-checkered"></i> Déclarer prêt à soutenir</button></form>
            <?php endif; ?>
        </div>
        <table class="dc-tab">
            <thead><tr><th>Étudiant</th><th>Matricule</th><th>Soutenance</th><th>Action</th></tr></thead>
            <tbody>
            <?php foreach ($g['membres'] as $m): ?>
                <tr class="<?= $m['exclu'] ? 'exclu' : '' ?>">
                    <td><strong><?= htmlspecialchars($m['prenom'] . ' ' . $m['nom']) ?></strong></td>
                    <td><?= htmlspecialchars($m['matricule']) ?></td>
                    <td><?php if ($m['exclu']): ?><span class="dc-bad no">Retiré</span> <span class="dc-sub"><?= htmlspecialchars((string)$m['motif']) ?></span><?php else: ?><span class="dc-bad ok">Soutient</span><?php endif; ?></td>
                    <td>
                    <?php if ($m['exclu']): ?>
                        <form method="POST"><input type="hidden" name="action" value="reintegrer_membre"><input type="hidden" name="equipe_id" value="<?= (int)$g['id'] ?>"><input type="hidden" name="etudiant_id" value="<?= (int)$m['id'] ?>">
                            <button class="btn btn-primary btn-sm" type="submit"><i class="fas fa-undo"></i> Rétablir</button></form>
                    <?php else: ?>
                        <form method="POST"><input type="hidden" name="action" value="retirer_membre"><input type="hidden" name="equipe_id" value="<?= (int)$g['id'] ?>"><input type="hidden" name="etudiant_id" value="<?= (int)$m['id'] ?>">
                            <select name="motif"><?php foreach ($motifs as $mo): ?><option><?= htmlspecialchars($mo) ?></option><?php endforeach; ?></select>
                            <input type="text" name="precision" placeholder="Précision (facultatif)" maxlength="150">
                            <button class="btn btn-danger btn-sm" type="submit" onclick="return confirm('Retirer cet étudiant de la soutenance ? Il ne figurera plus dans la liste.')"><i class="fas fa-user-minus"></i> Retirer</button></form>
                    <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endforeach; ?>
  </div>
</div>
<script>
function avEtape(sel) {
    var o = sel.options[sel.selectedIndex]; if (!o || !o.dataset.taux) return;
    var f = sel.closest('form'), r = f.querySelector('input[type=range]');
    r.value = o.dataset.taux; f.querySelector('.av-val').textContent = o.dataset.taux;
}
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
