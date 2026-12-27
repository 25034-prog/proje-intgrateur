<?php
session_start();
require_once '../config/database.php';
require_once '../config/messages.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
// Suivi des équipes : rappels de réunion, jalons dépassés, alertes d'inactivité
try { require_once __DIR__ . '/../config/suivi.php'; suivi_taches($db); } catch (Throwable $e) { /* ne bloque jamais le tableau de bord */ }
$user_id = $_SESSION['user_id'];
msg_traiter_post($db, (int)$user_id);

// ============================================================
// STATISTIQUES COMPLÈTES
// ============================================================
$stats['total_users'] = $db->query("SELECT COUNT(*) FROM utilisateurs")->fetchColumn();
$stats['total_etudiants'] = $db->query("SELECT COUNT(*) FROM etudiants")->fetchColumn();
$stats['total_enseignants'] = $db->query("SELECT COUNT(*) FROM enseignants")->fetchColumn();
$stats['total_entreprises'] = $db->query("SELECT COUNT(*) FROM entreprises en LEFT JOIN utilisateurs u ON u.id = en.utilisateur_id WHERE u.role IS NULL OR u.role <> 'partenariat'")->fetchColumn();   // sans les fiches des partenaires DevLab

$stats['total_projets'] = $db->query("SELECT COUNT(*) FROM projets")->fetchColumn();
$stats['projets_enseignants_attente'] = $db->query("SELECT COUNT(*) FROM projets WHERE statut = 'en_attente'")->fetchColumn();
$stats['demandes_etudiants_attente'] = $db->query("SELECT COUNT(*) FROM demandes_projet WHERE statut = 'en_attente'")->fetchColumn();
$stats['projets_approuves'] = $db->query("SELECT COUNT(*) FROM projets WHERE statut = 'approuve'")->fetchColumn();

$stats['stages_attente'] = $db->query("SELECT COUNT(*) FROM stages_hors_admin WHERE statut = 'en_attente'")->fetchColumn();
$stats['stages_publies'] = $db->query("SELECT COUNT(*) FROM stages_hors_admin WHERE statut = 'publie'")->fetchColumn();
$stats['stages_valides'] = $db->query("SELECT COUNT(*) FROM stages_admin WHERE statut = 'valide'")->fetchColumn();

$stats['rapports_recus'] = $db->query("SELECT COUNT(*) FROM rapports_stage")->fetchColumn();
$stats['rapports_non_lus'] = $db->query("SELECT COUNT(*) FROM rapports_stage WHERE statut = 'envoye'")->fetchColumn();

// ============================================================
// STATISTIQUES NOTES
// ============================================================
$stats['notes_soumises'] = $db->query("SELECT COUNT(*) FROM notes_groupes WHERE statut = 'soumis'")->fetchColumn();
$stats['notes_publiees'] = $db->query("SELECT COUNT(*) FROM notes_groupes WHERE statut = 'publie'")->fetchColumn();
$stats['notes_total'] = $db->query("SELECT COUNT(*) FROM notes_groupes")->fetchColumn();

// ============================================================
// HISTORIQUE DES DERNIÈRES MODIFICATIONS
// ============================================================

// 1. Derniers projets proposés
require_once __DIR__ . '/../config/co_encadrants.php';
$derniers_projets = $db->query("
    SELECT p.id, p.titre, p.statut, p.date_proposition, " . ce_noms_sql($db) . " AS encadrants
    FROM projets p
    JOIN enseignants e ON p.enseignant_id = e.id
    JOIN utilisateurs u ON e.utilisateur_id = u.id
    ORDER BY p.date_proposition DESC
    LIMIT 5
")->fetchAll();

// 2. Dernières notes soumises (avec détails)
$dernieres_notes = $db->query("
    SELECT n.id, n.note1, n.note2, n.note3, n.note4, n.statut, n.date_saisie,
           eq.nom as equipe_nom, 
           u.nom as enseignant_nom, u.prenom as enseignant_prenom,
           p.titre as projet_titre
    FROM notes_groupes n
    JOIN equipes eq ON n.equipe_id = eq.id
    JOIN projets p ON n.projet_id = p.id
    JOIN enseignants e ON n.enseignant_id = e.id
    JOIN utilisateurs u ON e.utilisateur_id = u.id
    WHERE n.statut != 'brouillon'
    ORDER BY n.date_saisie DESC
    LIMIT 5
")->fetchAll();

// 4. Derniers utilisateurs inscrits
$derniers_utilisateurs = $db->query("
    SELECT u.id, u.nom, u.prenom, u.email, u.role, u.date_creation, e.matricule
    FROM utilisateurs u
    LEFT JOIN etudiants e ON e.utilisateur_id = u.id
    ORDER BY u.date_creation DESC
    LIMIT 5
")->fetchAll();

// 5. Derniers vœux d'étudiants
$derniers_voeux = $db->query("
    SELECT d.id, d.statut, d.date_demande,
           u.nom as etudiant_nom, u.prenom as etudiant_prenom, et.matricule, p.titre as projet_titre
    FROM demandes_projet d
    JOIN etudiants et ON d.etudiant_id = et.id
    JOIN utilisateurs u ON et.utilisateur_id = u.id
    JOIN projets p ON d.projet_id = p.id
    ORDER BY d.date_demande DESC
    LIMIT 5
")->fetchAll();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Administration — SupNum GPIS</title>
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
        .menu-badge { margin-left:auto; background:var(--green-main); color:white; font-size:10px; border-radius:12px; padding:1px 7px; box-shadow:0 2px 6px rgba(45,179,74,0.3); }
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

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 16px;
            margin-bottom: 22px;
        }
        .stat-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-top: 3px solid var(--green-main);
            border-radius: var(--radius);
            padding: 16px;
            cursor: pointer;
            transition: all .2s;
            text-align: center;
        }
        .stat-card:hover { transform: translateY(-3px); box-shadow: var(--shadow-lg); }
        .stat-icon { font-size: 24px; margin-bottom: 8px; color: var(--blue-main); }
        .stat-value { font-size: 28px; font-weight: 700; color: var(--blue-main); }
        .stat-label { font-size: 12px; color: var(--text-muted); }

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
        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.mobile-open { transform: translateX(0); }
            .main-content { margin-left: 0; }
            .page-inner { padding: 16px; }
            .stats-grid { grid-template-columns: repeat(2,1fr); gap: 10px; }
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
        <div class="sb-brand"><img src="logo.png" alt="Logo SupNum" class="sb-logo">
        <div class="sb-brand-text"><div class="sidebar-logo-title">Sup<span>Num</span> <small class="sb-gpis">GPIS</small></div>
        <div class="sidebar-logo-sub">Institut Supérieur du Numérique</div></div></div>
    </div>
    <div class="profile-section">
        <div style="width:44px;height:44px;border-radius:50%;background:white;display:flex;align-items:center;justify-content:center;font-size:20px;font-weight:700;color:var(--blue-dark);">A</div>
        <div class="sidebar-text">
            <div class="profile-name"><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></div>
            <div class="profile-role">Administrateur</div>
        </div>
    </div>
    <?php require_once __DIR__ . '/../config/admin_menu.php'; admin_menu('dashboard.php', ['projets' => $stats['projets_enseignants_attente'] + $stats['demandes_etudiants_attente'], 'stages' => $stats['stages_attente'] + $stats['stages_publies'], 'users' => $stats['total_users']]); ?>
</div>

<!-- ========== MAIN CONTENT ========== -->
<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Administration</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
        <?php
        $__prenom = $_SESSION['user_prenom'] ?? $_SESSION['user_nom'] ?? 'Administrateur';
        echo hero_bloc($__prenom, 'administrateur', [['shield-alt','Administrateur'],['users','Gestion de la plateforme']]);
        $__m = msg_bloc($db, (int)$user_id); echo $__m['html'];
        ?>
        <div class="quick-grid">
            <?= quick_card('utilisateurs.php','users','Utilisateurs','Comptes et rôles') ?>
            <?= quick_card('projets.php','project-diagram','Projets','Attribution et suivi') ?>
            <?= quick_card('rapports_projets.php','file-alt','Rapports projets','Rapports des groupes') ?>
            <?= quick_card('jury.php','gavel','Jury','Nomination des enseignants') ?>
        </div>
        <div class="page-title">Tableau de bord <small>Vue d'ensemble</small></div>

        <!-- Statistiques -->
        <div class="stats-grid">
            <div class="stat-card" onclick="window.location.href='utilisateurs.php'">
                <div class="stat-icon"><i class="fas fa-users"></i></div>
                <div class="stat-value"><?= $stats['total_users'] ?></div>
                <div class="stat-label">Utilisateurs</div>
            </div>
            <div class="stat-card" onclick="window.location.href='utilisateurs.php?role=etudiant'">
                <div class="stat-icon"><i class="fas fa-graduation-cap"></i></div>
                <div class="stat-value"><?= $stats['total_etudiants'] ?></div>
                <div class="stat-label">Étudiants</div>
            </div>
            <div class="stat-card" onclick="window.location.href='projets.php'">
                <div class="stat-icon"><i class="fas fa-project-diagram"></i></div>
                <div class="stat-value"><?= $stats['total_projets'] ?></div>
                <div class="stat-label">Projets totaux</div>
            </div>
            <div class="stat-card" onclick="window.location.href='projets.php#tab-enseignant'">
                <div class="stat-icon"><i class="fas fa-clock"></i></div>
                <div class="stat-value"><?= $stats['projets_enseignants_attente'] ?></div>
                <div class="stat-label">Projets en attente</div>
            </div>
            <div class="stat-card" onclick="window.location.href='projets.php#tab-etudiant'">
                <div class="stat-icon"><i class="fas fa-user-graduate"></i></div>
                <div class="stat-value"><?= $stats['demandes_etudiants_attente'] ?></div>
                <div class="stat-label">Vœux en attente</div>
            </div>
            <div class="stat-card" onclick="window.location.href='stages.php'">
                <div class="stat-icon"><i class="fas fa-briefcase"></i></div>
                <div class="stat-value"><?= $stats['stages_attente'] + $stats['stages_publies'] ?></div>
                <div class="stat-label">Stages en cours</div>
            </div>
            <div class="stat-card" onclick="window.location.href='notes.php'">
                <div class="stat-icon"><i class="fas fa-pen"></i></div>
                <div class="stat-value"><?= $stats['notes_soumises'] ?></div>
                <div class="stat-label">Notes en attente</div>
            </div>
            <div class="stat-card" onclick="window.location.href='notes.php'">
                <div class="stat-icon"><i class="fas fa-check-double"></i></div>
                <div class="stat-value"><?= $stats['notes_publiees'] ?></div>
                <div class="stat-label">Notes publiées</div>
            </div>
           
        </div>

        <!-- ===== HISTORIQUE DES MODIFICATIONS ===== -->

        <!-- 1. Derniers projets -->
        <div class="card">
            <div class="card-header">
                <span class="card-title"> Derniers projets proposés</span>
                <a href="projets.php" class="btn btn-primary btn-sm">Voir tous</a>
            </div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Titre</th><th>Enseignant</th><th>Statut</th><th>Date</th></tr></thead>
                    <tbody>
                        <?php if (empty($derniers_projets)): ?>
                            <tr><td colspan="4" style="text-align:center;padding:20px;color:var(--text-muted);">Aucun projet proposé</td></tr>
                        <?php else: foreach ($derniers_projets as $p): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($p['titre']) ?></strong></td>
                                <td><?= htmlspecialchars($p['encadrants']) ?></td>
                                <td><span class="badge <?= $p['statut'] === 'approuve' ? 'badge-success' : ($p['statut'] === 'rejete' ? 'badge-danger' : 'badge-warning') ?>"><?= $p['statut'] ?></span></td>
                                <td><?= date('d/m/Y H:i', strtotime($p['date_proposition'])) ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- 2. Dernières notes soumises -->
        <div class="card">
            <div class="card-header">
                <span class="card-title">Dernières notes soumises</span>
                <a href="notes.php" class="btn btn-primary btn-sm">Voir toutes</a>
            </div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Groupe</th><th>Projet</th><th>Enseignant</th><th>Total</th><th>Statut</th><th>Date</th></tr></thead>
                    <tbody>
                        <?php if (empty($dernieres_notes)): ?>
                            <tr><td colspan="6" style="text-align:center;padding:20px;color:var(--text-muted);">Aucune note soumise</td></tr>
                        <?php else: foreach ($dernieres_notes as $n): ?>
                            <tr>
                                <td><?= htmlspecialchars($n['equipe_nom']) ?></td>
                                <td><?= htmlspecialchars($n['projet_titre']) ?></td>
                                <td><?= htmlspecialchars($n['enseignant_prenom'] . ' ' . $n['enseignant_nom']) ?></td>
                                <td><strong><?= number_format(($n['note1'] ?? 0) + ($n['note2'] ?? 0) + ($n['note3'] ?? 0) + ($n['note4'] ?? 0), 2) ?> / 20</strong></td>
                                <td><span class="badge <?= $n['statut'] === 'publie' ? 'badge-publie' : 'badge-info' ?>"><?= $n['statut'] ?></span></td>
                                <td><?= date('d/m/Y H:i', strtotime($n['date_saisie'])) ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- 4. Derniers vœux d'étudiants -->
        <div class="card">
            <div class="card-header">
                <span class="card-title">🎓 Derniers vœux d'étudiants</span>
                <a href="projets.php#tab-etudiant" class="btn btn-primary btn-sm">Voir tous</a>
            </div>
            <div class="table-wrap">
                <table>
                   <thead><tr><th>Étudiant</th><th>Matricule</th><th>Projet</th><th>Statut</th><th>Date</th></tr></thead>
<tbody>
    <?php if (empty($derniers_voeux)): ?>
        <tr><td colspan="5" style="text-align:center;padding:20px;color:var(--text-muted);">Aucun vœu</td></tr>
    <?php else: foreach ($derniers_voeux as $v): ?>
        <tr>
            <td><?= htmlspecialchars($v['etudiant_prenom'] . ' ' . $v['etudiant_nom']) ?></td>
            <td><?= htmlspecialchars($v['matricule'] ?? '—') ?></td>
            <td><?= htmlspecialchars($v['projet_titre']) ?></td>
            <td><span class="badge <?= $v['statut'] === 'acceptee' ? 'badge-success' : ($v['statut'] === 'refusee' ? 'badge-danger' : 'badge-warning') ?>"><?= $v['statut'] ?></span></td>
            <td><?= date('d/m/Y H:i', strtotime($v['date_demande'])) ?></td>
        </tr>
    <?php endforeach; endif; ?>
</tbody>
                </table>
            </div>
        </div>

        <!-- 5. Derniers utilisateurs inscrits -->
        <div class="card">
            <div class="card-header">
                <span class="card-title">👥 Derniers utilisateurs inscrits</span>
                <a href="utilisateurs.php" class="btn btn-primary btn-sm">Voir tous</a>
            </div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Matricule</th><th>Nom</th><th>Prénom</th><th>Email</th><th>Rôle</th><th>Date</th></tr></thead>
                    <tbody>
                        <?php if (empty($derniers_utilisateurs)): ?>
                            <tr><td colspan="6" style="text-align:center;padding:20px;color:var(--text-muted);">Aucun utilisateur</td></tr>
                        <?php else: foreach ($derniers_utilisateurs as $u): ?>
                            <tr>
                                <td><?= htmlspecialchars($u['matricule'] ?? '—') ?></td>
                                <td><?= htmlspecialchars($u['nom']) ?></td>
                                <td><?= htmlspecialchars($u['prenom']) ?></td>
                                <td><?= htmlspecialchars($u['email']) ?></td>
                                <td><span class="badge badge-info"><?= $u['role'] ?></span></td>
                                <td><?= date('d/m/Y H:i', strtotime($u['date_creation'])) ?></td>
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
</script>
<script src="../assets/responsive.js"></script>
<script src="../assets/dashboard.js"></script>
</body>
</html>