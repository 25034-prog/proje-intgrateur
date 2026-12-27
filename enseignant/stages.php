<?php
session_start();
require_once '../config/database.php';
require_once '../config/jury_stage.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'enseignant') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
if (function_exists('sj_installer')) sj_installer($db);
require_once __DIR__ . '/../config/jury.php';
$est_jury = est_jury($db, (int)$_SESSION['user_id']);
$user_id = $_SESSION['user_id'];

// Récupérer l'ID de l'enseignant connecté
$stmt = $db->prepare("SELECT id FROM enseignants WHERE utilisateur_id = ?");
$stmt->execute([$user_id]);
$enseignant_id = $stmt->fetchColumn();

if (!$enseignant_id) {
    die("Profil enseignant incomplet. Veuillez contacter l'administrateur.");
}

$message = '';
$error = '';

// ============================================================
// TRAITEMENT : Accepter une demande d'encadrement (avec dates)
// ============================================================
if (isset($_POST['accepter_demande'])) {
    $demande_id = intval($_POST['accepter_demande']);
    $date_debut = trim($_POST['date_debut_' . $demande_id] ?? '');
    $date_fin = trim($_POST['date_fin_' . $demande_id] ?? '');
    
    if (empty($date_debut) || empty($date_fin)) {
        $error = "❌ Les dates de début et de fin sont obligatoires.";
    } else {
        $d1 = DateTime::createFromFormat('Y-m-d', $date_debut);
        $d2 = DateTime::createFromFormat('Y-m-d', $date_fin);
        if (!$d1 || !$d2 || $d1 > $d2) {
            $error = "❌ Dates invalides. La date de fin doit être postérieure à la date de début.";
        } else {
            try {
                $db->beginTransaction();

                $stmt = $db->prepare("
                    SELECT id, stage_admin_id 
                    FROM demandes_encadrement 
                    WHERE id = ? AND enseignant_id = ? AND statut = 'en_attente'
                ");
                $stmt->execute([$demande_id, $enseignant_id]);
                $demande = $stmt->fetch();
                if (!$demande) {
                    throw new Exception("Demande introuvable ou déjà traitée.");
                }

                $stmt = $db->prepare("UPDATE demandes_encadrement SET statut = 'acceptee' WHERE id = ?");
                $stmt->execute([$demande_id]);

                $stmt = $db->prepare("
                    UPDATE stages_admin 
                    SET enseignant_id = ?, date_debut = ?, date_fin = ? 
                    WHERE id = ?
                ");
                $stmt->execute([$enseignant_id, $date_debut, $date_fin, $demande['stage_admin_id']]);

                $db->commit();
                notif_etudiant_stage_admin($db, (int)$demande['stage_admin_id'], 'Vous êtes encadré(e)', "Votre encadrant est " . nom_enseignant($db, (int)$enseignant_id) . ". Période du stage : " . date('d/m/Y', strtotime($date_debut)) . " au " . date('d/m/Y', strtotime($date_fin)) . ".");
                $message = "✅ Demande d'encadrement acceptée avec succès ! Dates enregistrées.";
            } catch (Exception $e) {
                $db->rollBack();
                $error = "❌ Erreur : " . msg_erreur($e);
            }
        }
    }
}

// ============================================================
// TRAITEMENT : Refuser une demande d'encadrement
// ============================================================
if (isset($_GET['refuser_demande'])) {
    $demande_id = intval($_GET['refuser_demande']);
    try {
        $db->beginTransaction();
        $stmt = $db->prepare("
            SELECT id FROM demandes_encadrement 
            WHERE id = ? AND enseignant_id = ? AND statut = 'en_attente'
        ");
        $stmt->execute([$demande_id, $enseignant_id]);
        if (!$stmt->fetch()) {
            throw new Exception("Demande introuvable ou déjà traitée.");
        }
        $stmt = $db->prepare("UPDATE demandes_encadrement SET statut = 'refusee' WHERE id = ?");
        $stmt->execute([$demande_id]);
        $db->commit();
        $qs = $db->prepare("SELECT stage_admin_id FROM demandes_encadrement WHERE id = ?"); $qs->execute([$demande_id]);
        if ($sid = $qs->fetchColumn()) notif_etudiant_stage_admin($db, (int)$sid, 'Encadrant : demande refusée', "L'enseignant proposé n'a pas pu accepter d'encadrer votre stage. L'administration va vous proposer un autre encadrant.");
        $message = "❌ Demande d'encadrement refusée.";
    } catch (Exception $e) {
        $db->rollBack();
        $error = "❌ " . msg_erreur($e);
    }
}

// ============================================================
// RÉCUPÉRATION DES DONNÉES
// ============================================================

// 1) Demandes d'encadrement en attente
$demandes = $db->prepare("
    SELECT de.*, 
           s.type_stage, s.entreprise_id, 
           u.nom AS etudiant_nom, u.prenom AS etudiant_prenom, et.matricule AS etudiant_matricule,
           e.nom_entreprise
    FROM demandes_encadrement de
    JOIN stages_admin s ON de.stage_admin_id = s.id
    JOIN etudiants et ON s.etudiant_id = et.id
    JOIN utilisateurs u ON et.utilisateur_id = u.id
    LEFT JOIN entreprises e ON s.entreprise_id = e.id
    WHERE de.enseignant_id = ? AND de.statut = 'en_attente'
    ORDER BY de.date_demande DESC
");
$demandes->execute([$enseignant_id]);
$demandes = $demandes->fetchAll();

// 2) Stages déjà encadrés (acceptés)
$stages = $db->prepare("
    SELECT s.*, 
           u.nom AS etudiant_nom, u.prenom AS etudiant_prenom, et.matricule AS etudiant_matricule,
           e.nom_entreprise 
    FROM stages_admin s
    JOIN etudiants et ON s.etudiant_id = et.id
    JOIN utilisateurs u ON et.utilisateur_id = u.id
    LEFT JOIN entreprises e ON s.entreprise_id = e.id
    WHERE s.enseignant_id = ?
    ORDER BY s.date_debut DESC
");
$stages->execute([$enseignant_id]);
$stages = $stages->fetchAll();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Stages — Enseignant</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* ... styles identiques ... */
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

        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        thead th {
            background: var(--blue-main);
            color: white;
            padding: 11px 14px;
            text-align: left;
            font-size: 12px;
            font-weight: 600;
        }
        td { padding: 11px 14px; border-bottom: 1px solid var(--border); }
        tr:hover td { background: var(--blue-light); }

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
        .btn-danger { background: #dc2626; color: white; }
        .btn-danger:hover { background: #b91c1c; }
        .btn-sm { padding: 4px 10px; font-size: 11px; }

        .alert { padding: 12px 16px; border-radius: 12px; margin-bottom: 20px; font-size: 13px; }
        .alert-success { background: #d1fae5; color: #065f46; border: 1px solid #a7f3d0; }
        .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }

        input[type="date"] {
            padding: 5px 8px;
            border: 1px solid var(--border);
            border-radius: 4px;
            background: var(--bg);
            color: var(--text);
            font-family: inherit;
            width: 100%;
        }
        input[type="date"]:focus {
            outline: none;
            border-color: var(--green-main);
        }
        input[type="number"] {
            width: 50px;
            padding: 2px 4px;
            border: 1px solid var(--border);
            border-radius: 4px;
            background: var(--bg);
            color: var(--text);
            font-family: inherit;
        }
        input[type="number"]:focus {
            outline: none;
            border-color: var(--green-main);
        }

        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.mobile-open { transform: translateX(0); }
            .main-content { margin-left: 0; }
            .page-inner { padding: 16px; }
            table td, table th { padding: 6px 8px; }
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
        <a href="stages.php" class="menu-item active"><i class="fas fa-briefcase"></i><span>Stages</span></a>
        <?php if (!empty($est_jury)): ?><a href="notes.php" class="menu-item"><i class="fas fa-pen"></i><span>Note du jury</span></a><?php endif; ?>
        
        <?php if (est_jury_stage($db, (int)$_SESSION['user_id'])): ?><a href="notes_stage.php" class="menu-item"><i class="fas fa-user-tie"></i><span>Note jury stage</span></a><?php endif; ?>
        <div class="s-label">Compte</div>
        <a href="../logout.php" class="menu-item"><i class="fas fa-sign-out-alt"></i><span>Déconnexion</span></a>
    </div>
</div>

<!-- ========== MAIN CONTENT ========== -->
<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Stages</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Enseignant') ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
        <div class="page-title">Gestion des stages</div>

        <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <!-- ========== SECTION : Demandes d'encadrement ========== -->
        <div class="card">
            <div class="card-header">
                <span class="card-title"> Demandes d'encadrement en attente</span>
                <span class="badge badge-warning"><?= count($demandes) ?></span>
            </div>
            <?php if (!empty($demandes)): ?>
                <form method="POST" action="">
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Étudiant</th>
                                    <th>Matricule</th>
                                    <th>Stage</th>
                                    <th>Entreprise</th>
                                    <th>Date de début</th>
                                    <th>Date de fin</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($demandes as $d): ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($d['etudiant_prenom'] . ' ' . $d['etudiant_nom']) ?></strong></td>
                                    <td><?= htmlspecialchars($d['etudiant_matricule'] ?? '—') ?></td>
                                    <td><?= htmlspecialchars($d['type_stage']) ?></td>
                                    <td><?= htmlspecialchars($d['nom_entreprise'] ?? '—') ?></td>
                                    <td>
                                        <input type="date" name="date_debut_<?= $d['id'] ?>" required>
                                    </td>
                                    <td>
                                        <input type="date" name="date_fin_<?= $d['id'] ?>" required>
                                    </td>
                                    <td>
                                        <button type="submit" name="accepter_demande" value="<?= $d['id'] ?>" class="btn btn-green btn-sm" onclick="return confirm('Accepter cette demande avec ces dates ?')">
                                            <i class="fas fa-check"></i> Accepter
                                        </button>
                                        <a href="?refuser_demande=<?= $d['id'] ?>" class="btn btn-danger btn-sm" onclick="return confirm('Refuser cette demande ?')">
                                            <i class="fas fa-times"></i> Refuser
                                        </a>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </form>
            <?php else: ?>
                <p style="text-align:center;padding:20px;color:var(--text-muted);">Aucune demande d'encadrement en attente.</p>
            <?php endif; ?>
        </div>

        <!-- ========== SECTION : Stages encadrés ========== -->
        <div class="card">
            <div class="card-header">
                <span class="card-title"> Stages que vous encadrez</span>
                <span class="badge badge-info"><?= count($stages) ?></span>
            </div>
            <?php if (!empty($stages)): ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Étudiant</th>
                                <th>Matricule</th>
                                <th>Entreprise</th>
                                <th>Type</th>
                                <th>Début</th>
                                <th>Fin</th>
                                <th>Statut</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($stages as $s): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($s['etudiant_prenom'] . ' ' . $s['etudiant_nom']) ?></strong></td>
                                <td><?= htmlspecialchars($s['etudiant_matricule'] ?? '—') ?></td>
                                <td><?= htmlspecialchars($s['nom_entreprise'] ?? '—') ?></td>
                                <td><span class="badge badge-info"><?= htmlspecialchars($s['type_stage']) ?></span></td>
                                <td><?= $s['date_debut'] ? date('d/m/Y', strtotime($s['date_debut'])) : '—' ?></td>
                                <td><?= $s['date_fin'] ? date('d/m/Y', strtotime($s['date_fin'])) : '—' ?></td>
                                <td>
                                    <?php
                                    $badge = 'badge-warning';
                                    if ($s['statut'] === 'valide') { $badge = 'badge-success'; }
                                    elseif ($s['statut'] === 'rejete') { $badge = 'badge-danger'; }
                                    ?>
                                    <span class="badge <?= $badge ?>"><?= $s['statut'] ?></span>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p style="text-align:center;padding:20px;color:var(--text-muted);">Vous n'encadrez aucun stage pour le moment.</p>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
// Toggle sidebar
document.getElementById('toggleBtn').addEventListener('click', function() {
    document.getElementById('sidebar').classList.toggle('collapsed');
    document.getElementById('mainContent').classList.toggle('expanded');
});

// Thème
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