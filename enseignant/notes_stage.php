<?php
session_start();
require_once '../config/database.php';
require_once __DIR__ . '/../config/jury.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'enseignant') { header('Location: ../login.php'); exit; }

$db = getDB();
sj_installer($db);
$est_jury = est_jury($db, (int)$_SESSION['user_id']);
$est_jury_stage = est_jury_stage($db, (int)$_SESSION['user_id']);
if (!$est_jury_stage) { header('Location: dashboard.php?jury=non'); exit; }
$user_id = (int)$_SESSION['user_id'];
$message = $_GET['msg'] ?? '';
$error = '';

$st = $db->prepare("SELECT id FROM enseignants WHERE utilisateur_id = ?");
$st->execute([$user_id]);
$enseignant_id = (int)($st->fetchColumn() ?: 0);
if (!$enseignant_id) { die("Profil enseignant incomplet."); }

// Stagiaires de mes jurys stage en cours
$q = $db->prepare("SELECT sa.id, sa.type_stage, sa.date_debut, sa.date_fin, sa.notes_publication, et.matricule, u.nom, u.prenom, en.nom_entreprise, m.date_fin AS jury_fin
    FROM jury_stage_membres m
    JOIN jury_stage_stages jss ON jss.communaute_id = m.communaute_id
    JOIN stages_admin sa ON sa.id = jss.stage_admin_id
    JOIN etudiants et ON et.id = sa.etudiant_id JOIN utilisateurs u ON u.id = et.utilisateur_id
    LEFT JOIN entreprises en ON en.id = sa.entreprise_id
    WHERE m.enseignant_id = ? AND m.date_debut <= NOW() AND m.date_fin >= NOW()
    ORDER BY sa.type_stage, u.nom, u.prenom");
$q->execute([$enseignant_id]);
$stagiaires = $q->fetchAll();
$mes_ids = array_map(fn($s) => (int)$s['id'], $stagiaires);

// ---------- Enregistrer / soumettre ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'enregistrer') {
    $soumettre = isset($_POST['soumettre']);
    $notes = $_POST['note'] ?? []; $coms = $_POST['commentaire'] ?? [];
    $nb = 0; $manques = 0; $verrou = 0;
    foreach ($stagiaires as $s) {
        $sid = (int)$s['id'];
        if (!array_key_exists($sid, $notes)) continue;
        if ((int)$s['notes_publication'] === 1) { $verrou++; continue; }
        $raw = trim((string)$notes[$sid]);
        $note = $raw !== '' ? max(0, min(20, round((float)str_replace(',', '.', $raw), 2))) : null;
        if ($soumettre && $note === null) { $manques++; continue; }
        $com = trim((string)($coms[$sid] ?? '')); $com = $com !== '' ? mb_substr($com, 0, 1000) : null;
        $statut = $soumettre ? 'soumis' : 'brouillon';
        $db->prepare("INSERT INTO notes_jury_stage (stage_admin_id, enseignant_id, note, commentaire, statut, date_soumission) VALUES (?, ?, ?, ?, ?, IF(? = 'soumis', NOW(), NULL))
                      ON DUPLICATE KEY UPDATE note = VALUES(note), commentaire = VALUES(commentaire), statut = VALUES(statut), date_soumission = IF(VALUES(statut) = 'soumis', NOW(), date_soumission)")
           ->execute([$sid, $enseignant_id, $note, $com, $statut, $statut]);
        sj_recalculer($db, $sid);
        $nb++;
    }
    if ($soumettre && $nb) {
        foreach ($db->query("SELECT id FROM utilisateurs WHERE role = 'administrateur'")->fetchAll(PDO::FETCH_COLUMN) as $aid)
            $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu, lien) VALUES (?, 'stage', 'Notes du jury stage', ?, 0, 'stages.php')")
               ->execute([$aid, "Un membre du jury stage a soumis $nb note(s) de stagiaire(s). Elles sont dans la page Stages."]);
    }
    $msg = $nb ? ("✅ " . $nb . " note(s) " . ($soumettre ? "soumise(s) : elles vont dans les notes de stage." : "enregistrée(s) en brouillon.")) : "❌ Aucune note enregistrée.";
    if ($manques) $msg .= " $manques stagiaire(s) sans note n'ont pas été soumis.";
    if ($verrou) $msg .= " $verrou stage(s) déjà publié(s) : modification impossible.";
    header('Location: notes_stage.php?msg=' . urlencode($msg)); exit;
}
$mes_notes = [];
$qn = $db->prepare("SELECT * FROM notes_jury_stage WHERE enseignant_id = ?"); $qn->execute([$enseignant_id]);
foreach ($qn->fetchAll() as $n) $mes_notes[(int)$n['stage_admin_id']] = $n;
$fin = $stagiaires ? max(array_map(fn($s) => $s['jury_fin'], $stagiaires)) : null;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Note jury stage — Enseignant</title>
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
    <a href="declaration.php" class="menu-item"><i class="fas fa-flag-checkered"></i><span>Déclaration soutenance</span></a>
    <a href="emploi_du_temps.php" class="menu-item"><i class="fas fa-calendar-alt"></i><span>Emploi du temps</span></a>
    <a href="stages.php" class="menu-item"><i class="fas fa-briefcase"></i><span>Stages</span></a>
    <a href="notes_stage.php" class="menu-item active"><i class="fas fa-user-tie"></i><span>Note jury stage</span></a>
        <?php if (!empty($est_jury)): ?><a href="notes.php" class="menu-item"><i class="fas fa-pen"></i><span>Note du jury</span></a><?php endif; ?>
    <div class="s-label">Compte</div>
    <a href="../logout.php" class="menu-item"><i class="fas fa-sign-out-alt"></i><span>Déconnexion</span></a>
  </div>
</div>

<div class="main-content" id="mainContent">
  <nav class="navbar">
    <div class="navbar-left">
      <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
      <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Note jury stage</span></div></div>
    </div>
    <div class="navbar-right">
      <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
      <div class="user-info">
        <span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Enseignant') ?></span>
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
<style>
.js-type { display:flex; gap:12px; flex-wrap:wrap; margin:10px 0; }
.js-type label { display:flex; gap:8px; align-items:center; padding:10px 18px; border:2px solid var(--border); border-radius:12px; cursor:pointer; font-weight:700; color:var(--text); background:var(--bg); }
.js-type input { accent-color:#1a3a8f; } .js-type label:has(input:checked) { border-color:#1a3a8f; background:var(--blue-light); }
.jr-box > summary { cursor:pointer; font-weight:700; color:var(--text); padding:8px 0; }
.jr-list { max-height:340px; overflow:auto; display:grid; grid-template-columns:repeat(auto-fill,minmax(270px,1fr)); gap:8px; border:1px solid var(--border); border-radius:10px; padding:12px; background:var(--bg); }
.jr-item { display:flex; gap:10px; align-items:center; font-size:13px; cursor:pointer; padding:6px 8px; border-radius:8px; color:var(--text); }
.jr-item:hover { background:var(--blue-light); } .jr-item.off { opacity:.5; cursor:not-allowed; }
.jr-row { display:flex; gap:14px; flex-wrap:wrap; align-items:flex-end; margin:14px 0; }
.jr-row label { display:block; font-size:12px; font-weight:600; margin-bottom:4px; color:var(--text); }
.jr-row input[type=datetime-local] { padding:8px 12px; border:1.5px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); font-family:inherit; }
.js-rand { display:inline-flex; gap:6px; align-items:center; margin:10px 0; flex-wrap:wrap; }
.js-rand button.pm { width:32px; height:32px; border:1.5px solid var(--border); background:var(--surface); border-radius:8px; font-size:18px; cursor:pointer; color:var(--text); }
.js-rand input { width:60px; text-align:center; padding:6px; border:1.5px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); }
.js-chip { display:inline-flex; background:var(--blue-light); border:1px solid var(--border); border-radius:20px; padding:3px 11px; font-size:12px; margin:2px; color:var(--text); }
.js-tag { display:inline-block; padding:2px 10px; border-radius:999px; font-size:11px; font-weight:800; background:#ede9fe; color:#5b21b6; }
.js-note input[type=number] { width:90px; padding:7px; border:1.5px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); font-family:inherit; }
.js-note textarea { width:100%; padding:7px; border:1.5px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); font-family:inherit; font-size:13px; }
.js-ligne { border:1.5px solid var(--border); border-left:5px solid #7c3aed; border-radius:12px; padding:14px 16px; margin-top:12px; background:var(--surface); color:var(--text); }
.js-grid { display:grid; grid-template-columns:110px 1fr; gap:10px; align-items:start; margin-top:8px; }
.js-banner { border-left:6px solid #7c3aed; padding:14px 18px; }
@media (max-width:600px){ .js-grid { grid-template-columns:1fr; } }
</style>

    <div class="page-title">Note jury stage</div>
    <?php if ($message): ?><div class="alert <?= strpos($message, '❌') === 0 ? 'alert-error' : 'alert-success' ?>"><?= htmlspecialchars($message) ?></div><?php endif; ?>
    <div class="card js-banner"><i class="fas fa-user-tie" style="color:#7c3aed;"></i> <strong>Vous êtes membre d'un jury de STAGE<?= $fin ? " jusqu'au " . date('d/m/Y à H:i', strtotime($fin)) : '' ?>.</strong> Ces notes sont celles des <strong>stagiaires</strong> (différentes du jury de projet). Après cette date, cet accès sera retiré automatiquement.</div>
    <div class="cv-aide"><strong>Comment noter ?</strong> Mettez une note sur 20 par stagiaire. « Enregistrer (brouillon) » garde vos notes ; « Soumettre » les envoie : la note du jury est la moyenne des notes soumises par les membres, puis elle entre dans la note du stage.</div>
    <?php if (empty($stagiaires)): ?><div class="card"><p style="color:var(--text-muted);">Aucun stagiaire ne vous est attribué pour le moment.</p></div><?php else: ?>
    <form method="POST">
        <input type="hidden" name="action" value="enregistrer">
        <?php $__t = ''; foreach ($stagiaires as $s): $sid = (int)$s['id']; $n = $mes_notes[$sid] ?? null; $lock = (int)$s['notes_publication'] === 1;
            if ($__t !== $s['type_stage']) { $__t = $s['type_stage']; echo '<h3 style="margin:18px 0 4px;color:var(--text);">Stage ' . htmlspecialchars($__t) . '</h3>'; } ?>
        <div class="js-ligne js-note">
            <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;">
                <div><strong><?= htmlspecialchars($s['prenom'] . ' ' . $s['nom']) ?></strong> <span class="cv-meta">(<?= htmlspecialchars((string)$s['matricule']) ?>)</span> <span class="js-tag">Stage <?= htmlspecialchars($s['type_stage']) ?></span><br>
                    <span class="cv-meta"><?= htmlspecialchars((string)($s['nom_entreprise'] ?? '—')) ?><?= $s['date_debut'] ? ' · ' . date('d/m/Y', strtotime($s['date_debut'])) . ' → ' . ($s['date_fin'] ? date('d/m/Y', strtotime($s['date_fin'])) : '?') : '' ?></span></div>
                <div><?php if ($lock): ?><span class="cv-chip ok">🔒 Notes publiées</span><?php elseif ($n && $n['statut'] === 'soumis'): ?><span class="cv-chip ok">✔ Soumise</span><?php elseif ($n && $n['note'] !== null): ?><span class="cv-chip wait">Brouillon</span><?php else: ?><span class="cv-chip wait">À noter</span><?php endif; ?></div>
            </div>
            <div class="js-grid">
                <div><label class="cv-meta">Note /20</label><br><input type="number" step="0.25" min="0" max="20" name="note[<?= $sid ?>]" value="<?= $n && $n['note'] !== null ? htmlspecialchars((string)$n['note']) : '' ?>" <?= $lock ? 'disabled' : '' ?>></div>
                <div><label class="cv-meta">Commentaire (facultatif)</label><br><textarea rows="2" name="commentaire[<?= $sid ?>]" <?= $lock ? 'disabled' : '' ?>><?= $n ? htmlspecialchars((string)$n['commentaire']) : '' ?></textarea></div>
            </div>
        </div>
        <?php endforeach; ?>
        <div class="cv-actions" style="margin-top:16px;">
            <button class="btn btn-primary" type="submit" name="brouillon" value="1"><i class="fas fa-save"></i> Enregistrer (brouillon)</button>
            <button class="btn btn-green" type="submit" name="soumettre" value="1"><i class="fas fa-paper-plane"></i> Soumettre les notes</button>
        </div>
    </form>
    <?php endif; ?>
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
