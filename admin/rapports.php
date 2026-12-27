<?php
session_start();
require_once '../config/database.php';
require_once '../config/rapport_stage.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
rs_installer($db);
$message = '';
$error = '';

// Téléchargement du rapport déposé par l'étudiant
if (isset($_GET['telecharger'])) {
    $q = $db->prepare("SELECT * FROM rapports_stage WHERE id = ?"); $q->execute([(int)$_GET['telecharger']]);
    if ($r0 = $q->fetch()) rs_telecharger($r0);
    http_response_code(404); echo "Rapport introuvable."; exit;
}

// ============================================================
// IMPRESSION D'UN RAPPORT (affichage dédié)
// ============================================================
if (isset($_GET['imprimer'])) {
    $id = intval($_GET['imprimer']);
    $stmt = $db->prepare("
        SELECT r.*, 
               u.nom as etudiant_nom, u.prenom as etudiant_prenom,
               COALESCE(e1.nom_entreprise, e2.nom_entreprise) AS nom_entreprise,
               COALESCE(sa.type_stage, sh.type_stage) AS type_stage,
               COALESCE(sa.matricule, sh.matricule) AS matricule
        FROM rapports_stage r
        JOIN etudiants et ON r.etudiant_id = et.id
        JOIN utilisateurs u ON et.utilisateur_id = u.id
        LEFT JOIN stages_admin sa ON r.stage_admin_id = sa.id
        LEFT JOIN entreprises e1 ON sa.entreprise_id = e1.id
        LEFT JOIN stages_hors_admin sh ON r.stage_hors_admin_id = sh.id
        LEFT JOIN entreprises e2 ON sh.entreprise_id = e2.id
        WHERE r.id = ?
    ");
    $stmt->execute([$id]);
    $r = $stmt->fetch();
    if (!$r) {
        die("Rapport introuvable.");
    }
    // Marquer comme imprimé
    $upd = $db->prepare("UPDATE rapports_stage SET statut = 'imprime' WHERE id = ?");
    $upd->execute([$id]);

    // Page d'impression
    ?>
    <!DOCTYPE html>
    <html lang="fr">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Rapport de stage - Impression</title>
        <style>
            * { margin:0; padding:0; box-sizing:border-box; }
            body { font-family: 'Arial', sans-serif; background: #fff; color: #0d2461; padding: 40px; max-width: 900px; margin: 0 auto; line-height: 1.6; }
            .header { text-align: center; padding-bottom: 20px; border-bottom: 3px solid #0d2461; margin-bottom: 25px; }
            .header h1 { font-size: 28px; color: #0d2461; letter-spacing: 1px; }
            .header h1 span { color: #2db34a; }
            .header p { color: #5a74b5; font-size: 14px; margin-top: 5px; }
            .info-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px 30px; background: #f0f4fb; padding: 18px 22px; border-radius: 10px; margin-bottom: 25px; }
            .info-grid .label { font-weight: 600; color: #0d2461; }
            .info-grid .value { color: #1a3a8f; }
            .section-title { font-size: 18px; font-weight: 700; color: #0d2461; border-bottom: 2px solid #c8d4f0; padding-bottom: 8px; margin: 20px 0 12px 0; }
            .content-box { background: #fafbff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 16px 20px; margin-bottom: 18px; min-height: 80px; white-space: pre-wrap; word-wrap: break-word; }
            .notes-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; margin: 15px 0; }
            .note-item { background: #eef2fb; padding: 12px 16px; border-radius: 8px; text-align: center; }
            .note-item .label { font-weight: 600; color: #0d2461; font-size: 13px; }
            .note-item .value { font-size: 22px; font-weight: 700; color: #1a3a8f; }
            .footer { margin-top: 30px; padding-top: 20px; border-top: 2px solid #c8d4f0; text-align: center; font-size: 12px; color: #5a74b5; }
            .print-btn { display: inline-block; background: #0d2461; color: white; padding: 10px 24px; border: none; border-radius: 8px; font-size: 15px; cursor: pointer; font-weight: 600; margin-top: 20px; }
            .print-btn:hover { background: #1a3a8f; }
            @media print { .no-print { display: none !important; } body { padding: 20px; } .info-grid { background: #f0f4fb; } .content-box { border-color: #ccc; } }
        </style>
    <link rel="stylesheet" href="../assets/theme.css">
</head>
    <body>
        <div class="header">
            <h1>Sup<span>Num</span></h1>
            <p>Institut Supérieur du Numérique — Rapport de stage</p>
        </div>

        <div class="info-grid">
            <div><span class="label">Étudiant :</span> <span class="value"><?= htmlspecialchars($r['etudiant_prenom'] . ' ' . $r['etudiant_nom']) ?></span></div>
            <div><span class="label">Matricule :</span> <span class="value"><?= htmlspecialchars($r['matricule'] ?? '—') ?></span></div>
            <div><span class="label">Entreprise :</span> <span class="value"><?= htmlspecialchars($r['nom_entreprise'] ?? '—') ?></span></div>
            <div><span class="label">Type de stage :</span> <span class="value"><?= htmlspecialchars($r['type_stage'] ?? '—') ?></span></div>
            <div><span class="label">Date du rapport :</span> <span class="value"><?= date('d/m/Y à H:i', strtotime($r['date_depot'])) ?></span></div>
            <div><span class="label">Statut :</span> <span class="value"><?= htmlspecialchars($r['statut']) ?></span></div>
        </div>

        <div class="section-title"> Contenu du rapport</div>
        <div class="content-box"><?= nl2br(htmlspecialchars($r['contenu'] ?? 'Aucun contenu')) ?></div>

        <div style="text-align:center; margin-top:30px;">
            <button class="print-btn no-print" onclick="window.print()"><i class="fas fa-print"></i> Imprimer</button>
            <button class="print-btn no-print" style="background:#5a74b5;" onclick="window.close()"><i class="fas fa-times"></i> Fermer</button>
        </div>

        <div class="footer">
            Document généré par SupNum — Tous droits réservés &copy; <?= date('Y') ?>
        </div>
    </body>
    </html>
    <?php
    exit;
}

// ============================================================
// RÉCUPÉRATION DE TOUS LES RAPPORTS
// ============================================================
$sql = "
    SELECT r.*, 
           u.nom AS etudiant_nom, u.prenom AS etudiant_prenom,
           COALESCE(e1.nom_entreprise, e2.nom_entreprise) AS nom_entreprise,
           COALESCE(sa.type_stage, sh.type_stage) AS type_stage,
           COALESCE(sa.matricule, sh.matricule) AS matricule,
           sa.id AS admin_id,
           sh.id AS hors_admin_id
    FROM rapports_stage r
    JOIN etudiants et ON r.etudiant_id = et.id
    JOIN utilisateurs u ON et.utilisateur_id = u.id
    LEFT JOIN stages_admin sa ON r.stage_admin_id = sa.id
    LEFT JOIN entreprises e1 ON sa.entreprise_id = e1.id
    LEFT JOIN stages_hors_admin sh ON r.stage_hors_admin_id = sh.id
    LEFT JOIN entreprises e2 ON sh.entreprise_id = e2.id
    ORDER BY r.date_depot DESC
";
$rapports = $db->query($sql)->fetchAll();

// Statistiques
$nb_total = count($rapports);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rapports de stage — Administration</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* ===== STYLES (identiques aux autres pages admin) ===== */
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
        <div style="width:44px;height:44px;border-radius:50%;background:white;display:flex;align-items:center;justify-content:center;font-size:20px;font-weight:700;color:var(--blue-dark);">A</div>
        <div class="sidebar-text"><div class="profile-name"><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></div><div class="profile-role">Administrateur</div></div>
    </div>
    <?php require_once __DIR__ . '/../config/admin_menu.php'; admin_menu('rapports.php', []); ?>
</div>

<!-- ========== MAIN CONTENT ========== -->
<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left"><button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button><div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Rapports de stage</span></div></div></div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info"><span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></span></div>
        </div>
    </nav>

    <div class="page-inner">
        <div class="page-title"> Rapports de stage</div>

        <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <!-- STATS -->
        <div class="stats-grid">
            <div class="stat-card"><div class="stat-icon"><i class="fas fa-file-pdf"></i></div><div class="stat-value"><?= $nb_total ?></div><div class="stat-label">Total des rapports</div></div>
        </div>

        <!-- LISTE DES RAPPORTS (sans colonne Statut, sans liste déroulante) -->
        <div class="card">
            <div class="card-header"><span class="card-title">Tous les rapports déposés</span></div>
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
                            <th>Fichier</th>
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
                            <td><?= !empty($r['fichier']) ? htmlspecialchars($r['nom_original'] ?? 'rapport') . ' <small style="color:var(--text-muted);">(' . rs_taille((int)$r['taille']) . ')</small>' : '—' ?></td>
                            <td>
                                <div style="display:flex; gap:5px; flex-wrap:wrap;">
                                    <?php if (!empty($r['fichier'])): ?>
                                    <a href="?telecharger=<?= (int)$r['id'] ?>" class="btn btn-primary btn-sm"><i class="fas fa-download"></i> Télécharger</a>
                                    <?php elseif (!empty($r['contenu'])): ?>
                                    <a href="?imprimer=<?= (int)$r['id'] ?>" target="_blank" class="btn btn-primary btn-sm"><i class="fas fa-eye"></i> Voir</a>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <p style="text-align:center;padding:20px;color:var(--text-muted);">Aucun rapport déposé.</p>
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