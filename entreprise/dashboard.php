<?php
session_start();
require_once '../config/database.php';
require_once '../config/messages.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'entreprise') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
$user_id = $_SESSION['user_id'];
msg_traiter_post($db, (int)$user_id);

$stmt = $db->prepare("SELECT id, nom_entreprise FROM entreprises WHERE utilisateur_id = ?");
$stmt->execute([$user_id]);
$entreprise = $stmt->fetch();
$entreprise_id = $entreprise['id'] ?? 0;
$entreprise_nom = $entreprise['nom_entreprise'] ?? '';

if ($entreprise_id == 0) {
    die("❌ Vous n'êtes pas enregistré en tant qu'entreprise.");
}

// ===== STATISTIQUES CORRIGÉES =====

// Stages disponibles pour cette entreprise
$stmt = $db->prepare("
    SELECT COUNT(*) 
    FROM publications_stages ps 
    JOIN stages_hors_admin sh ON ps.stage_hors_admin_id = sh.id 
    WHERE ps.entreprise_id = ? AND sh.statut = 'publie'
");
$stmt->execute([$entreprise_id]);
$stats['stages_disponibles'] = $stmt->fetchColumn();

// Stages que l'entreprise a choisis (validés)
$stmt = $db->prepare("SELECT COUNT(*) FROM stages_hors_admin WHERE entreprise_id = ? AND statut = 'valide'");
$stmt->execute([$entreprise_id]);
$stats['stages_choisis'] = $stmt->fetchColumn();

// Stages attribués par l'admin (validés)
$stmt = $db->prepare("SELECT COUNT(*) FROM stages_admin WHERE entreprise_id = ? AND statut = 'valide'");
$stmt->execute([$entreprise_id]);
$stats['stages_valides'] = $stmt->fetchColumn();

// Nombre de rapports envoyés (liés aux stages de l'entreprise)
$stmt = $db->prepare("
    SELECT COUNT(DISTINCT r.id) 
    FROM rapports_stage r
    LEFT JOIN stages_hors_admin sh ON r.stage_hors_admin_id = sh.id
    LEFT JOIN stages_admin sa ON r.stage_admin_id = sa.id
    WHERE sh.entreprise_id = ? OR sa.entreprise_id = ?
");
$stmt->execute([$entreprise_id, $entreprise_id]);
$stats['rapports_envoyes'] = $stmt->fetchColumn();

// Nombre de rapports en attente (stages validés par l'entreprise sans rapport)
$stmt = $db->prepare("
    SELECT COUNT(DISTINCT sh.id)
    FROM stages_hors_admin sh
    WHERE sh.entreprise_id = ? AND sh.statut = 'valide'
    AND NOT EXISTS (
        SELECT 1 FROM rapports_stage r 
        WHERE r.stage_hors_admin_id = sh.id
    )
");
$stmt->execute([$entreprise_id]);
$stats['rapports_attente'] = $stmt->fetchColumn();

$stats['rattrapage_total'] = $db->query("SELECT COUNT(*) FROM stages_hors_admin WHERE est_rattrapage = 1")->fetchColumn();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Entreprise — SupNum GPIS</title>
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
        .page-title { font-size: 22px; font-weight: 700; color: var(--text); margin-bottom: 22px; }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 16px;
            margin-bottom: 22px;
        }
        .stat-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-top: 3px solid var(--green-main);
            border-radius: var(--radius);
            padding: 18px;
            cursor: pointer;
            transition: all .2s;
        }
        .stat-card:hover { transform: translateY(-3px); box-shadow: var(--shadow-lg); }
        .stat-icon {
            width: 44px; height: 44px;
            background: var(--blue-light);
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
            margin-bottom: 12px;
        }
        .stat-value { font-size: 30px; font-weight: 700; color: var(--blue-main); }
        .stat-label { font-size: 13px; color: var(--text-muted); }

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

        .btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 9px 18px;
            border-radius: var(--radius-sm);
            border: none;
            cursor: pointer;
            font-size: 13px;
            font-weight: 600;
            transition: all .2s;
            text-decoration: none;
        }
        .btn-green { background: var(--green-main); color: white; }
        .btn-green:hover { background: var(--green-dark); }
        .btn-primary { background: var(--blue-main); color: white; }
        .btn-primary:hover { background: var(--blue-dark); }
        .btn-outline { background: transparent; border: 1.5px solid var(--border); color: var(--text); }
        .btn-outline:hover { background: var(--blue-light); }

        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.mobile-open { transform: translateX(0); }
            .main-content { margin-left: 0; }
            .page-inner { padding: 16px; }
            .stats-grid { grid-template-columns: repeat(2,1fr); gap: 10px; }
            .logo-container img { width: 40px; height: 40px; }
            .navbar-brand .breadcrumb { font-size: 12px; }
            .navbar-brand img { width: 28px; height: 28px; }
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
        <div style="width:44px;height:44px;border-radius:50%;background:white;display:flex;align-items:center;justify-content:center;font-size:20px;font-weight:700;color:var(--blue-dark);">B</div>
        <div class="sidebar-text">
            <div class="profile-name"><?= htmlspecialchars($entreprise_nom) ?></div>
            <div class="profile-role">Entreprise</div>
        </div>
    </div>
    <div class="nav-menu">
        <div class="s-label">Entreprise</div>
        <a href="dashboard.php" class="menu-item active"><i class="fas fa-tachometer-alt"></i><span>Tableau de bord</span></a>
        <a href="stages.php" class="menu-item"><i class="fas fa-briefcase"></i><span>Stages disponibles</span>
            <span class="menu-badge"><?= $stats['stages_disponibles'] ?></span>
        </a>
        <a href="conventions_stage.php" class="menu-item"><i class="fas fa-file-contract"></i><span>Conventions de stage</span></a>
       
        <div class="s-label">Compte</div>
        <a href="signature.php" class="menu-item"><i class="fas fa-signature"></i><span>Signature et tampon</span></a>
        <a href="../logout.php" class="menu-item"><i class="fas fa-sign-out-alt"></i><span>Déconnexion</span></a>
    </div>
</div>

<!-- ========== MAIN CONTENT ========== -->
<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="navbar-brand">
                <img src="logo.png" alt="Logo SupNum">
                <div class="breadcrumb">SupNum GPIS / <span>Espace Entreprise</span></div>
            </div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars($entreprise_nom) ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
        <?php
        $__prenom = $_SESSION['user_prenom'] ?? $_SESSION['user_nom'] ?? 'Entreprise';
        echo hero_bloc($__prenom, 'entreprise', [['building','Entreprise partenaire']]);
        $__m = msg_bloc($db, (int)$user_id); echo $__m['html'];
        ?>
        <div class="page-title">Tableau de bord <small>Espace Entreprise</small></div>

        <div class="stats-grid">
            <div class="stat-card" onclick="window.location.href='stages.php'">
                <div class="stat-icon"><i class="fas fa-briefcase"></i></div>
                <div class="stat-value"><?= $stats['stages_disponibles'] ?></div>
                <div class="stat-label">Stages disponibles</div>
            </div>
            <div class="stat-card" onclick="window.location.href='stages.php'">
                <div class="stat-icon"><i class="fas fa-hand-paper"></i></div>
                <div class="stat-value"><?= $stats['stages_choisis'] ?></div>
                <div class="stat-label">Stages choisis</div>
            </div>
            <div class="stat-card" onclick="window.location.href='stages.php'">
                <div class="stat-icon"><i class="fas fa-check-circle"></i></div>
                <div class="stat-value"><?= $stats['stages_valides'] ?></div>
                <div class="stat-label">Stages validés</div>
            </div>
            <div class="stat-card" onclick="window.location.href='stages.php'">
                <div class="stat-icon"><i class="fas fa-exclamation-triangle"></i></div>
                <div class="stat-value"><?= $stats['rattrapage_total'] ?></div>
                <div class="stat-label">Rattrapages S4 (total)</div>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><span class="card-title"> Bienvenue</span></div>
            <p>Bienvenue dans votre espace entreprise, <?= htmlspecialchars($entreprise_nom) ?>.</p>
            <p style="margin-top:8px;color:var(--text-muted);">
                <i class="fas fa-arrow-right"></i> Consultez les stages disponibles pour recruter des étudiants<br>
                <i class="fas fa-arrow-right"></i> Choisissez les profils qui correspondent à vos besoins<br>
                <i class="fas fa-arrow-right"></i> Gérez vos recrutements depuis cette interface
            </p>
            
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
</script>
<script src="../assets/responsive.js"></script>
<script src="../assets/dashboard.js"></script>
</body>
</html>