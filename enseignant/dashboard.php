<?php
session_start();
require_once '../config/database.php';

// Vérification des droits
if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'enseignant') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
// Suivi des équipes : rappels de réunion, jalons dépassés, alertes d'inactivité
try { require_once __DIR__ . '/../config/suivi.php'; suivi_taches($db); } catch (Throwable $e) { /* ne bloque jamais le tableau de bord */ }
require_once __DIR__ . '/../config/jury.php';
$est_jury = est_jury($db, (int)$_SESSION['user_id']);

// Récupérer l'ID de l'enseignant connecté
$stmt = $db->prepare("SELECT id FROM enseignants WHERE utilisateur_id = ?");
$stmt->execute([$_SESSION['user_id']]);
$enseignant_id = $stmt->fetchColumn();

if (!$enseignant_id) {
    die("Profil enseignant incomplet. Veuillez contacter l'administrateur.");
}

// Messages de la plateforme (ex. « Vous êtes nommé membre du jury ») : garder (marquer lu) ou supprimer
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $uid = (int)$_SESSION['user_id'];
    $act = $_POST['action'] ?? '';
    $nid = (int)($_POST['id'] ?? 0);
    if ($act === 'lire_notifs') {                       // tout garder (marquer comme lu)
        $db->prepare("UPDATE notifications SET lu = 1 WHERE utilisateur_id = ?")->execute([$uid]);
    } elseif ($act === 'garder_notif' && $nid) {        // garder un message
        $db->prepare("UPDATE notifications SET lu = 1 WHERE id = ? AND utilisateur_id = ?")->execute([$nid, $uid]);
    } elseif ($act === 'supprimer_notif' && $nid) {     // corbeille : supprimer un message
        $db->prepare("DELETE FROM notifications WHERE id = ? AND utilisateur_id = ?")->execute([$nid, $uid]);
    } elseif ($act === 'vider_notifs') {                // vider tous les messages
        $db->prepare("DELETE FROM notifications WHERE utilisateur_id = ?")->execute([$uid]);
    }
    header('Location: dashboard.php#messages');
    exit;
}
$st_notif = $db->prepare("SELECT id, titre, message, lu, date_creation FROM notifications WHERE utilisateur_id = ? ORDER BY id DESC LIMIT 20");
$st_notif->execute([$_SESSION['user_id']]);
$messages = $st_notif->fetchAll();
$nb_non_lus = count(array_filter($messages, fn($m) => !$m['lu']));

// ============================================================
// STATISTIQUES
// ============================================================
$stmt = $db->prepare("SELECT COUNT(*) FROM demandes_encadrement WHERE enseignant_id = ? AND statut = 'en_attente'");
$stmt->execute([$enseignant_id]);
$nb_demandes_attente = $stmt->fetchColumn();

$stmt = $db->prepare("SELECT COUNT(*) FROM stages_admin WHERE enseignant_id = ?");
$stmt->execute([$enseignant_id]);
$nb_stages_encadres = $stmt->fetchColumn();

$stmt = $db->prepare("SELECT COUNT(*) FROM notes_groupes WHERE enseignant_id = ? AND statut = 'brouillon'");
$stmt->execute([$enseignant_id]);
$nb_notes_brouillon = $stmt->fetchColumn();

// ============================================================
// HISTORIQUE PERSONNALISÉ
// ============================================================

// 1. Mes notes en brouillon
$notes_brouillon = $db->prepare("
    SELECT n.id, n.note1, n.note2, n.note3, n.note4, n.statut, n.date_saisie,
           eq.nom as equipe_nom, p.titre as projet_titre
    FROM notes_groupes n
    JOIN equipes eq ON n.equipe_id = eq.id
    JOIN projets p ON n.projet_id = p.id
    WHERE n.enseignant_id = ? AND n.statut = 'brouillon'
    ORDER BY n.date_saisie DESC
    LIMIT 5
");
$notes_brouillon->execute([$enseignant_id]);
$notes_brouillon = $notes_brouillon->fetchAll();

// 2. Mes notes soumises (à valider)
$notes_soumises = $db->prepare("
    SELECT n.id, n.note1, n.note2, n.note3, n.note4, n.statut, n.date_saisie,
           eq.nom as equipe_nom, p.titre as projet_titre
    FROM notes_groupes n
    JOIN equipes eq ON n.equipe_id = eq.id
    JOIN projets p ON n.projet_id = p.id
    WHERE n.enseignant_id = ? AND n.statut = 'soumis'
    ORDER BY n.date_saisie DESC
    LIMIT 5
");
$notes_soumises->execute([$enseignant_id]);
$notes_soumises = $notes_soumises->fetchAll();

// 3. Dernières demandes d'encadrement
$demandes_recentes = $db->prepare("
    SELECT de.id, de.date_demande, s.type_stage,
           u.nom AS etudiant_nom, u.prenom AS etudiant_prenom, et.matricule
    FROM demandes_encadrement de
    JOIN stages_admin s ON de.stage_admin_id = s.id
    JOIN etudiants et ON s.etudiant_id = et.id
    JOIN utilisateurs u ON et.utilisateur_id = u.id
    WHERE de.enseignant_id = ? AND de.statut = 'en_attente'
    ORDER BY de.date_demande DESC
    LIMIT 5
");
$demandes_recentes->execute([$enseignant_id]);
$demandes_recentes = $demandes_recentes->fetchAll();

// 4. Mes projets proposés
require_once __DIR__ . '/../config/co_encadrants.php';
$mes_projets = $db->prepare("
    SELECT id, titre, statut, date_proposition
    FROM projets
    WHERE " . ce_condition($db, (int)$enseignant_id, 'projets') . "
    ORDER BY date_proposition DESC
    LIMIT 5
");
$mes_projets->execute();
$mes_projets = $mes_projets->fetchAll();

?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tableau de bord — Enseignant</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* ===== STYLES (reprise) ===== */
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
        .page-title { font-size:22px; font-weight:700; color:var(--text); margin-bottom:22px; }
        .stats-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(160px,1fr)); gap:16px; margin-bottom:22px; }
        .stat-card { background:var(--surface); border:1px solid var(--border); border-top:3px solid var(--green-main); border-radius:var(--radius); padding:16px; cursor:pointer; transition:all .2s; text-align:center; }
        .stat-card:hover { transform:translateY(-3px); box-shadow:var(--shadow-lg); }
        .stat-icon { font-size:24px; margin-bottom:8px; color:var(--blue-main); }
        .stat-value { font-size:28px; font-weight:700; color:var(--blue-main); }
        .stat-label { font-size:12px; color:var(--text-muted); }
        .card { background:var(--surface); border:1px solid var(--border); border-radius:var(--radius); padding:20px; margin-bottom:18px; }
        .card-header { display:flex; justify-content:space-between; align-items:center; margin-bottom:16px; padding-bottom:12px; border-bottom:2px solid var(--border); }
        .card-title { font-size:16px; font-weight:700; color:var(--text); }
        .table-wrap { overflow-x:auto; }
        table { width:100%; border-collapse:collapse; font-size:14px; }
        thead th { background:var(--blue-main); color:white; padding:10px 12px; text-align:left; font-size:12px; font-weight:600; }
        td { padding:10px 12px; border-bottom:1px solid var(--border); }
        tr:hover td { background:var(--blue-light); }
        .badge { display:inline-flex; align-items:center; padding:2px 10px; border-radius:20px; font-size:11px; font-weight:600; }
        .badge-success { background:#d1fae5; color:#065f46; }
        .badge-warning { background:#fef3c7; color:#92400e; }
        .badge-danger { background:#fee2e2; color:#991b1b; }
        .badge-info { background:#dbeafe; color:#1e40af; }
        .badge-publie { background:#10b981; color:white; }
        .btn { display:inline-flex; align-items:center; gap:5px; padding:5px 12px; border-radius:var(--radius-sm); border:none; cursor:pointer; font-size:12px; font-weight:600; transition:all .2s; text-decoration:none; }
        .btn-primary { background:var(--blue-main); color:white; }
        .btn-primary:hover { background:var(--blue-dark); }
        .btn-sm { padding:4px 10px; font-size:11px; }
        @media (max-width:768px) { .sidebar { transform:translateX(-100%); } .sidebar.mobile-open { transform:translateX(0); } .main-content { margin-left:0; } .page-inner { padding:16px; } .hero { padding:36px 22px 28px; } .msg { flex-direction:column; } .stats-grid { grid-template-columns:repeat(2,1fr); gap:10px; } }

        /* ===== Tableau de bord stylé (comme l'étudiant) ===== */
        .hero { position:relative; overflow:hidden; background:linear-gradient(135deg,#0d2461 0%,#1a3a8f 55%,#1f8f45 100%); border-radius:22px; padding:56px 44px 44px; margin-bottom:26px; color:#fff; box-shadow:var(--shadow-lg); animation:riseIn .7s ease both; }
        .hero-blob { position:absolute; border-radius:50%; filter:blur(2px); opacity:.18; background:#fff; pointer-events:none; transition:transform .2s ease-out; }
        .hero-blob-1 { width:280px; height:280px; top:-90px; right:-60px; animation:floatY 7s ease-in-out infinite; }
        .hero-blob-2 { width:180px; height:180px; bottom:-70px; left:30%; animation:floatY 9s ease-in-out infinite reverse; }
        .hero-inner { position:relative; z-index:1; }
        .hero-greet { font-size:15px; letter-spacing:2px; text-transform:uppercase; opacity:.85; margin-bottom:10px; }
        .hero-title { font-size:clamp(34px,6vw,64px); font-weight:800; line-height:1.1; margin-bottom:14px; }
        .hero-name { background:linear-gradient(90deg,#fff,#b9f3c9); -webkit-background-clip:text; background-clip:text; color:transparent; }
        .hero-wave { display:inline-block; transform-origin:70% 70%; animation:wave 2.4s ease-in-out infinite; }
        .hero-sub { font-size:18px; opacity:.9; max-width:640px; margin-bottom:24px; }
        .hero-chips { display:flex; flex-wrap:wrap; gap:10px; margin-bottom:20px; }
        .hero-chip { background:rgba(255,255,255,.16); border:1px solid rgba(255,255,255,.28); padding:7px 16px; border-radius:999px; font-size:13px; backdrop-filter:blur(6px); }
        .hero-clock { font-size:14px; opacity:.85; }
        .quick-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:18px; margin-bottom:22px; }
        .quick-card { position:relative; display:block; text-decoration:none; color:var(--text); background:var(--surface); border:1px solid var(--border); border-radius:18px; padding:24px; overflow:hidden; transition:transform .25s, box-shadow .25s; animation:riseIn .7s ease both; }
        .quick-card::before { content:""; position:absolute; inset:0; pointer-events:none; opacity:0; transition:opacity .25s; background:radial-gradient(260px circle at var(--mx,50%) var(--my,50%), rgba(31,143,69,.18), transparent 60%); }
        .quick-card:hover { transform:translateY(-6px); box-shadow:var(--shadow-lg); }
        .quick-card:hover::before { opacity:1; }
        .quick-icon { width:48px; height:48px; border-radius:14px; display:flex; align-items:center; justify-content:center; font-size:20px; color:#fff; background:linear-gradient(135deg,var(--blue-main),var(--green-main)); margin-bottom:14px; }
        .quick-title { font-size:17px; font-weight:700; margin-bottom:4px; }
        .quick-desc { font-size:13px; color:var(--text-muted); margin-bottom:12px; }
        .quick-go { font-size:13px; font-weight:600; color:var(--green-main); }
        .quick-badge { position:absolute; top:16px; right:16px; background:var(--green-main); color:#fff; font-size:12px; font-weight:700; border-radius:999px; padding:3px 11px; }
        @keyframes riseIn { from { opacity:0; transform:translateY(18px);} to { opacity:1; transform:none;} }
        @keyframes floatY { 0%,100% { transform:translateY(0);} 50% { transform:translateY(-22px);} }
        @keyframes wave { 0%,60%,100% { transform:rotate(0);} 10%,30% { transform:rotate(16deg);} 20%,40% { transform:rotate(-10deg);} 50% { transform:rotate(8deg);} }
        @media (prefers-reduced-motion: reduce) { .hero,.quick-card,.hero-blob,.hero-wave { animation:none !important; } }
        .msg-card { border-left:6px solid #7c3aed; }
        .msg { display:flex; gap:14px; align-items:flex-start; justify-content:space-between; padding:14px 16px; border:1px solid var(--border); border-radius:12px; margin-bottom:10px; background:var(--surface); transition:transform .2s, box-shadow .2s; }
        .msg:hover { transform:translateX(3px); box-shadow:var(--shadow); }
        .msg.nonlu { background:rgba(124,58,237,.09); border-color:#c4b5fd; border-left:5px solid #7c3aed; }
        .msg-titre { font-size:16px; font-weight:700; display:flex; flex-wrap:wrap; gap:8px; align-items:center; }
        .msg-texte { font-size:13px; margin-top:3px; }
        .msg-date { font-size:11px; color:var(--text-muted); margin-top:4px; }
        .msg-actions { display:flex; gap:6px; flex-shrink:0; }
        .btn-ghost { background:var(--bg); color:var(--text-sec); border:1px solid var(--border); }
        .btn-ghost:hover { background:var(--blue-light); }
        .btn-trash { background:#fee2e2; color:#991b1b; border:1px solid #fecaca; }
        .btn-trash:hover { background:#ef4444; color:#fff; }
        .btn-green { background:var(--green-main); color:#fff; }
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
        <a href="dashboard.php" class="menu-item active"><i class="fas fa-tachometer-alt"></i><span>Tableau de bord</span></a>
        <a href="projets.php" class="menu-item"><i class="fas fa-project-diagram"></i><span>Mes projets</span></a>
        <a href="equipes.php" class="menu-item"><i class="fas fa-users"></i><span>Équipes</span></a>
        <a href="projets_partenaires.php" class="menu-item"><i class="fas fa-handshake"></i><span>Projets partenaires</span></a>
        <a href="avancement.php" class="menu-item"><i class="fas fa-clipboard-list"></i><span>Suivi des équipes</span></a>
        <a href="declaration.php" class="menu-item"><i class="fas fa-flag-checkered"></i><span>Déclaration soutenance</span></a>
        <a href="emploi_du_temps.php" class="menu-item"><i class="fas fa-calendar-alt"></i><span>Emploi du temps</span></a>
        <a href="stages.php" class="menu-item"><i class="fas fa-briefcase"></i><span>Stages</span>
            <?php if ($nb_demandes_attente > 0): ?>
                <span class="menu-badge"><?= $nb_demandes_attente ?></span>
            <?php endif; ?>
        </a>
        <?php if (!empty($est_jury)): ?>
        <a href="notes.php" class="menu-item"><i class="fas fa-pen"></i><span>Note du jury</span>
            <?php if ($nb_notes_brouillon > 0): ?>
                <span class="menu-badge"><?= $nb_notes_brouillon ?></span>
            <?php endif; ?>
        </a>
        <?php endif; ?>
        <?php if (est_jury_stage($db, (int)$_SESSION['user_id'])): ?><a href="notes_stage.php" class="menu-item"><i class="fas fa-user-tie"></i><span>Note jury stage</span></a><?php endif; ?>
        <div class="s-label">Compte</div>
        <a href="../logout.php" class="menu-item"><i class="fas fa-sign-out-alt"></i><span>Déconnexion</span></a>
    </div>
</div>

<!-- MAIN CONTENT -->
<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Tableau de bord</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Enseignant') ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
        <?php $prenom_affiche = trim($_SESSION['user_prenom'] ?? ''); if ($prenom_affiche === '') { $prenom_affiche = trim($_SESSION['user_nom'] ?? 'Enseignant'); } ?>
        <section class="hero" id="hero">
            <span class="hero-blob hero-blob-1"></span>
            <span class="hero-blob hero-blob-2"></span>
            <div class="hero-inner">
                <div class="hero-greet" id="heroGreet">Bienvenue</div>
                <h1 class="hero-title">Bienvenue, <span class="hero-name"><?= htmlspecialchars($prenom_affiche) ?></span> <span class="hero-wave">👋</span></h1>
                <p class="hero-sub">Ravi de vous revoir dans votre espace enseignant SupNum. Suivez vos projets, vos équipes et vos stages depuis un seul endroit.</p>
                <div class="hero-chips">
                    <span class="hero-chip"><i class="fas fa-chalkboard-teacher"></i> Enseignant</span>
                    <?php if ($est_jury): ?><span class="hero-chip"><i class="fas fa-gavel"></i> Membre du jury</span><?php endif; ?>
                    <?php if ($nb_demandes_attente > 0): ?><span class="hero-chip"><i class="fas fa-envelope"></i> <?= (int)$nb_demandes_attente ?> demande(s) en attente</span><?php endif; ?>
                    <?php if ($nb_non_lus > 0): ?><span class="hero-chip"><i class="fas fa-bell"></i> <?= (int)$nb_non_lus ?> nouveau(x) message(s)</span><?php endif; ?>
                </div>
                <div class="hero-clock"><i class="far fa-clock"></i> <span id="heroDate"></span> · <span id="heroTime"></span></div>
            </div>
        </section>

        <?= jury_bandeau($db, (int)$_SESSION['user_id']) ?>

        <?php if (($_GET['jury'] ?? '') === 'non'): ?>
            <div class="card" style="border-left:5px solid #ef4444;"><i class="fas fa-lock"></i> La rubrique « Note du jury » est réservée aux enseignants nommés membres du jury par l'administration.</div>
        <?php endif; ?>

        <div class="quick-grid">
            <a class="quick-card" href="projets.php"><div class="quick-icon"><i class="fas fa-project-diagram"></i></div><div class="quick-title">Mes projets</div><div class="quick-desc">Proposer et suivre vos projets</div><span class="quick-go">Ouvrir <i class="fas fa-arrow-right"></i></span></a>
            <a class="quick-card" href="equipes.php"><div class="quick-icon"><i class="fas fa-users"></i></div><div class="quick-title">Équipes</div><div class="quick-desc">Groupes et projets attribués</div><span class="quick-go">Ouvrir <i class="fas fa-arrow-right"></i></span></a>
            <a class="quick-card" href="stages.php"><?php if ($nb_demandes_attente > 0): ?><span class="quick-badge"><?= (int)$nb_demandes_attente ?></span><?php endif; ?><div class="quick-icon"><i class="fas fa-briefcase"></i></div><div class="quick-title">Stages</div><div class="quick-desc"><?= (int)$nb_stages_encadres ?> stage(s) encadré(s) · demandes d'encadrement</div><span class="quick-go">Ouvrir <i class="fas fa-arrow-right"></i></span></a>
            <?php if ($est_jury): ?>
            <a class="quick-card" href="notes.php"><?php if ($nb_notes_brouillon > 0): ?><span class="quick-badge"><?= (int)$nb_notes_brouillon ?></span><?php endif; ?><div class="quick-icon"><i class="fas fa-gavel"></i></div><div class="quick-title">Note du jury</div><div class="quick-desc">Noter les groupes pendant votre mandat</div><span class="quick-go">Ouvrir <i class="fas fa-arrow-right"></i></span></a>
            <?php endif; ?>
        </div>

        <?php if (!empty($messages)): ?>
        <div class="card msg-card" id="messages">
            <div class="card-header">
                <span class="card-title"><i class="fas fa-bell" style="color:#7c3aed;"></i> Messages de l'administration
                    <?php if ($nb_non_lus > 0): ?><span class="badge badge-warning" style="margin-left:6px;"><?= $nb_non_lus ?> nouveau(x)</span><?php endif; ?></span>
                <span style="display:flex;gap:8px;flex-wrap:wrap;">
                    <?php if ($nb_non_lus > 0): ?>
                    <form method="POST"><input type="hidden" name="action" value="lire_notifs"><button type="submit" class="btn btn-green btn-sm"><i class="fas fa-check-double"></i> Tout garder</button></form>
                    <?php endif; ?>
                    <form method="POST" onsubmit="return confirm('Supprimer tous les messages ?');"><input type="hidden" name="action" value="vider_notifs"><button type="submit" class="btn btn-trash btn-sm"><i class="fas fa-trash-alt"></i> Vider la corbeille</button></form>
                </span>
            </div>
            <?php foreach ($messages as $n): ?>
                <div class="msg <?= $n['lu'] ? '' : 'nonlu' ?>">
                    <div>
                        <div class="msg-titre"><?= (stripos($n['titre'], 'jury') !== false ? '⚖️ ' : '') . htmlspecialchars($n['titre']) ?>
                            <?php if (!$n['lu']): ?><span class="badge badge-warning">Nouveau</span><?php endif; ?></div>
                        <div class="msg-texte"><?= htmlspecialchars($n['message']) ?></div>
                        <div class="msg-date"><i class="far fa-clock"></i> <?= date('d/m/Y H:i', strtotime($n['date_creation'])) ?></div>
                    </div>
                    <div class="msg-actions">
                        <?php if (!$n['lu']): ?>
                        <form method="POST"><input type="hidden" name="action" value="garder_notif"><input type="hidden" name="id" value="<?= (int)$n['id'] ?>"><button type="submit" class="btn btn-ghost btn-sm" title="Garder ce message"><i class="fas fa-bookmark"></i> Garder</button></form>
                        <?php endif; ?>
                        <form method="POST" onsubmit="return confirm('Supprimer ce message ?');"><input type="hidden" name="action" value="supprimer_notif"><input type="hidden" name="id" value="<?= (int)$n['id'] ?>"><button type="submit" class="btn btn-trash btn-sm" title="Supprimer ce message"><i class="fas fa-trash-alt"></i></button></form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if ($est_jury): ?>
        <!-- Mes notes en brouillon -->
        <div class="card">
            <div class="card-header">
                <span class="card-title"> Mes notes en brouillon</span>
                <a href="notes.php" class="btn btn-primary btn-sm">Voir toutes</a>
            </div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Groupe</th><th>Projet</th><th>Total</th><th>Date</th></tr></thead>
                    <tbody>
                        <?php if (empty($notes_brouillon)): ?>
                            <tr><td colspan="4" style="text-align:center;padding:20px;color:var(--text-muted);">Aucune note en brouillon</td></tr>
                        <?php else: foreach ($notes_brouillon as $n): ?>
                            <tr>
                                <td><?= htmlspecialchars($n['equipe_nom']) ?></td>
                                <td><?= htmlspecialchars($n['projet_titre']) ?></td>
                                <td><strong><?= number_format(($n['note1'] ?? 0) + ($n['note2'] ?? 0) + ($n['note3'] ?? 0) + ($n['note4'] ?? 0), 2) ?> / 20</strong></td>
                                <td><?= date('d/m/Y H:i', strtotime($n['date_saisie'])) ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Mes notes soumises -->
        <div class="card">
            <div class="card-header">
                <span class="card-title">Mes notes soumises (en attente de validation)</span>
                <a href="notes.php" class="btn btn-primary btn-sm">Voir toutes</a>
            </div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Groupe</th><th>Projet</th><th>Total</th><th>Date</th></tr></thead>
                    <tbody>
                        <?php if (empty($notes_soumises)): ?>
                            <tr><td colspan="4" style="text-align:center;padding:20px;color:var(--text-muted);">Aucune note soumise</td></tr>
                        <?php else: foreach ($notes_soumises as $n): ?>
                            <tr>
                                <td><?= htmlspecialchars($n['equipe_nom']) ?></td>
                                <td><?= htmlspecialchars($n['projet_titre']) ?></td>
                                <td><strong><?= number_format(($n['note1'] ?? 0) + ($n['note2'] ?? 0) + ($n['note3'] ?? 0) + ($n['note4'] ?? 0), 2) ?> / 20</strong></td>
                                <td><?= date('d/m/Y H:i', strtotime($n['date_saisie'])) ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <?php endif; ?>

        <!-- Demandes d'encadrement -->
        <div class="card">
            <div class="card-header">
                <span class="card-title"> Demandes d'encadrement en attente</span>
                <a href="stages.php" class="btn btn-primary btn-sm">Voir toutes</a>
            </div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Étudiant</th><th>Matricule</th><th>Type de stage</th><th>Date</th></tr></thead>
                    <tbody>
                        <?php if (empty($demandes_recentes)): ?>
                            <tr><td colspan="4" style="text-align:center;padding:20px;color:var(--text-muted);">Aucune demande</td></tr>
                        <?php else: foreach ($demandes_recentes as $d): ?>
                            <tr>
                                <td><?= htmlspecialchars($d['etudiant_prenom'] . ' ' . $d['etudiant_nom']) ?></td>
                                <td><?= htmlspecialchars($d['matricule'] ?? '—') ?></td>
                                <td><?= htmlspecialchars($d['type_stage']) ?></td>
                                <td><?= date('d/m/Y H:i', strtotime($d['date_demande'])) ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Mes projets proposés -->
        <div class="card">
            <div class="card-header">
                <span class="card-title">Mes projets proposés</span>
                <a href="projets.php" class="btn btn-primary btn-sm">Voir tous</a>
            </div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Titre</th><th>Statut</th><th>Date</th></tr></thead>
                    <tbody>
                        <?php if (empty($mes_projets)): ?>
                            <tr><td colspan="3" style="text-align:center;padding:20px;color:var(--text-muted);">Aucun projet proposé</td></tr>
                        <?php else: foreach ($mes_projets as $p): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($p['titre']) ?></strong></td>
                                <td><span class="badge <?= $p['statut'] === 'approuve' ? 'badge-success' : ($p['statut'] === 'rejete' ? 'badge-danger' : 'badge-warning') ?>"><?= $p['statut'] ?></span></td>
                                <td><?= date('d/m/Y H:i', strtotime($p['date_proposition'])) ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div>
</div>

<script>
    document.getElementById('toggleBtn').addEventListener('click', function() {
        document.getElementById('sidebar').classList.toggle('collapsed');
        document.getElementById('mainContent').classList.toggle('expanded');
    });
    const themeBtn = document.getElementById('themeBtn');
    const savedTheme = localStorage.getItem('supnum_theme');
    if (savedTheme === 'dark') {
        document.documentElement.setAttribute('data-theme', 'dark');
        themeBtn.innerHTML = '<i class="fas fa-sun"></i>';
    }
    themeBtn.addEventListener('click', function() {
        const dark = document.documentElement.getAttribute('data-theme') === 'dark';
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

    (function () {
        var h = new Date().getHours();
        var g = h < 12 ? 'Bonjour' : (h < 18 ? 'Bon après-midi' : 'Bonsoir');
        var el = document.getElementById('heroGreet'); if (el) el.textContent = g;
        function tick() {
            var d = new Date();
            var a = document.getElementById('heroDate'), b = document.getElementById('heroTime');
            if (a) a.textContent = d.toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
            if (b) b.textContent = d.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
        }
        tick(); setInterval(tick, 1000);
        document.querySelectorAll('.quick-card').forEach(function (c) {
            c.addEventListener('mousemove', function (e) {
                var r = c.getBoundingClientRect();
                c.style.setProperty('--mx', (e.clientX - r.left) + 'px');
                c.style.setProperty('--my', (e.clientY - r.top) + 'px');
            });
        });
        var hero = document.getElementById('hero');
        if (hero) hero.addEventListener('mousemove', function (e) {
            var r = hero.getBoundingClientRect();
            var x = (e.clientX - r.left) / r.width - .5, y = (e.clientY - r.top) / r.height - .5;
            hero.querySelectorAll('.hero-blob').forEach(function (b, i) {
                var k = i ? -30 : 40; b.style.translate = (x * k) + 'px ' + (y * k) + 'px';
            });
        });
    })();
</script>
<script src="../assets/responsive.js"></script>
</body>
</html>