<?php
session_start();
require_once '../config/database.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'enseignant') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
require_once __DIR__ . '/../config/jury.php';
$est_jury = est_jury($db, (int)$_SESSION['user_id']);
require_once __DIR__ . '/../config/devlab.php';
dl_installer($db);
if (isset($_POST['cp_action'])) cp_controleur($db, cp_projet($db, (int)($_GET['id'] ?? 0)), (int)$_SESSION['user_id'], 'enseignant', 'projets_partenaires.php#g' . (int)($_GET['g'] ?? 0));
[$message, $error] = cp_flash();

$st = $db->prepare("SELECT id FROM enseignants WHERE utilisateur_id = ?");
$st->execute([(int)$_SESSION['user_id']]);
$enseignant_id = (int)$st->fetchColumn();

// Clôture / réouverture d'un groupe partenaire (par son encadrant) -> attestation de participation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['cloturer', 'rouvrir'], true)) {
    $gid = (int)($_POST['groupe_id'] ?? 0);
    $q = $db->prepare("SELECT 1 FROM groupes_partenariat WHERE id = ? AND enseignant_id = ?");
    $q->execute([$gid, $enseignant_id]);
    if ($q->fetchColumn()) {
        if ($_POST['action'] === 'cloturer') {
            $message = ev_cloturer($db, $gid, (int)$_SESSION['user_id'], trim($_POST['bilan'] ?? ''))
                ? "✅ Projet clôturé : les étudiants peuvent imprimer leur attestation de participation." : "Ce groupe est déjà clôturé.";
        } else { ev_rouvrir($db, $gid); $message = "Projet rouvert."; }
    }
}

// Groupes partenaires encadrés par cet enseignant
$st = $db->prepare("SELECT g.id AS groupe_id, g.nom AS groupe_nom, g.date_encadrant, g.date_cloture, g.bilan, p.*,
                           u.nom AS u_nom, u.prenom AS u_prenom, u.email AS u_email, u.telephone AS u_tel
                    FROM groupes_partenariat g
                    JOIN projets_partenariat p ON p.id = g.projet_id
                    JOIN utilisateurs u ON u.id = p.utilisateur_id
                    WHERE g.enseignant_id = ?
                    ORDER BY p.titre, g.nom");
$st->execute([$enseignant_id]);
$suivis = $st->fetchAll(PDO::FETCH_ASSOC);
$qm = $db->prepare("SELECT e.id AS etudiant_id, e.matricule, e.niveau, us.nom, us.prenom, us.email FROM groupes_partenariat_membres gm
                    JOIN etudiants e ON e.id = gm.etudiant_id JOIN utilisateurs us ON us.id = e.utilisateur_id
                    WHERE gm.groupe_id = ? ORDER BY us.nom");
foreach ($suivis as &$s) {
    $qm->execute([$s['groupe_id']]);
    $s['membres'] = $qm->fetchAll(PDO::FETCH_ASSOC);
    $s['projet'] = dl_projet($db, (int)$s['id']);
}
unset($s);
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Projets partenaires — Enseignant</title>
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
.badge-purple { background:#ede9fe; color:#5b21b6; }
.pe-card { background:var(--surface); border:1px solid var(--border); border-left:5px solid #7c3aed; border-radius:var(--radius); padding:18px 20px; margin-bottom:16px; box-shadow:var(--shadow); }
.pe-card h3 { font-size:17px; margin-bottom:6px; }
.pe-meta { display:flex; gap:6px; flex-wrap:wrap; margin-bottom:10px; }
.pe-members { list-style:none; display:flex; flex-wrap:wrap; gap:8px; margin:8px 0; padding:0; }
.pe-members li { background:var(--blue-light); border:1px solid var(--border); border-radius:20px; padding:4px 12px; font-size:13px; }
.pe-card details summary { cursor:pointer; font-size:13px; font-weight:600; color:var(--blue-main); margin-top:6px; }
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
    <a href="projets_partenaires.php" class="menu-item active"><i class="fas fa-handshake"></i><span>Projets partenaires</span></a>
    <a href="avancement.php" class="menu-item"><i class="fas fa-clipboard-list"></i><span>Suivi des équipes</span></a>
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
      <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Projets partenaires</span></div></div>
    </div>
    <div class="navbar-right">
      <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
      <div class="user-info"><span><?= $e($_SESSION['user_nom'] ?? 'Enseignant') ?></span></div>
    </div>
  </nav>

  <div class="page-inner">
    <div class="page-title">Projets partenaires que j'encadre</div>
    <?php if ($message): ?><div class="alert alert-success"><?= $e($message) ?></div><?php endif; ?>

    <?php if ($error): ?><div class="alert alert-error"><?= $e($error) ?></div><?php endif; ?>

    <?php if (!$suivis): ?>
      <div class="card" style="text-align:center;color:var(--text-muted);padding:30px;">
        <i class="fas fa-handshake" style="font-size:30px;margin-bottom:10px;display:block;"></i>
        Vous n'encadrez aucun groupe de projet partenaire pour le moment.<br>L'administration vous préviendra par notification.
      </div>
    <?php endif; ?>

    <?php foreach ($suivis as $s): $niv = ep_niveaux($db, (int)$s['groupe_id']); ?>
    <div class="pe-card" id="g<?= (int)$s['groupe_id'] ?>">
      <?= cp_entete($s['projet']) ?>
      <div class="pe-meta">
        <span class="badge badge-purple"><i class="fas fa-users" style="margin-right:4px;"></i><?= $e($s['groupe_nom']) ?></span>
        <?= ep_badge_taille(count($s['membres']), (int)$s['nb_requis']) ?> <?= ep_badge_niveaux($niv) ?>
        <?php if (sel_resume($s)): ?><span class="badge badge-info"><i class="fas fa-calendar-alt" style="margin-right:4px;"></i><?= $e(sel_resume($s)) ?></span><?php endif; ?>
        <?php if ($s['domaine']): ?><span class="badge badge-warning"><?= $e($s['domaine']) ?></span><?php endif; ?>
      </div>
      <div style="font-size:13px;color:var(--text-muted);">
        <i class="fas fa-building"></i> <strong><?= $e($s['organisation'] ?: trim($s['u_prenom'] . ' ' . $s['u_nom'])) ?></strong>
        · Point focal : <?= $s['contact_nom'] ? $e(implode(' — ', array_filter([$s['contact_nom'], $s['contact_email'], $s['contact_tel'], $s['contact_autre']]))) : $e(trim($s['u_prenom'] . ' ' . $s['u_nom']) . ' — ' . $s['u_email']) ?>
        <?php if ($s['date_encadrant']): ?> · Encadré depuis le <?= date('d/m/Y', strtotime($s['date_encadrant'])) ?><?php endif; ?>
      </div>

      <div style="margin-top:10px;font-size:13px;font-weight:600;">Membres de l'équipe</div>
      <ul class="pe-members">
        <?php foreach ($s['membres'] as $m): ?>
          <li title="<?= $e($m['email']) ?>"><?= $e($m['prenom'] . ' ' . $m['nom']) ?> <small style="color:var(--text-muted);"><?= $e($m['matricule']) ?> · <?= $e($m['niveau']) ?></small></li>
        <?php endforeach; ?>
        <?php if (!$s['membres']): ?><li>Aucun membre</li><?php endif; ?>
      </ul>

      <details><summary>Description et fiche de demande</summary>
        <p style="font-size:13px;margin:8px 0;"><?= nl2br($e($s['description'])) ?></p>
        <?= fd_bloc($s) ?>
      </details>
      <details><summary>Avis de sélection</summary><?= sel_bloc($s) ?></details>
      <?php $doc = cp_bloc_documents($db, $s['projet'], ep_groupes_projet($db, (int)$s['id']), 'encadrant', (int)$_SESSION['user_id']) . cp_bloc_journal($db, $s['projet'], true); ?>
      <details><summary>Documents et journal des échanges</summary><?= str_replace('<form method="POST"', '<form action="?id=' . (int)$s['id'] . '&amp;g=' . (int)$s['groupe_id'] . '" method="POST"', $doc) ?></details>
      <div style="margin-top:12px;padding-top:12px;border-top:1px dashed var(--border);">
      <?php if ($s['date_cloture']): ?>
        <span class="badge badge-success"><i class="fas fa-flag-checkered" style="margin-right:4px;"></i>Clôturé le <?= date('d/m/Y', strtotime($s['date_cloture'])) ?></span>
        <?php if ($s['bilan']): ?><div style="font-size:13px;margin:6px 0;"><b>Appréciation :</b> <?= nl2br($e($s['bilan'])) ?></div><?php endif; ?>
        <div style="font-size:13px;margin:6px 0;"><i class="fas fa-award"></i> Attestations :
          <?php foreach ($s['membres'] as $m): ?><a href="../attestation_devlab.php?groupe=<?= (int)$s['groupe_id'] ?>&etudiant=<?= (int)$m['etudiant_id'] ?>" target="_blank" class="badge badge-info" style="text-decoration:none;margin:2px;"><?= $e($m['prenom'] . ' ' . $m['nom'] . ' (' . $m['matricule'] . ')') ?></a><?php endforeach; ?>
        </div>
        <form method="POST" style="display:inline;" onsubmit="return confirm('Rouvrir ce projet ? Les attestations ne seront plus disponibles.')"><input type="hidden" name="action" value="rouvrir"><input type="hidden" name="groupe_id" value="<?= (int)$s['groupe_id'] ?>"><button class="btn btn-sm" style="background:var(--bg);border:1px solid var(--border);color:var(--text);">Rouvrir</button></form>
      <?php else: ?>
        <details><summary><i class="fas fa-flag-checkered"></i> Clôturer le projet (fin de la participation)</summary>
          <form method="POST" style="margin-top:8px;display:grid;gap:8px;">
            <input type="hidden" name="action" value="cloturer"><input type="hidden" name="groupe_id" value="<?= (int)$s['groupe_id'] ?>">
            <label style="font-size:12px;font-weight:600;">Appréciation (facultatif, figure sur l'attestation)
              <textarea name="bilan" rows="2" style="width:100%;padding:8px;border:1.5px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);font-family:inherit;" placeholder="Ex : Équipe investie, solution livrée et présentée à l'organisation."></textarea></label>
            <div><button class="btn btn-primary btn-sm" type="submit" onclick="return confirm('Clôturer ce projet ? Les étudiants pourront imprimer leur attestation.')"><i class="fas fa-check"></i> Clôturer et délivrer les attestations</button></div>
          </form>
        </details>
      <?php endif; ?>
      </div>
    </div>
    <?php endforeach; ?>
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
