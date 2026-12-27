<?php
session_start();
require_once '../config/database.php';
require_once __DIR__ . '/../config/identite_etudiant.php';
require_once '../config/messages.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'etudiant') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
// Suivi des équipes : rappels de réunion, jalons dépassés, alertes d'inactivité
try { require_once __DIR__ . '/../config/suivi.php'; suivi_taches($db); } catch (Throwable $e) { /* ne bloque jamais le tableau de bord */ }
// Données des projets partenaires : notifie l'équipe le jour de la date d'accès
try {
    require_once __DIR__ . '/../config/fiche_demande.php';
    require_once __DIR__ . '/../config/donnees_partenariat.php';
    fd_installer($db); dp_installer($db); dp_notifier($db);
} catch (Throwable $e) { /* ne bloque jamais le tableau de bord */ }
$user_id = $_SESSION['user_id'];
msg_traiter_post($db, (int)$user_id);

// Récupérer l'étudiant
$stmt = $db->prepare("SELECT id, matricule, filiere, niveau FROM etudiants WHERE utilisateur_id = ?");
$stmt->execute([$user_id]);
$etudiant = $stmt->fetch();
if (!$etudiant) {
    // L'étudiant n'existe pas dans la table etudiants → problème de base
    session_destroy();
    header('Location: ../login.php?error=compte_incomplet');
    exit;
}
$etudiant_id = $etudiant['id'];
$niveau_etudiant = $etudiant['niveau'] ?? 'S1';

// Récupérer l'équipe de l'étudiant
$stmt = $db->prepare("SELECT me.equipe_id FROM membres_equipe me JOIN equipes ea ON ea.id = me.equipe_id AND ea.archivee = 0 WHERE me.etudiant_id = ? ORDER BY me.id DESC LIMIT 1");
$stmt->execute([$etudiant_id]);
$membre = $stmt->fetch();
$equipe_id = $membre['equipe_id'] ?? 0;

// Récupérer le nom de l'équipe
$equipe_nom = '';
if ($equipe_id) {
    $stmt = $db->prepare("SELECT nom FROM equipes WHERE id = ?");
    $stmt->execute([$equipe_id]);
    $equipe_nom = $stmt->fetchColumn();
}

// ============================================================
// NOTES PUBLIÉES DU GROUPE ET NOTE INDIVIDUELLE
// ============================================================
$notes_affichage = [];
if ($equipe_id) {
    // 1. Récupérer la note du groupe (publiée)
    $stmt = $db->prepare("
        SELECT 
            'groupe' as type,
            ng.note1, ng.note2, ng.note3, ng.note4,
            NULL as note_globale,
            p.titre as projet_titre,
            u.nom as enseignant_nom, u.prenom as enseignant_prenom,
            ng.date_publication
        FROM notes_groupes ng
        JOIN projets p ON ng.projet_id = p.id
        JOIN enseignants e ON ng.enseignant_id = e.id
        JOIN utilisateurs u ON e.utilisateur_id = u.id
        WHERE ng.equipe_id = ? AND ng.statut = 'publie'
    ");
    $stmt->execute([$equipe_id]);
    $groupe = $stmt->fetch();

    // 2. Récupérer la note individuelle (publiée) pour cet étudiant
    $stmt = $db->prepare("
        SELECT 
            'individuelle' as type,
            NULL as note1, NULL as note2, NULL as note3, NULL as note4,
            ni.note_globale,
            p.titre as projet_titre,
            u.nom as enseignant_nom, u.prenom as enseignant_prenom,
            ni.date_publication
        FROM notes_individuelles ni
        JOIN projets p ON ni.projet_id = p.id
        JOIN enseignants e ON ni.enseignant_id = e.id
        JOIN utilisateurs u ON e.utilisateur_id = u.id
        WHERE ni.etudiant_id = ? AND ni.statut = 'publie'
        ORDER BY ni.date_publication DESC
        LIMIT 1
    ");
    $stmt->execute([$etudiant_id]);
    $individuelle = $stmt->fetch();

    // 3. Assembler les notes
    if ($groupe) {
        $notes_affichage[] = [
            'type' => 'groupe',
            'note1' => $groupe['note1'],
            'note2' => $groupe['note2'],
            'note3' => $groupe['note3'],
            'note4' => $groupe['note4'],
            'note_globale' => null,
            'projet_titre' => $groupe['projet_titre'],
            'enseignant' => $groupe['enseignant_prenom'] . ' ' . $groupe['enseignant_nom'],
            'date_publication' => $groupe['date_publication']
        ];
    }
    if ($individuelle) {
        $notes_affichage[] = [
            'type' => 'individuelle',
            'note1' => null,
            'note2' => null,
            'note3' => null,
            'note4' => null,
            'note_globale' => $individuelle['note_globale'],
            'projet_titre' => $individuelle['projet_titre'],
            'enseignant' => $individuelle['enseignant_prenom'] . ' ' . $individuelle['enseignant_nom'],
            'date_publication' => $individuelle['date_publication']
        ];
    }
}

// ============================================================
// PROJETS ACCEPTÉS
// ============================================================
require_once __DIR__ . '/../config/co_encadrants.php';
$projets_acceptes = $db->prepare("
    SELECT p.titre, p.description, " . ce_noms_sql($db) . " AS encadrants, d.date_reponse
    FROM demandes_projet d
    JOIN projets p ON d.projet_id = p.id
    JOIN enseignants e ON p.enseignant_id = e.id
    JOIN utilisateurs u ON e.utilisateur_id = u.id
    WHERE d.etudiant_id = ? AND d.statut = 'acceptee'
    ORDER BY d.date_reponse DESC
");
$projets_acceptes->execute([$etudiant_id]);
$projets_acceptes = $projets_acceptes->fetchAll();

// ============================================================
// DEMANDES EN ATTENTE
// ============================================================
$demandes_attente = $db->prepare("
    SELECT p.titre, d.priorite, d.date_demande
    FROM demandes_projet d
    JOIN projets p ON d.projet_id = p.id
    WHERE d.etudiant_id = ? AND d.statut = 'en_attente'
    ORDER BY d.date_demande DESC
");
$demandes_attente->execute([$etudiant_id]);
$demandes_attente = $demandes_attente->fetchAll();

// ============================================================
// DATE DE CLÔTURE (spécifique au semestre)
// ============================================================
$cle_date = 'date_cloture_modifications_' . $niveau_etudiant;
$stmt = $db->prepare("SELECT valeur FROM config WHERE cle = ?");
$stmt->execute([$cle_date]);
$row = $stmt->fetch();
$date_cloture = $row['valeur'] ?? date('Y-m-d H:i:s', strtotime('+30 days'));
$modifications_possibles = (new DateTime()) < new DateTime($date_cloture);
$jours_restants = (new DateTime())->diff(new DateTime($date_cloture))->days;

// ============================================================
// HISTORIQUE DES CHANGEMENTS DE PROJETS DE L'ÉQUIPE (si chef)
// ============================================================

   
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Étudiant — SupNum GPIS</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* ===== STYLES COMPLETS ===== */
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
        .logo-container {
            display: flex;
            align-items: center;
            gap: 12px;
            justify-content: center;
            flex-wrap: wrap;
        }
        .logo-container img {
            width: 50px;
            height: 50px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid var(--green-main);
            background: #ffffff;
            box-shadow: 0 2px 8px rgba(0,0,0,0.15);
        }
        [data-theme="dark"] .logo-container img {
            border-color: var(--blue-main);
            background: #1a1a2e;
            box-shadow: 0 2px 8px rgba(0,0,0,0.3);
        }
        .logo-text {
            display: flex;
            flex-direction: column;
            align-items: flex-start;
        }
        .sidebar-logo-title { font-size: 18px; font-weight: 800; color: white; }
        .sidebar-logo-title span { color: var(--green-main); }
        .sidebar-logo-sub { font-size: 10px; color: rgba(255,255,255,0.65); text-align: center; }
        .sidebar.collapsed .logo-container img { display: none; }
        .sidebar.collapsed .logo-text { display: none; }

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
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .navbar-left {
            display: flex;
            align-items: center;
            gap: 14px;
        }
        .navbar-brand {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .navbar-brand img {
            width: 32px;
            height: 32px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid var(--green-main);
            background: #ffffff;
            box-shadow: 0 2px 6px rgba(0,0,0,0.15);
        }
        [data-theme="dark"] .navbar-brand img {
            border-color: var(--blue-main);
            background: #1a1a2e;
        }
        .navbar-brand .breadcrumb {
            font-size: 13px;
            font-weight: 600;
            color: rgba(255,255,255,0.75);
        }
        .navbar-brand .breadcrumb span {
            color: var(--green-main);
        }
        .navbar-right {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .toggle-btn {
            background: rgba(255,255,255,.12);
            border: none;
            cursor: pointer;
            width: 36px;
            height: 36px;
            border-radius: 8px;
            color: white;
            font-size: 17px;
        }
        .toggle-btn:hover { background: rgba(255,255,255,.22); }
        .user-info {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 5px 10px;
            border-radius: 8px;
            background: rgba(255,255,255,.1);
            cursor: pointer;
        }
        .user-info span { font-size: 13px; color: white; }
        .page-inner { padding: 24px 28px; }
        .page-title { font-size: 24px; font-weight: 700; color: var(--text); margin-bottom: 22px; }
        .page-title small { font-size: 16px; font-weight: 400; color: var(--text-muted); }

        .hero {
            position: relative; overflow: hidden;
            background: linear-gradient(135deg,#0d2461 0%,#1a3a8f 55%,#1f8f45 100%);
            border-radius: 22px; padding: 56px 44px 44px; margin-bottom: 26px; color: #fff;
            box-shadow: var(--shadow-lg); animation: riseIn .7s ease both;
        }
        .hero-blob { position:absolute; border-radius:50%; filter:blur(2px); opacity:.18; background:#fff; pointer-events:none; transition: transform .2s ease-out; }
        .hero-blob-1 { width:280px; height:280px; top:-90px; right:-60px; animation: floatY 7s ease-in-out infinite; }
        .hero-blob-2 { width:180px; height:180px; bottom:-70px; left:30%; animation: floatY 9s ease-in-out infinite reverse; }
        .hero-inner { position:relative; z-index:1; }
        .hero-greet { font-size:15px; letter-spacing:2px; text-transform:uppercase; opacity:.85; margin-bottom:10px; }
        .hero-title { font-size: clamp(34px,6vw,64px); font-weight:800; line-height:1.1; margin-bottom:14px; }
        .hero-name { background:linear-gradient(90deg,#fff,#b9f3c9); -webkit-background-clip:text; background-clip:text; color:transparent; }
        .hero-wave { display:inline-block; transform-origin:70% 70%; animation: wave 2.4s ease-in-out infinite; }
        .hero-sub { font-size:18px; opacity:.9; max-width:640px; margin-bottom:24px; }
        .hero-chips { display:flex; flex-wrap:wrap; gap:10px; margin-bottom:20px; }
        .hero-chip { background:rgba(255,255,255,.16); border:1px solid rgba(255,255,255,.28); padding:7px 16px; border-radius:999px; font-size:13px; backdrop-filter: blur(6px); }
        .hero-clock { font-size:14px; opacity:.85; }
        .quick-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:18px; margin-bottom:22px; }
        .quick-card {
            position:relative; display:block; text-decoration:none; color:var(--text);
            background:var(--surface); border:1px solid var(--border); border-radius:18px; padding:24px;
            overflow:hidden; transition: transform .25s, box-shadow .25s; animation: riseIn .7s ease both;
        }
        .quick-card::before { content:""; position:absolute; inset:0; pointer-events:none; opacity:0; transition:opacity .25s;
            background: radial-gradient(260px circle at var(--mx,50%) var(--my,50%), rgba(31,143,69,.18), transparent 60%); }
        .quick-card:hover { transform: translateY(-6px); box-shadow: var(--shadow-lg); }
        .quick-card:hover::before { opacity:1; }
        .quick-icon { width:48px; height:48px; border-radius:14px; display:flex; align-items:center; justify-content:center; font-size:20px; color:#fff; background:linear-gradient(135deg,var(--blue-main),var(--green-main)); margin-bottom:14px; }
        .quick-title { font-size:17px; font-weight:700; margin-bottom:4px; }
        .quick-desc { font-size:13px; color:var(--text-muted); margin-bottom:12px; }
        .quick-go { font-size:13px; font-weight:600; color:var(--green-main); }
        @keyframes riseIn { from { opacity:0; transform: translateY(18px);} to { opacity:1; transform:none;} }
        @keyframes floatY { 0%,100% { transform: translateY(0);} 50% { transform: translateY(-22px);} }
        @keyframes wave { 0%,60%,100% { transform: rotate(0);} 10%,30% { transform: rotate(16deg);} 20%,40% { transform: rotate(-10deg);} 50% { transform: rotate(8deg);} }
        @media (prefers-reduced-motion: reduce) { .hero,.quick-card,.hero-blob,.hero-wave { animation:none !important; } }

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
            padding: 2px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
        }
        .badge-success { background: #d1fae5; color: #065f46; }
        .badge-warning { background: #fef3c7; color: #92400e; }
        .badge-danger { background: #fee2e2; color: #991b1b; }
        .badge-info { background: #dbeafe; color: #1e40af; }
        .badge-publie { background: #10b981; color: white; }

        .note-item {
            background: var(--bg);
            border: 1px solid var(--border);
            border-radius: var(--radius-sm);
            padding: 15px;
            margin-bottom: 12px;
            border-left: 4px solid var(--blue-main);
        }
        .projet-accepte {
            background: var(--bg);
            border: 1px solid var(--border);
            border-radius: var(--radius-sm);
            padding: 15px;
            margin-bottom: 12px;
            border-left: 4px solid var(--green-main);
        }
        .bandeau-cloture {
            color: white;
            padding: 12px 20px;
            border-radius: var(--radius-sm);
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
        }
        .bandeau-cloture i { font-size: 20px; }
        .bandeau-cloture strong { font-weight: 700; }

        .btn {
            display: inline-flex; align-items: center; gap: 5px;
            padding: 5px 12px;
            border-radius: var(--radius-sm);
            border: none;
            cursor: pointer;
            font-size: 12px;
            font-weight: 600;
            transition: all .2s;
            text-decoration: none;
        }
        .btn-primary { background: var(--blue-main); color: white; }
        .btn-primary:hover { background: var(--blue-dark); }
        .btn-sm { padding: 4px 10px; font-size: 11px; }

        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        thead th {
            background: var(--blue-main);
            color: white;
            padding: 10px 12px;
            text-align: left;
            font-size: 12px;
            font-weight: 600;
        }
        td { padding: 10px 12px; border-bottom: 1px solid var(--border); }
        tr:hover td { background: var(--blue-light); }

        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.mobile-open { transform: translateX(0); }
            .main-content { margin-left: 0; }
            .page-inner { padding: 16px; }
            .hero { padding: 36px 22px 28px; }
        }
    </style>
    <link rel="stylesheet" href="../assets/responsive.css">
    <link rel="stylesheet" href="../assets/dashboard.css">
    <link rel="stylesheet" href="../assets/theme.css">
<link rel="manifest" href="../manifest.json">
<meta name="theme-color" content="#0d2461">
<link rel="icon" type="image/png" href="../assets/icons/favicon-32.png">
<link rel="apple-touch-icon" href="../assets/icons/apple-touch-icon.png">
<script src="../assets/pwa.js" defer></script>
</head>
<body>

<!-- ========== SIDEBAR ========== -->
<div class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <div class="logo-container">
            <img src="logo.png" alt="Logo SupNum" class="logo-img">
            <div class="logo-text">
                <div class="sidebar-logo-title">Sup<span>Num</span> <small class="sb-gpis">GPIS</small></div>
                <div class="sidebar-logo-sub">Institut Supérieur du Numérique</div>
            </div>
        </div>
    </div>
    <div class="profile-section">
        <div style="width:44px;height:44px;border-radius:50%;background:white;display:flex;align-items:center;justify-content:center;font-size:20px;font-weight:700;color:var(--blue-dark);">E</div>
        <div class="sidebar-text">
            <div class="profile-name"><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Étudiant') ?></div>
            <?= ie_ligne($db) ?>
            <div class="profile-role">Étudiant <?= htmlspecialchars($niveau_etudiant) ?></div>
        </div>
    </div>
    <?php require_once __DIR__ . '/../config/etudiant_menu.php'; etudiant_menu('dashboard.php'); ?>
</div>

<!-- ========== MAIN CONTENT ========== -->
<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="navbar-brand">
                <img src="logo.png" alt="Logo SupNum">
                <div class="breadcrumb">SupNum GPIS / <span>Espace Étudiant</span></div>
            </div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars(ie_nom($db)) ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
        <div class="page-title">Tableau de bord <small>Espace Étudiant</small></div>

        <!-- Bandeau clôture (spécifique au semestre) -->
        <div class="bandeau-cloture" style="background: <?= $modifications_possibles ? 'var(--green-main)' : '#ef4444' ?>;">
            <i class="fas <?= $modifications_possibles ? 'fa-unlock' : 'fa-lock' ?>"></i>
            <div>
                <?php if ($modifications_possibles): ?>
                    <strong>Période de modification ouverte</strong> – Modifications libres jusqu'au <strong><?= date('d/m/Y H:i', strtotime($date_cloture)) ?></strong> 
                    (Semestre <?= $niveau_etudiant ?>).
                    <?php if ($jours_restants > 0): ?>
                        (Plus que <strong><?= $jours_restants ?> jour(s)</strong>)
                    <?php else: ?>
                        (Dernier jour !)
                    <?php endif; ?>
                <?php else: ?>
                    <strong>Période de modification clôturée</strong> – Toute modification nécessite approbation de l'administration 
                    (Semestre <?= $niveau_etudiant ?>).
                <?php endif; ?>
            </div>
        </div>

        <?php $prenom_affiche = trim($_SESSION['user_prenom'] ?? ''); if ($prenom_affiche === '') { $prenom_affiche = trim($_SESSION['user_nom'] ?? 'Étudiant'); } ?>
        <section class="hero" id="hero">
            <span class="hero-blob hero-blob-1"></span>
            <span class="hero-blob hero-blob-2"></span>
            <div class="hero-inner">
                <div class="hero-greet" id="heroGreet">Bienvenue</div>
                <h1 class="hero-title">Bienvenue, <span class="hero-name"><?= htmlspecialchars($prenom_affiche) ?></span> <span class="hero-wave">👋</span></h1>
                <p class="hero-sub">Ravi de vous revoir dans votre espace étudiant SupNum. Gérez vos projets, votre équipe et vos stages depuis un seul endroit.</p>
                <div class="hero-chips">
                    <span class="hero-chip"><i class="fas fa-graduation-cap"></i> Semestre <?= htmlspecialchars((string)$niveau_etudiant) ?></span>
                    <span class="hero-chip"><i class="fas fa-id-card"></i> Matricule <?= htmlspecialchars((string)($etudiant['matricule'] ?? '')) ?></span>
                </div>
                <div class="hero-clock"><i class="far fa-clock"></i> <span id="heroDate"></span> · <span id="heroTime"></span></div>
            </div>
        </section>

        <div class="quick-grid">
            <a class="quick-card" href="projets.php"><div class="quick-icon"><i class="fas fa-project-diagram"></i></div><div class="quick-title">Projets</div><div class="quick-desc">Voeux, affectation et changement de projet</div><span class="quick-go">Ouvrir <i class="fas fa-arrow-right"></i></span></a>
            <a class="quick-card" href="equipe.php"><div class="quick-icon"><i class="fas fa-users"></i></div><div class="quick-title">Mon équipe</div><div class="quick-desc">Membres, invitations et soumission</div><span class="quick-go">Ouvrir <i class="fas fa-arrow-right"></i></span></a>
            <a class="quick-card" href="stages.php"><div class="quick-icon"><i class="fas fa-briefcase"></i></div><div class="quick-title">Stages</div><div class="quick-desc">Suivi de vos stages</div><span class="quick-go">Ouvrir <i class="fas fa-arrow-right"></i></span></a>
            <a class="quick-card" href="mes_notes.php"><div class="quick-icon"><i class="fas fa-chart-line"></i></div><div class="quick-title">Mes notes</div><div class="quick-desc">Notes de groupe et individuelles</div><span class="quick-go">Ouvrir <i class="fas fa-arrow-right"></i></span></a>
        </div>

        <?php $__m = msg_bloc($db, (int)$user_id); echo $__m['html']; ?>

        <!-- ===== NOTES (groupe + individuelle) ===== -->
        <?php if (!empty($notes_affichage)): ?>
        <div class="card">
            <div class="card-header">
                <span class="card-title"> Mes notes</span>
                
            </div>
            <?php foreach ($notes_affichage as $note): 
                if ($note['type'] === 'groupe'):
                    $total = ($note['note1'] ?? 0) + ($note['note2'] ?? 0) + ($note['note3'] ?? 0) + ($note['note4'] ?? 0);
            ?>
            <div class="note-item" style="border-left-color: var(--blue-main);">
                <strong>Note de groupe – Projet : <?= htmlspecialchars($note['projet_titre']) ?></strong>
                <div style="margin-top:5px;display:flex;gap:20px;flex-wrap:wrap;">
                    <span><strong>Implémentation :</strong> <?= $note['note1'] ?? '—' ?> / 10</span>
                    <span><strong>Présentation :</strong> <?= $note['note2'] ?? '—' ?> / 4</span>
                    <span><strong>Réponses :</strong> <?= $note['note3'] ?? '—' ?> / 2</span>
                    <span><strong>Rapport :</strong> <?= $note['note4'] ?? '—' ?> / 4</span>
                    <span><strong>Total :</strong> <?= number_format($total, 2) ?> / 20</span>
                </div>
                <div style="font-size:11px;color:var(--text-muted);margin-top:4px;">
                    Enseignant : <?= htmlspecialchars($note['enseignant']) ?> – Publié le <?= date('d/m/Y H:i', strtotime($note['date_publication'])) ?>
                </div>
            </div>
            <?php else: // individuelle ?>
            <div class="note-item" style="border-left-color: var(--green-main);">
                <strong>Note individuelle – Projet : <?= htmlspecialchars($note['projet_titre']) ?></strong>
                <div style="margin-top:5px;">
                    <span><strong>Note :</strong> <?= $note['note_globale'] ?? '—' ?> / 20</span>
                </div>
                <div style="font-size:11px;color:var(--text-muted);margin-top:4px;">
                    Enseignant : <?= htmlspecialchars($note['enseignant']) ?> – Publié le <?= date('d/m/Y H:i', strtotime($note['date_publication'])) ?>
                </div>
            </div>
            <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- ===== PROJETS ACCEPTÉS ===== -->
        <?php if (!empty($projets_acceptes)): ?>
        <div class="card">
            <div class="card-header">
                <span class="card-title">✅ Projets acceptés</span>
                <span class="badge badge-success"><?= count($projets_acceptes) ?></span>
            </div>
            <?php foreach ($projets_acceptes as $p): ?>
            <div class="projet-accepte">
                <strong><?= htmlspecialchars($p['titre']) ?></strong>
                <div style="font-size:13px;color:var(--text-muted);">
                    <i class="fas fa-user"></i> Encadré par : <?= htmlspecialchars($p['encadrants']) ?>
                </div>
                <?php if ($p['description']): ?>
                <div style="font-size:13px;margin-top:5px;color:var(--text);">
                    <?= htmlspecialchars(substr($p['description'], 0, 150)) ?>...
                </div>
                <?php endif; ?>
                <div style="font-size:11px;color:var(--text-muted);margin-top:5px;">
                    Accepté le <?= date('d/m/Y', strtotime($p['date_reponse'])) ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- ===== DEMANDES EN ATTENTE ===== -->
        <?php if (!empty($demandes_attente)): ?>
        <div class="card">
            <div class="card-header">
                <span class="card-title"> Demandes en attente</span>
                <span class="badge badge-warning"><?= count($demandes_attente) ?></span>
            </div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Projet</th><th>Priorité</th><th>Date</th></tr></thead>
                    <tbody>
                        <?php foreach ($demandes_attente as $d): ?>
                        <tr>
                            <td><?= htmlspecialchars($d['titre']) ?></td>
                            <td><?= $d['priorite'] ?></td>
                            <td><?= date('d/m/Y H:i', strtotime($d['date_demande'])) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

        <!-- ===== HISTORIQUE DES CHANGEMENTS DE PROJET (si chef) ===== -->
        <?php if (!empty($historique_changements)): ?>
        <div class="card">
            <div class="card-header">
                <span class="card-title">Historique des changements de projet</span>
                <span class="badge badge-info"><?= count($historique_changements) ?></span>
            </div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Ancien projet</th><th>Nouveau projet</th><th>Effectué par</th><th>Date</th></tr></thead>
                    <tbody>
                        <?php foreach ($historique_changements as $h): ?>
                        <tr>
                            <td><?= htmlspecialchars($h['ancien_titre'] ?? '—') ?></td>
                            <td><strong><?= htmlspecialchars($h['nouveau_titre']) ?></strong></td>
                            <td>
                                <?php
                                $label = $h['effectue_par'] ?? 'inconnu';
                                if ($label === 'chef_equipe') echo 'Chef';
                                elseif ($label === 'admin') echo 'Admin';
                                elseif ($label === 'echange_equipe') echo 'Échange';
                                else echo htmlspecialchars($label);
                                ?>
                            </td>
                            <td><?= date('d/m/Y H:i', strtotime($h['date_changement'])) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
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
<script src="../assets/dashboard.js"></script>
</body>
</html>