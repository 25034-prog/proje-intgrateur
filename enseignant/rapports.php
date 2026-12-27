<?php
session_start();
require_once '../config/database.php';
require_once '../config/rapport_stage.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'enseignant') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
rs_installer($db);
require_once __DIR__ . '/../config/jury.php';
$est_jury = est_jury($db, (int)$_SESSION['user_id']);
$user_id = $_SESSION['user_id'];

// Récupérer l'enseignant
$stmt = $db->prepare("SELECT id FROM enseignants WHERE utilisateur_id = ?");
$stmt->execute([$user_id]);
$enseignant_id = $stmt->fetchColumn();

if (!$enseignant_id) {
    die("❌ Profil enseignant incomplet.");
}

// Requête améliorée pour récupérer tous les rapports des étudiants encadrés
$sql = "
    SELECT 
        r.*,
        u.nom AS etudiant_nom,
        u.prenom AS etudiant_prenom,
        COALESCE(e1.nom_entreprise, e2.nom_entreprise) AS nom_entreprise,
        COALESCE(sa.type_stage, sh.type_stage) AS type_stage,
        COALESCE(sa.matricule, sh.matricule) AS matricule,
        r.id AS rapport_id
    FROM rapports_stage r
    JOIN etudiants et ON r.etudiant_id = et.id
    JOIN utilisateurs u ON et.utilisateur_id = u.id
    LEFT JOIN stages_admin sa ON r.stage_admin_id = sa.id
    LEFT JOIN entreprises e1 ON sa.entreprise_id = e1.id
    LEFT JOIN stages_hors_admin sh ON r.stage_hors_admin_id = sh.id
    LEFT JOIN entreprises e2 ON sh.entreprise_id = e2.id
    WHERE 
        -- Cas 1 : rapport directement lié à un stage admin encadré
        sa.enseignant_id = ?
        OR
        -- Cas 2 : rapport lié à un stage hors admin converti (stage_admin_id renseigné)
        (sh.stage_admin_id IS NOT NULL AND sh.stage_admin_id IN (
            SELECT id FROM stages_admin WHERE enseignant_id = ?
        ))
        OR
        -- Cas 3 : rapport lié à un stage hors admin non encore converti,
        -- mais l'étudiant possède un stage admin (du même type) encadré par l'enseignant
        (sh.id IS NOT NULL AND EXISTS (
            SELECT 1 FROM stages_admin sa2
            WHERE sa2.etudiant_id = r.etudiant_id
              AND sa2.type_stage = sh.type_stage
              AND sa2.enseignant_id = ?
        ))
    ORDER BY r.date_depot DESC
";
$stmt = $db->prepare($sql);
$stmt->execute([$enseignant_id, $enseignant_id, $enseignant_id]);
$rapports = $stmt->fetchAll();

// Téléchargement : uniquement les rapports des étudiants que j'encadre
if (isset($_GET['telecharger'])) {
    foreach ($rapports as $r0) if ((int)$r0['rapport_id'] === (int)$_GET['telecharger']) rs_telecharger($r0);
    http_response_code(404); echo "Rapport introuvable."; exit;
}

// Statistiques (facultatives, on les garde)
$nb_total = count($rapports);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rapports de stage — Enseignant</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* ===== STYLES (identiques aux autres pages enseignant) ===== */
        :root {
            --blue-dark: #0d2461;
            --blue-main: #1a3a8f;
            --blue-light: #eef2fb;
            --green-main: #2db34a;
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

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(160px,1fr));
            gap: 16px;
            margin-bottom: 22px;
        }
        .stat-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-top: 4px solid var(--green-main);
            border-radius: var(--radius);
            padding: 18px;
            transition: all 0.3s ease;
        }
        .stat-card:hover { transform: translateY(-5px); box-shadow: var(--shadow-lg); }
        .stat-icon {
            width: 44px; height: 44px;
            background: var(--blue-light);
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
            margin-bottom: 12px;
            transition: background 0.3s;
        }
        .stat-card:hover .stat-icon { background: var(--blue-main); color: white; }
        .stat-value { font-size: 30px; font-weight: 700; color: var(--blue-main); }
        .stat-label { font-size: 13px; color: var(--text-muted); }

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
            display: flex; justify-content: space-between; align-items: center;
            margin-bottom: 16px; padding-bottom: 12px; border-bottom: 2px solid var(--border);
        }
        .card-title { font-size: 16px; font-weight: 700; color: var(--text); }

        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: separate; border-spacing: 0; font-size: 14px; }
        thead th {
            background: var(--blue-main);
            color: white;
            padding: 12px 14px;
            text-align: left;
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        tbody tr:nth-child(even) { background: rgba(238,242,251,0.5); }
        tbody tr:hover { background: var(--blue-light); transition: background 0.2s; }
        td { padding: 12px 14px; border-bottom: 1px solid var(--border); vertical-align: middle; }

        .badge {
            display: inline-flex; align-items: center;
            padding: 4px 12px; border-radius: 20px;
            font-size: 11px; font-weight: 600;
            letter-spacing: 0.3px; text-transform: capitalize;
        }
        .badge-success { background: linear-gradient(135deg, #10b981, #059669); color: white; }
        .badge-warning { background: linear-gradient(135deg, #f59e0b, #d97706); color: white; }
        .badge-danger { background: linear-gradient(135deg, #ef4444, #dc2626); color: white; }
        .badge-info { background: linear-gradient(135deg, #3b82f6, #2563eb); color: white; }
        .badge-secondary { background: #6c757d; color: white; }
        .badge-primary { background: #0d2461; color: white; }

        .btn {
            display: inline-flex; align-items: center; gap: 5px;
            padding: 8px 18px; border-radius: 8px;
            border: none; cursor: pointer;
            font-size: 13px; font-weight: 600;
            transition: all 0.3s ease;
            text-decoration: none;
            letter-spacing: 0.3px;
        }
        .btn:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(0,0,0,0.15); }
        .btn:active { transform: scale(0.96); }
        .btn-primary { background: linear-gradient(135deg, #3b82f6, #2563eb); color: white; }
        .btn-primary:hover { background: linear-gradient(135deg, #2563eb, #1d4ed8); }
        .btn-sm { padding: 4px 12px; font-size: 11px; }

        .alert { padding: 12px 16px; border-radius: 12px; margin-bottom: 20px; font-size: 13px; }
        .alert-success { background: #d1fae5; color: #065f46; border: 1px solid #a7f3d0; }
        .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
        .alert-info { background: #dbeafe; color: #1e40af; border: 1px solid #bfdbfe; }

        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.mobile-open { transform: translateX(0); }
            .main-content { margin-left: 0; }
            .page-inner { padding: 12px; }
            .stats-grid { grid-template-columns: repeat(2,1fr); gap: 12px; }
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
<!-- ========== SIDEBAR ========== -->
<div class="sidebar" id="sidebar">
    <div class="sidebar-header"><div class="sb-brand"><img src="logo.png" alt="Logo SupNum" class="sb-logo"><div class="sb-brand-text"><div class="sidebar-logo-title">Sup<span>Num</span> <small class="sb-gpis">GPIS</small></div><div class="sidebar-logo-sub">Institut Supérieur du Numérique</div></div></div></div>
    <div class="profile-section">
        <div style="width:44px;height:44px;border-radius:50%;background:white;display:flex;align-items:center;justify-content:center;font-size:20px;font-weight:700;color:var(--blue-dark);">P</div>
        <div class="sidebar-text"><div class="profile-name"><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Enseignant') ?></div><div class="profile-role">Enseignant</div></div>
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
        <?php if (!empty($est_jury)): ?><a href="notes.php" class="menu-item"><i class="fas fa-pen"></i><span>Note du jury</span></a><?php endif; ?>
        <a href="rapports.php" class="menu-item active"><i class="fas fa-file-alt"></i><span>Rapports de stage</span></a>
        <?php if (est_jury_stage($db, (int)$_SESSION['user_id'])): ?><a href="notes_stage.php" class="menu-item"><i class="fas fa-user-tie"></i><span>Note jury stage</span></a><?php endif; ?>
        <div class="s-label">Compte</div>
        <a href="../logout.php" class="menu-item"><i class="fas fa-sign-out-alt"></i><span>Déconnexion</span></a>
    </div>
</div>

<!-- ========== MAIN CONTENT ========== -->
<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left"><button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button><div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Rapports de stage</span></div></div></div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info"><span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Enseignant') ?></span></div>
        </div>
    </nav>

    <div class="page-inner">
        <div class="page-title">📄 Rapports de stage (étudiants encadrés)</div>

        <!-- STATS -->
        <div class="stats-grid">
            <div class="stat-card"><div class="stat-icon"><i class="fas fa-file-pdf"></i></div><div class="stat-value"><?= $nb_total ?></div><div class="stat-label">Total des rapports</div></div>
        </div>

        <!-- LISTE DES RAPPORTS (sans colonne Statut) -->
        <div class="card">
            <div class="card-header"><span class="card-title">Rapports déposés pour vos étudiants</span></div>
            <?php if (!empty($rapports)): ?>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Étudiant</th>
                            <th>Matricule</th>
                            <th>Entreprise</th>
                            <th>Type</th>
                            <th>Déposé le</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rapports as $r): ?>
                        <tr>
                            <td><?= htmlspecialchars($r['etudiant_prenom'] . ' ' . $r['etudiant_nom']) ?></td>
                            <td><?= htmlspecialchars($r['matricule'] ?? '—') ?></td>
                            <td><?= htmlspecialchars($r['nom_entreprise'] ?? '—') ?></td>
                            <td><span class="badge badge-info"><?= htmlspecialchars($r['type_stage'] ?? '—') ?></span></td>
                            <td><?= isset($r['date_depot']) ? date('d/m/Y H:i', strtotime($r['date_depot'])) : '—' ?></td>
                            <td>
                                <div style="display:flex; gap:5px; flex-wrap:wrap;">
                                    <?php if (!empty($r['fichier'])): ?>
                                    <a href="?telecharger=<?= (int)$r['rapport_id'] ?>" class="btn btn-primary btn-sm"><i class="fas fa-download"></i> Télécharger</a>
                                    <?php else: ?>—<?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <p style="text-align:center;padding:20px;color:var(--text-muted);">Aucun rapport déposé pour les étudiants que vous encadrez.</p>
            <?php endif; ?>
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
</body>
</html>