<?php
session_start();
require_once '../config/database.php';
require_once __DIR__ . '/../config/identite_etudiant.php';
require_once '../config/jury_stage.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'etudiant') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
if (function_exists('sj_installer')) sj_installer($db);
$user_id = $_SESSION['user_id'];
$message = '';
$error = '';

// Récupérer l'étudiant
$stmt = $db->prepare("SELECT id, matricule, niveau FROM etudiants WHERE utilisateur_id = ?");
$stmt->execute([$user_id]);
$etudiant = $stmt->fetch();
$etudiant_id = $etudiant['id'] ?? 0;
$matricule_etudiant = $etudiant['matricule'] ?? '';
$niveau_etudiant = $etudiant['niveau'] ?? 'S1';

// Vérifier si l'étudiant a déjà une demande POUR LE STAGE DE SON NIVEAU (S4 ou S6).
// Un stage S4 déjà fait n'empêche pas de déclarer le stage S6. Une demande rejetée ne compte pas.
$type_courant = in_array($niveau_etudiant, ['S4', 'S6'], true) ? $niveau_etudiant : '';
$stmt = $db->prepare("SELECT COUNT(*) FROM stages_hors_admin WHERE etudiant_id = ? AND type_stage = ? AND est_rattrapage = 0 AND statut <> 'rejete'");
$stmt->execute([$etudiant_id, $type_courant]);
$count_hors = $stmt->fetchColumn();
$stmt = $db->prepare("SELECT COUNT(*) FROM stages_admin WHERE etudiant_id = ? AND type_stage = ? AND statut <> 'rejete'");
$stmt->execute([$etudiant_id, $type_courant]);
$count_admin = $stmt->fetchColumn();
$has_demande = ($count_hors + $count_admin) > 0;
// Rattrapage S4 : une seule demande de rattrapage en cours
$stmt = $db->prepare("SELECT COUNT(*) FROM stages_hors_admin WHERE etudiant_id = ? AND est_rattrapage = 1 AND statut <> 'rejete'");
$stmt->execute([$etudiant_id]);
$has_rattrapage = $stmt->fetchColumn() > 0;

// Période de collecte des déclarations (fixée par l'admin dans Paramètres)
require_once __DIR__ . '/../config/collecte_stage.php';
$type_niveau = in_array($niveau_etudiant, ['S4', 'S6'], true) ? $niveau_etudiant : '';
$collecte_msg = $type_niveau ? cs_message($db, $type_niveau) : null;   // recherche / trouvé
$collecte_msg_s4 = cs_message($db, 'S4');                              // rattrapage S4

// ============================================================
// TRAITEMENT DES FORMULAIRES
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (($_POST['action'] ?? '') === 'rattrapage_s4' ? $has_rattrapage : $has_demande) {
        $error = ($_POST['action'] ?? '') === 'rattrapage_s4'
            ? "❌ Vous avez déjà une demande de rattrapage S4 en cours."
            : "❌ Vous avez déjà déclaré votre stage " . $type_courant . ". Une seule déclaration par stage est autorisée.";
    } else {
        $action = $_POST['action'];
        $matricule = $matricule_etudiant;
        $cv_url = trim($_POST['cv_url'] ?? '');
        $entreprise_nom = trim($_POST['entreprise_nom'] ?? '');

        // Déterminer le type de stage selon le niveau
        $type_stage = '';
        if (in_array($niveau_etudiant, ['S4', 'S6'])) {
            $type_stage = ($niveau_etudiant === 'S4') ? 'S4' : 'S6';
        } else {
            $error = "❌ Vous n'êtes pas autorisé à déclarer un stage (niveau non éligible).";
        }

        if (empty($cv_url)) {
            $error = "❌ Le lien CV est obligatoire.";
        } elseif (!in_array($action, ['ajouter_hors_admin', 'ajouter_hors_admin_trouve', 'rattrapage_s4'])) {
            $error = "❌ Action non reconnue.";
        } elseif (empty($type_stage)) {
            $error = "❌ Type de stage non déterminé.";
        } elseif ($action === 'rattrapage_s4' && $collecte_msg_s4) {
            $error = "❌ " . $collecte_msg_s4;
        } elseif ($action !== 'rattrapage_s4' && $collecte_msg) {
            $error = "❌ " . $collecte_msg;
        } else {
            try {
                $db->beginTransaction();

                if ($action === 'ajouter_hors_admin') {
                    $entreprise_nom = 'À préciser par l\'étudiant';
                    $type_demande = 'recherche';
                    $est_rattrapage = 0;
                    $statut = 'en_attente';
                } elseif ($action === 'ajouter_hors_admin_trouve') {
                    if (empty($entreprise_nom)) {
                        throw new Exception("Le nom de l'entreprise est obligatoire.");
                    }
                    $type_demande = 'trouve';
                    $est_rattrapage = 0;
                    $statut = 'valide';
                } elseif ($action === 'rattrapage_s4') {
                    $type_stage = 'S4';
                    $entreprise_nom = 'RATTRAPAGE S4 - Demande';
                    $type_demande = 'trouve';
                    $est_rattrapage = 1;
                    $statut = 'en_attente';
                }

                $stmt = $db->prepare("
                    INSERT INTO stages_hors_admin 
                    (etudiant_id, entreprise_nom, type_stage, cv_url, matricule, statut, type_demande, est_rattrapage) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$etudiant_id, $entreprise_nom, $type_stage, $cv_url, $matricule, $statut, $type_demande, $est_rattrapage]);

                $db->commit();
                $message = "✅ Votre demande a été enregistrée avec succès.";
                if ($action === 'rattrapage_s4') $has_rattrapage = true; else $has_demande = true;
            } catch (Exception $e) {
                $db->rollBack();
                $error = "❌ Erreur : " . msg_erreur($e);
            }
        }
    }
}

// ============================================================
// RÉCUPÉRATION DE LA DERNIÈRE DÉCLARATION (UNION) AVEC notes_publication
// ============================================================
$sql = "
    SELECT 
        'admin' AS source,
        sa.id,
        sa.etudiant_id,
        sa.entreprise_id,
        sa.type_stage,
        sa.statut,
        sa.date_debut,
        sa.date_fin,
        sa.enseignant_id,
        sa.description,
        sa.note_moyenne,
        sa.notes_publication,
        NULL AS entreprise_nom,
        NULL AS cv_url,
        NULL AS matricule,
        NULL AS type_demande,
        0 AS est_rattrapage,
        sa.date_debut AS date_creation
    FROM stages_admin sa
    WHERE sa.etudiant_id = ?
    UNION
    SELECT 
        'hors_admin' AS source,
        sh.id,
        sh.etudiant_id,
        sh.entreprise_id,
        sh.type_stage,
        sh.statut,
        NULL AS date_debut,
        NULL AS date_fin,
        NULL AS enseignant_id,
        sh.description,
        sh.note_moyenne,
        sh.notes_publication,
        sh.entreprise_nom,
        sh.cv_url,
        sh.matricule,
        sh.type_demande,
        sh.est_rattrapage,
        sh.date_demande AS date_creation
    FROM stages_hors_admin sh
    WHERE sh.etudiant_id = ?
    ORDER BY date_creation DESC
    LIMIT 1
";
$stmt = $db->prepare($sql);
$stmt->execute([$etudiant_id, $etudiant_id]);
$derniere_demande = $stmt->fetch();
$demande = $derniere_demande ?: null;

// Récupérer les dates et les notes si une demande existe
$dates = ['date_debut' => null, 'date_fin' => null];
$notes_stage = [];
$stage_admin_id = null;
if ($demande) {
    // Pour un stage admin, l'ID est direct
    if ($demande['source'] === 'admin') {
        $stage_admin_id = $demande['id'];
        $dates['date_debut'] = $demande['date_debut'];
        $dates['date_fin'] = $demande['date_fin'];
    } else {
        // Pour un stage hors_admin, on cherche le stage_admin correspondant via l'étudiant et le type
        $stmt = $db->prepare("SELECT id, date_debut, date_fin FROM stages_admin WHERE etudiant_id = ? AND type_stage = ? AND statut = 'valide' ORDER BY (SELECT COUNT(*) FROM notes_stage ns WHERE ns.stage_admin_id = stages_admin.id) DESC, id DESC");
        $stmt->execute([$demande['etudiant_id'], $demande['type_stage']]);
        $stage_admin = $stmt->fetch();
        if ($stage_admin) {
            $stage_admin_id = $stage_admin['id'];
            $dates['date_debut'] = $stage_admin['date_debut'];
            $dates['date_fin'] = $stage_admin['date_fin'];
        }
    }

    // Récupérer les notes si un stage_admin existe
    if ($stage_admin_id) {
        $stmt = $db->prepare("SELECT * FROM notes_stage WHERE stage_admin_id = ? ORDER BY date_ajout DESC");
        $stmt->execute([$stage_admin_id]);
        $notes_stage = $stmt->fetchAll();
    }
}

function getTypeDeclarationLabel($source, $type_demande, $est_rattrapage) {
    if ($source === 'admin') return 'Attribué par l\'administration';
    if ($est_rattrapage) return 'Rattrapage S4';
    if ($type_demande === 'recherche') return 'Recherche (plateforme)';
    if ($type_demande === 'trouve') return 'Trouvé hors administration';
    return '—';
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Stages — Étudiant</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* ===== STYLES (identiques à la version précédente) ===== */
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
          box-shadow: 0 2px 6px rgba(45,179,74,0.3);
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
          display: flex;
          align-items: center;
          justify-content: space-between;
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
          transition: box-shadow 0.3s ease, transform 0.2s ease;
        }
        .card:hover { box-shadow: var(--shadow-lg); }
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
          display: inline-flex;
          align-items: center;
          padding: 4px 12px;
          border-radius: 20px;
          font-size: 11px;
          font-weight: 600;
          letter-spacing: 0.3px;
          text-transform: capitalize;
        }
        .badge-success { background: linear-gradient(135deg, #10b981, #059669); color: white; }
        .badge-warning { background: linear-gradient(135deg, #f59e0b, #d97706); color: white; }
        .badge-danger { background: linear-gradient(135deg, #ef4444, #dc2626); color: white; }
        .badge-info { background: linear-gradient(135deg, #3b82f6, #2563eb); color: white; }
        .badge-secondary { background: #6c757d; color: white; }
        .badge-rattrapage { background: #8b5cf6; color: white; }

        .btn {
          display: inline-flex;
          align-items: center; gap: 5px;
          padding: 8px 18px;
          border-radius: 8px;
          border: none;
          cursor: pointer;
          font-size: 13px;
          font-weight: 600;
          transition: all 0.3s ease;
          text-decoration: none;
          letter-spacing: 0.3px;
        }
        .btn:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(0,0,0,0.15); }
        .btn:active { transform: scale(0.96); }
        .btn-green { background: linear-gradient(135deg, #10b981, #059669); color: white; }
        .btn-green:hover { background: linear-gradient(135deg, #059669, #047857); }
        .btn-primary { background: linear-gradient(135deg, #3b82f6, #2563eb); color: white; }
        .btn-primary:hover { background: linear-gradient(135deg, #2563eb, #1d4ed8); }
        .btn-warning { background: linear-gradient(135deg, #f59e0b, #d97706); color: white; }
        .btn-warning:hover { background: linear-gradient(135deg, #d97706, #b45309); color: white; }
        .btn-danger { background: linear-gradient(135deg, #ef4444, #dc2626); color: white; }
        .btn-danger:hover { background: linear-gradient(135deg, #dc2626, #b91c1c); }
        .btn-sm { padding: 4px 12px; font-size: 11px; }
        .btn:disabled { opacity: 0.6; cursor: not-allowed; transform: none !important; }

        .alert { padding: 12px 16px; border-radius: 12px; margin-bottom: 20px; font-size: 13px; }
        .alert-success { background: #d1fae5; color: #065f46; border: 1px solid #a7f3d0; }
        .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }

        .actions-row { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 10px; }

        .modal {
          display: none;
          position: fixed;
          inset: 0;
          background: rgba(0,0,0,.55);
          z-index: 2000;
          justify-content: center;
          align-items: center;
        }
        .modal.show { display: flex; animation: fadeInModal 0.3s ease; }
        @keyframes fadeInModal {
          from { opacity: 0; transform: scale(0.95); }
          to { opacity: 1; transform: scale(1); }
        }
        .modal-box {
          background: var(--surface);
          border-radius: 16px;
          border-top: 5px solid var(--green-main);
          box-shadow: 0 20px 60px rgba(0,0,0,0.3);
          width: 90%;
          max-width: 560px;
          max-height: 85vh;
          overflow-y: auto;
        }
        .modal-header {
          padding: 18px 20px;
          border-bottom: 1px solid var(--border);
          display: flex;
          justify-content: space-between;
          align-items: center;
        }
        .modal-title { font-size: 17px; font-weight: 700; }
        .modal-close { background: none; border: none; font-size: 22px; cursor: pointer; color: var(--text-muted); }
        .modal-body { padding: 20px; }

        .form-group { margin-bottom: 14px; }
        .form-group label { display: block; margin-bottom: 5px; font-size: 13px; font-weight: 600; color: var(--text-sec); }
        .form-group input, .form-group select {
          width: 100%;
          padding: 10px 12px;
          border: 2px solid var(--border);
          border-radius: var(--radius-sm);
          background: var(--bg);
          color: var(--text);
          font-family: inherit;
          transition: border-color 0.3s, box-shadow 0.3s;
        }
        .form-group input:focus, .form-group select:focus {
          outline: none;
          border-color: var(--green-main);
          box-shadow: 0 0 0 3px rgba(45,179,74,0.15);
        }
        .form-group input:disabled, .form-group select:disabled {
          opacity: 0.7;
          cursor: not-allowed;
        }

        .suivi-item {
          display: flex;
          justify-content: space-between;
          padding: 12px 0;
          border-bottom: 1px solid var(--border);
        }
        .suivi-item:last-child { border-bottom: none; }
        .suivi-label { font-weight: 600; color: var(--text-sec); }
        .suivi-value { font-weight: 500; }

        .note-item {
          border-left: 4px solid var(--blue-main);
          padding: 10px;
          margin-bottom: 10px;
          background: var(--bg);
          border-radius: 6px;
        }
        .note-item.entreprise { border-left-color: var(--green-main); }

        @media (max-width: 768px) {
          .sidebar { transform: translateX(-100%); }
          .sidebar.mobile-open { transform: translateX(0); }
          .main-content { margin-left: 0; }
          .page-inner { padding: 12px; }
          .actions-row { flex-direction: column; }
          .actions-row .btn { width: 100%; justify-content: center; }
        }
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
  <div class="sidebar-header"><div class="sb-brand"><img src="logo.png" alt="Logo SupNum" class="sb-logo"><div class="sb-brand-text"><div class="sidebar-logo-title">Sup<span>Num</span> <small class="sb-gpis">GPIS</small></div><div class="sidebar-logo-sub">Institut Supérieur du Numérique</div></div></div></div>
  <div class="profile-section">
    <div style="width:44px;height:44px;border-radius:50%;background:white;display:flex;align-items:center;justify-content:center;font-size:20px;font-weight:700;color:var(--blue-dark);">E</div>
    <div class="sidebar-text">
      <div class="profile-name"><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Étudiant') ?></div>
      <?= ie_ligne($db) ?>
      <div class="profile-role"><?= htmlspecialchars($niveau_etudiant) ?> — Étudiant</div>
    </div>
  </div>
  <?php require_once __DIR__ . '/../config/etudiant_menu.php'; etudiant_menu('stages.php'); ?>
</div>

<!-- MAIN CONTENT -->
<div class="main-content" id="mainContent">
  <nav class="navbar">
    <div class="navbar-left"><button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button><div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Mes stages</span></div></div></div>
    <div class="navbar-right">
      <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
      <div class="user-info"><span><?= htmlspecialchars(ie_nom($db)) ?></span></div>
    </div>
  </nav>

  <div class="page-inner">
    <div class="page-title">Mes stages</div>

    <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <!-- Bloc de suivi unique -->
    <div class="card">
      <div class="card-header"><span class="card-title"> Suivi de ma demande de stage</span></div>
      <?php if ($demande): ?>
        <?php
        $type_declaration = getTypeDeclarationLabel($demande['source'], $demande['type_demande'], $demande['est_rattrapage']);
        $type_stage = $demande['type_stage'] ?? '—';
        $statut = $demande['statut'] ?? '—';
        if ($demande['source'] === 'admin') {
            $nom_entreprise = $db->query("SELECT nom_entreprise FROM entreprises WHERE id = " . intval($demande['entreprise_id']))->fetchColumn();
            $nom_entreprise = $nom_entreprise ?: '—';
        } elseif (!empty($demande['entreprise_id'])) {
            // Stage en recherche : l'entreprise qui a choisi l'étudiant s'affiche automatiquement
            $nom_entreprise = $db->query("SELECT nom_entreprise FROM entreprises WHERE id = " . intval($demande['entreprise_id']))->fetchColumn() ?: '—';
        } elseif (($demande['type_demande'] ?? '') === 'recherche') {
            $nom_entreprise = 'En attente du choix d\'une entreprise';
        } else {
            $nom_entreprise = $demande['entreprise_nom'] ?? '—';
        }
        ?>
        <div class="suivi-item">
          <span class="suivi-label">Type de déclaration</span>
          <span class="suivi-value"><?= htmlspecialchars($type_declaration) ?></span>
        </div>
        <div class="suivi-item">
          <span class="suivi-label">Type de stage</span>
          <span class="suivi-value"><?= htmlspecialchars($type_stage) ?></span>
        </div>
        <div class="suivi-item">
          <span class="suivi-label">Statut</span>
          <span class="suivi-value">
            <?php
            $badge_class = 'badge-secondary';
            if ($statut === 'en_attente' || $statut === 'rattrapage_en_attente') $badge_class = 'badge-warning';
            elseif ($statut === 'publie') $badge_class = 'badge-info';
            elseif ($statut === 'valide') $badge_class = 'badge-success';
            elseif ($statut === 'rejete') $badge_class = 'badge-danger';
            ?>
            <span class="badge <?= $badge_class ?>"><?= htmlspecialchars($statut) ?></span>
          </span>
        </div>
        <div class="suivi-item">
          <span class="suivi-label">Entreprise</span>
          <span class="suivi-value"><?= htmlspecialchars($nom_entreprise) ?></span>
        </div>
        <!-- ===== AFFICHAGE DES DATES ===== -->
        <div class="suivi-item">
          <span class="suivi-label">Date de début</span>
          <span class="suivi-value"><?= $dates['date_debut'] ? date('d/m/Y', strtotime($dates['date_debut'])) : 'Non définie' ?></span>
        </div>
        <div class="suivi-item">
          <span class="suivi-label">Date de fin</span>
          <span class="suivi-value"><?= $dates['date_fin'] ? date('d/m/Y', strtotime($dates['date_fin'])) : 'Non définie' ?></span>
        </div>

        <!-- ===== AFFICHAGE DES NOTES (conditionnel) ===== -->
        <div style="margin-top:20px; border-top:1px solid var(--border); padding-top:15px;">
            <h4 style="margin-bottom:10px;"> Notes du stage</h4>
            <?php
            // Notes visibles dès qu'une des fiches du même stage (recherche ou administré) est publiée
            $notes_publiees = ($demande['notes_publication'] == 1);
            if (!$notes_publiees) {
                $qp = $db->prepare("SELECT (SELECT COUNT(*) FROM stages_admin WHERE etudiant_id = ? AND type_stage = ? AND notes_publication = 1) + (SELECT COUNT(*) FROM stages_hors_admin WHERE etudiant_id = ? AND type_stage = ? AND notes_publication = 1)");
                $qp->execute([$demande['etudiant_id'], $demande['type_stage'], $demande['etudiant_id'], $demande['type_stage']]);
                $notes_publiees = ((int)$qp->fetchColumn() > 0);
            }
            ?>
            <?php if ($notes_publiees): ?>
                <?php
                // Récupérer les notes selon la source
                if ($demande['source'] === 'admin') {
                    $notes = $db->prepare("SELECT type, note, commentaire FROM notes_stage WHERE stage_admin_id = ?");
                    $notes->execute([$demande['id']]);
                } else {
                    // Pour un stage hors admin, on utilise le stage_admin_id s'il existe
                    $stage_admin_id = $demande['stage_admin_id'] ?? $stage_admin_id;
                    if ($stage_admin_id) {
                        $notes = $db->prepare("SELECT type, note, commentaire FROM notes_stage WHERE stage_admin_id = ?");
                        $notes->execute([$stage_admin_id]);
                    } else {
                        $notes = $db->prepare("SELECT type, note, commentaire FROM notes_stage WHERE stage_hors_admin_id = ?");
                        $notes->execute([$demande['id']]);
                    }
                }
                $notes_data = [];
                while ($n = $notes->fetch()) {
                    $notes_data[$n['type']] = ['note' => $n['note'], 'commentaire' => $n['commentaire']];
                }
                $tech = $notes_data['technique']['note'] ?? null;
                $comp = $notes_data['comportement']['note'] ?? null;
                $ens = $notes_data['enseignant']['note'] ?? null;
                $jur = $notes_data['jury']['note'] ?? null;
                if ($jur === null && ($demande['source'] ?? '') === 'hors_admin' && !empty($stage_admin_id)) {
                    $qj = $db->prepare("SELECT note FROM notes_stage WHERE stage_admin_id = ? AND type = 'jury'");
                    $qj->execute([$stage_admin_id]);
                    $jr = $qj->fetchColumn();
                    $jur = ($jr !== false && $jr !== null) ? $jr : null;
                }
                ?>
                <div class="suivi-item">
                    <span class="suivi-label">Note du jury de stage</span>
                    <span class="suivi-value" style="font-weight:700;color:var(--green-main);"><?= $jur !== null ? $jur . '/20' : 'Non évaluée' ?></span>
                </div>
                <?php $notes_stage = array_values(array_filter($notes_stage, fn($n) => !in_array($n['type'], ['technique','comportement','enseignant','jury'], true))); ?>
                <?php if (!empty($notes_stage)): ?>
                <div style="margin-top:20px; border-top:1px solid var(--border); padding-top:15px;">
                    <h4 style="margin-bottom:10px;"> Évaluations du stage</h4>
                    <?php foreach ($notes_stage as $note): if (in_array($note['type'], ['technique','comportement','enseignant','jury'], true)) continue; ?>
                    <div class="note-item <?= $note['type'] === 'entreprise' ? 'entreprise' : '' ?>">
                        <div style="display:flex; justify-content:space-between;">
                            <strong><?= ucfirst($note['type']) ?></strong>
                            <span style="font-size:12px; color:var(--text-muted);"><?= date('d/m/Y H:i', strtotime($note['date_ajout'])) ?></span>
                        </div>
                        <?php if ($note['note'] !== null): ?>
                        <div>Note : <?= $note['note'] ?> / 20</div>
                        <?php endif; ?>
                        <?php if ($note['commentaire']): ?>
                        <div style="margin-top:5px;"><?= nl2br(htmlspecialchars($note['commentaire'])) ?></div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            <?php else: ?>
                <p style="color:var(--text-muted); font-style:italic;">Les notes ne sont pas encore publiées par l'administration.</p>
            <?php endif; ?>
        </div>
      <?php else: ?>
        <p style="text-align:center;padding:20px;color:var(--text-muted);">Aucune demande de stage n'a encore été soumise.</p>
      <?php endif; ?>
    </div>

    <!-- Boutons d'action -->
    <?php if ((!$has_demande || !$has_rattrapage) && in_array($niveau_etudiant, ['S4', 'S6'])): ?>
      <div class="card">
        <div class="card-header"><span class="card-title"> Actions</span></div>
        <p style="font-size:13px;color:var(--text-muted);margin-bottom:12px;"><i class="fas fa-calendar-alt"></i> Période de déclaration du stage <?= htmlspecialchars($type_niveau) ?> : <b><?= htmlspecialchars(cs_texte_periode($db, $type_niveau)) ?></b></p>
        <?php if ($has_demande): ?><div style="background:#dcfce7;color:#166534;padding:10px 14px;border-radius:8px;margin-bottom:12px;font-size:13px;"><i class="fas fa-check"></i> Votre stage <?= htmlspecialchars($type_niveau) ?> est déjà déclaré.</div>
        <?php elseif ($collecte_msg): ?><div style="background:#fef3c7;color:#92400e;padding:10px 14px;border-radius:8px;margin-bottom:12px;font-size:13px;"><i class="fas fa-lock"></i> <?= htmlspecialchars($collecte_msg) ?></div><?php endif; ?>
        <div class="actions-row">
          <?php if (!$collecte_msg && !$has_demande): ?>
          <button class="btn btn-green" onclick="openModal('recherche')"><i class="fas fa-search"></i> Déclarer un stage (recherche)</button>
          <button class="btn btn-primary" onclick="openModal('trouve')"><i class="fas fa-briefcase"></i> Déclarer un stage hors admin</button>
          <?php endif; ?>
          <?php if (!$collecte_msg_s4 && !$has_rattrapage): ?>
          <button class="btn btn-warning" onclick="openModal('rattrapage')"><i class="fas fa-exclamation-triangle"></i> Rattrapage S4</button>
          <?php elseif ($collecte_msg_s4 && $type_niveau !== 'S4'): ?>
          <span style="font-size:12px;color:var(--text-muted);"><i class="fas fa-lock"></i> Rattrapage S4 : <?= htmlspecialchars($collecte_msg_s4) ?></span>
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>
  </div>
</div>

<!-- MODALE -->
<div class="modal" id="modal">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="modal-title" id="modalTitle"><i class="fas fa-plus-circle"></i> Déclarer un stage</h3>
      <button class="modal-close" onclick="closeModal()">&times;</button>
    </div>
    <div class="modal-body">
      <form method="POST" action="" id="stageForm">
        <input type="hidden" name="action" id="formAction" value="ajouter_hors_admin">

        <div class="form-group">
          <label>Matricule (automatique)</label>
          <input type="text" name="matricule" id="matriculeInput" value="<?= htmlspecialchars($matricule_etudiant) ?>" readonly disabled>
        </div>

        <div class="form-group" id="entrepriseGroup" style="display:none;">
          <label>Nom de l'entreprise *</label>
          <input type="text" name="entreprise_nom" id="entrepriseNom" placeholder="Nom de l'entreprise">
        </div>

        <div class="form-group" id="typeStageGroup">
          <label>Type de stage (automatique)</label>
          <input type="text" name="type_stage_display" id="typeStageDisplay" value="<?php 
            if (in_array($niveau_etudiant, ['S4', 'S6'])) {
                echo ($niveau_etudiant === 'S4') ? 'S4' : 'S6';
            } else { echo '—'; }
          ?>" readonly disabled>
          <input type="hidden" name="type_stage" id="typeStageHidden" value="<?php 
            if (in_array($niveau_etudiant, ['S4', 'S6'])) {
                echo ($niveau_etudiant === 'S4') ? 'S4' : 'S6';
            } else { echo ''; }
          ?>">
        </div>

        <div class="form-group">
          <label>Lien CV (Google Drive) *</label>
          <input type="url" name="cv_url" id="cvUrl" placeholder="https://drive.google.com/..." required>
        </div>

        <div id="rattrapageInfo" style="display:none;background:#fef3c7;padding:12px;border-radius:8px;margin-bottom:15px;color:#92400e;">
          <i class="fas fa-exclamation-triangle"></i>
          <strong>Rattrapage S4 :</strong> Votre demande sera étudiée par l'administration.
        </div>

        <button type="submit" class="btn btn-green" style="width:100%;" id="submitBtn">
          <i class="fas fa-paper-plane"></i> <span id="submitText">Déclarer le stage</span>
        </button>
      </form>
    </div>
  </div>
</div>

<script>
function openModal(type) {
    var modal = document.getElementById('modal');
    var title = document.getElementById('modalTitle');
    var formAction = document.getElementById('formAction');
    var entrepriseGroup = document.getElementById('entrepriseGroup');
    var typeStageGroup = document.getElementById('typeStageGroup');
    var rattrapageInfo = document.getElementById('rattrapageInfo');
    var submitText = document.getElementById('submitText');
    var submitBtn = document.getElementById('submitBtn');
    var entrepriseNom = document.getElementById('entrepriseNom');
    var cvUrl = document.getElementById('cvUrl');

    entrepriseNom.value = '';
    cvUrl.value = '';
    entrepriseGroup.style.display = 'none';
    typeStageGroup.style.display = 'block';
    rattrapageInfo.style.display = 'none';
    entrepriseNom.required = false;

    if (type === 'recherche') {
        title.innerHTML = '<i class="fas fa-search"></i> Déclarer un stage (recherche)';
        formAction.value = 'ajouter_hors_admin';
        submitText.textContent = 'Envoyer la demande';
        submitBtn.className = 'btn btn-green';
    }
    else if (type === 'trouve') {
        title.innerHTML = '<i class="fas fa-briefcase"></i> Déclarer un stage hors administration';
        formAction.value = 'ajouter_hors_admin_trouve';
        submitText.textContent = 'Déclarer ce stage';
        submitBtn.className = 'btn btn-primary';
        entrepriseGroup.style.display = 'block';
        entrepriseNom.required = true;
    }
    else if (type === 'rattrapage') {
        title.innerHTML = '<i class="fas fa-exclamation-triangle" style="color:#f59e0b;"></i> Rattrapage S4';
        formAction.value = 'rattrapage_s4';
        submitText.textContent = 'Soumettre la demande de rattrapage';
        submitBtn.className = 'btn btn-warning';
        rattrapageInfo.style.display = 'block';
        typeStageGroup.style.display = 'none';
        entrepriseNom.required = false;
    }

    modal.classList.add('show');
}

function closeModal() {
    document.getElementById('modal').classList.remove('show');
}

document.getElementById('modal').addEventListener('click', function(e) {
    if (e.target === this) closeModal();
});

document.getElementById('toggleBtn').addEventListener('click', function() {
    document.getElementById('sidebar').classList.toggle('collapsed');
    document.getElementById('mainContent').classList.toggle('expanded');
});

var themeBtn = document.getElementById('themeBtn');
var savedTheme = localStorage.getItem('supnum_theme');
if (savedTheme === 'dark') {
    document.documentElement.setAttribute('data-theme', 'dark');
    themeBtn.innerHTML = '<i class="fas fa-sun"></i>';
}
themeBtn.addEventListener('click', function() {
    var dark = document.documentElement.getAttribute('data-theme') === 'dark';
    if (dark) {
        document.documentElement.removeAttribute('data-theme');
        localStorage.setItem('supnum_theme', 'light');
        themeBtn.innerHTML = '<i class="fas fa-moon"></i>';
    } else {
        document.documentElement.setAttribute('data-theme', 'dark');
        localStorage.setItem('supnum_theme', 'dark');
        themeBtn.innerHTML = '<i class="fas fa-sun"></i>';
    }
});
</script>
<script src="../assets/responsive.js"></script>
</body>
</html>