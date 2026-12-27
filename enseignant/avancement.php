<?php
session_start();
require_once '../config/database.php';
if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'enseignant') {
    header('Location: ../login.php');
    exit;
}
$db = getDB();
require_once __DIR__ . '/../config/jury.php';
require_once __DIR__ . '/../config/suivi.php';
sout_installer($db);
suivi_installer($db);
$est_jury = est_jury($db, (int)$_SESSION['user_id']);
$user_id = (int)$_SESSION['user_id'];

// Actions du module de suivi (fiche, jalon, livrable, message, réunion) puis redirection
suivi_controleur($db, $user_id, 'enseignant', 'avancement.php');
suivi_taches($db);
[$message, $error] = suivi_flash();

$st = $db->prepare("SELECT id FROM enseignants WHERE utilisateur_id = ?");
$st->execute([$user_id]);
$enseignant_id = (int)($st->fetchColumn() ?: 0);
if (!$enseignant_id) { die("Profil enseignant incomplet."); }

// Équipes encadrées : internes (projets que j'ai proposés ou que je co-encadre) + groupes partenaires dont je suis l'encadrant
$equipes = suivi_equipes($db, ['enseignant' => $enseignant_id]);
$etats = [];
foreach ($equipes as $eq) $etats[suivi_cle($eq)] = suivi_etat($db, $eq);
$compte = array_count_values(array_map(fn($e) => $e['statut'], $etats));
$filtre = $_GET['statut'] ?? '';
$ouvert = $_GET['eq'] ?? '';
$onglet = $_GET['onglet'] ?? '';
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Suivi des équipes — Enseignant</title>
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
.badge-purple { background:#ede9fe; color:#5b21b6; }
</style>
<?= suivi_css() ?>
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
    <a href="avancement.php" class="menu-item active"><i class="fas fa-clipboard-list"></i><span>Suivi des équipes</span></a>
    <a href="declaration.php" class="menu-item"><i class="fas fa-flag-checkered"></i><span>Déclaration soutenance</span></a>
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
      <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Suivi des équipes</span></div></div>
    </div>
    <div class="navbar-right">
      <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
      <div class="user-info"><span><?= $h($_SESSION['user_nom'] ?? 'Enseignant') ?></span></div>
    </div>
  </nav>

  <div class="page-inner">
    <div class="page-title">Suivi des équipes que j'encadre</div>
    <?php if ($message): ?><div class="alert alert-success"><?= $h($message) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-error"><?= $h($error) ?></div><?php endif; ?>

    <div class="card" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;font-size:13px;">
      <strong>Après chaque réunion, remplissez une fiche d'évolution</strong> : avancées, difficultés, décisions, prochaines étapes et taux d'avancement.
      <span style="margin-left:auto;display:flex;gap:6px;flex-wrap:wrap;">
        <a href="avancement.php" class="badge <?= $filtre === '' ? 'badge-info' : '' ?>" style="text-decoration:none;border:1px solid var(--border);">Toutes (<?= count($equipes) ?>)</a>
        <?php foreach (suivi_statuts() as $k => [$lib, $cls]): ?>
          <a href="?statut=<?= $k ?>" class="badge <?= $cls ?>" style="text-decoration:none;<?= $filtre === $k ? 'outline:2px solid var(--blue-main);' : '' ?>"><?= $lib ?> (<?= (int)($compte[$k] ?? 0) ?>)</a>
        <?php endforeach; ?>
      </span>
    </div>

    <?php if (!$equipes): ?><div class="card" style="text-align:center;color:var(--text-muted);">Vous n'encadrez aucune équipe pour le moment.</div><?php endif; ?>
    <?php foreach ($equipes as $eq): $c = suivi_cle($eq); if ($filtre !== '' && $etats[$c]['statut'] !== $filtre) continue; ?>
      <?= suivi_panneau($db, $eq, $user_id, 'enseignant', 'avancement.php', $ouvert === $c, $ouvert === $c ? $onglet : '') ?>
    <?php endforeach; ?>
  </div>
</div>
<?= suivi_js() ?>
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
