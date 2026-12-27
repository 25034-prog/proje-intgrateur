<?php
session_start();
require_once '../config/database.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'entreprise') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
$user_id = $_SESSION['user_id'];

// Récupérer l'entreprise
$stmt = $db->prepare("SELECT id, nom_entreprise FROM entreprises WHERE utilisateur_id = ?");
$stmt->execute([$user_id]);
$entreprise = $stmt->fetch();
$entreprise_id = $entreprise['id'] ?? 0;
$entreprise_nom = $entreprise['nom_entreprise'] ?? '';

if ($entreprise_id == 0) {
    die("❌ Vous n'êtes pas enregistré en tant qu'entreprise.");
}

$message = '';
$error = '';

// ============================================================
// TRAITEMENT : Choisir un étudiant (action GET)
// ============================================================
if (isset($_GET['choisir'])) {
    $stage_id = intval($_GET['choisir']);
    
    $stmt = $db->prepare("
        SELECT ps.stage_hors_admin_id 
        FROM publications_stages ps
        WHERE ps.stage_hors_admin_id = ? AND ps.entreprise_id = ?
    ");
    $stmt->execute([$stage_id, $entreprise_id]);
    if (!$stmt->fetch()) {
        $error = "❌ Ce stage n'est pas disponible pour votre entreprise.";
    } else {
        $stmt = $db->prepare("SELECT statut FROM stages_hors_admin WHERE id = ?");
        $stmt->execute([$stage_id]);
        $stage = $stmt->fetch();
        if (!$stage || $stage['statut'] !== 'publie') {
            $error = "❌ Ce stage n'est plus disponible.";
        } else {
            try {
                $db->beginTransaction();
                $stmt = $db->prepare("
                    UPDATE stages_hors_admin 
                    SET entreprise_id = ?, statut = 'valide' 
                    WHERE id = ?
                ");
                $stmt->execute([$entreprise_id, $stage_id]);
                
                $stmt = $db->prepare("DELETE FROM publications_stages WHERE stage_hors_admin_id = ?");
                $stmt->execute([$stage_id]);
                
                $db->commit();
                if (!function_exists('notif_etudiant')) require_once __DIR__ . '/../config/jury_stage.php';
                notif_etudiant_stage_hors($db, (int)$stage_id, 'Une entreprise vous a choisi', ($entreprise_nom !== '' ? $entreprise_nom : "Une entreprise") . " vous a choisi pour votre stage. Son nom s'affiche maintenant dans la page Stages.");
                $message = "✅ Étudiant choisi avec succès ! Le stage est maintenant validé.";
            } catch (PDOException $e) {
                $db->rollBack();
                $error = "❌ Erreur lors du choix : " . msg_erreur($e);
            }
        }
    }
    header('Location: stages.php' . ($message ? '?msg=choisi' : '') . (!empty($error) ? '&error=1' : ''));
    exit;
}

// Gestion des messages après redirection
if (isset($_GET['msg']) && $_GET['msg'] === 'choisi') {
    $message = "✅ Étudiant choisi avec succès ! Le stage est maintenant validé.";
}
if (isset($_GET['error'])) {
    $error = "❌ Une erreur est survenue. Veuillez réessayer.";
}

// ============================================================
// FILTRE PAR ANNÉE (historique)
// ============================================================
// L'entreprise choisit elle-même l'année (ou une période « de … à … »)
$a_get = function ($k) { $v = trim((string)($_GET[$k] ?? '')); return (ctype_digit($v) && (int)$v >= 1990 && (int)$v <= 2100) ? (int)$v : null; };
$annee_debut = $a_get('annee_debut') ?? $a_get('annee');
$annee_fin = $a_get('annee_fin');
if ($annee_debut && $annee_fin && $annee_fin < $annee_debut) { [$annee_debut, $annee_fin] = [$annee_fin, $annee_debut]; }
if (!$annee_debut && $annee_fin) { $annee_debut = $annee_fin; }
$annee_filtre = $annee_debut;                       // compatibilité
$annee_max = $annee_fin ?: $annee_debut;

// Récupérer les années disponibles pour les stages validés de cette entreprise
$annees_disponibles = [];
$sql_annees = "SELECT DISTINCT YEAR(sh.date_demande) as annee FROM stages_hors_admin sh JOIN etudiants et ON sh.etudiant_id = et.id JOIN utilisateurs u ON et.utilisateur_id = u.id WHERE sh.entreprise_id = ? AND sh.statut = 'valide' ORDER BY annee DESC";
$stmt = $db->prepare($sql_annees);
$stmt->execute([$entreprise_id]);
$annees_disponibles = $stmt->fetchAll(PDO::FETCH_COLUMN);

// Statistiques par année (nombre de stagiaires)
$stats_annees = [];
if (!empty($annees_disponibles)) {
    foreach ($annees_disponibles as $a) {
        $stmt = $db->prepare("SELECT COUNT(*) FROM stages_hors_admin sh JOIN etudiants et ON sh.etudiant_id = et.id JOIN utilisateurs u ON et.utilisateur_id = u.id WHERE sh.entreprise_id = ? AND sh.statut = 'valide' AND YEAR(sh.date_demande) = ?");
        $stmt->execute([$entreprise_id, $a]);
        $stats_annees[$a] = $stmt->fetchColumn();
    }
}

// ============================================================
// RÉCUPÉRATION DES DONNÉES
// ============================================================

// --- COMPTER LES STAGES DISPONIBLES (pour le badge) ---
$stmt = $db->prepare("
    SELECT COUNT(*) 
    FROM publications_stages ps
    JOIN stages_hors_admin sh ON ps.stage_hors_admin_id = sh.id
    WHERE ps.entreprise_id = ? AND sh.statut = 'publie'
");
$stmt->execute([$entreprise_id]);
$nb_disponibles = $stmt->fetchColumn();

// --- Recherche pour la section "Stages que vous avez choisis" ---
$search_choisis = isset($_GET['search_choisis']) ? trim($_GET['search_choisis']) : '';
$params_choisis = [$entreprise_id];
$sql_choisis = "
    SELECT sh.*, 
           u.nom as etudiant_nom, u.prenom as etudiant_prenom
    FROM stages_hors_admin sh
    JOIN etudiants et ON sh.etudiant_id = et.id
    JOIN utilisateurs u ON et.utilisateur_id = u.id
    WHERE sh.entreprise_id = ? AND sh.statut = 'valide'
";
if ($annee_debut) {
    $sql_choisis .= " AND YEAR(sh.date_demande) BETWEEN ? AND ?";
    $params_choisis[] = $annee_debut;
    $params_choisis[] = $annee_max;
}
if (!empty($search_choisis)) {
    $sql_choisis .= " AND sh.matricule LIKE ?";
    $params_choisis[] = "%$search_choisis%";
}
$sql_choisis .= " ORDER BY sh.date_demande DESC";
$stmt = $db->prepare($sql_choisis);
$stmt->execute($params_choisis);
$stages = $stmt->fetchAll();

// --- Recherche pour la section "Étudiants en recherche" ---
$search_disponibles = isset($_GET['search_disponibles']) ? trim($_GET['search_disponibles']) : '';
$params_disponibles = [$entreprise_id];
$sql_disponibles = "
    SELECT ps.stage_hors_admin_id, sh.*, u.nom as etudiant_nom, u.prenom as etudiant_prenom
    FROM publications_stages ps
    JOIN stages_hors_admin sh ON ps.stage_hors_admin_id = sh.id
    JOIN etudiants et ON sh.etudiant_id = et.id
    JOIN utilisateurs u ON et.utilisateur_id = u.id
    WHERE ps.entreprise_id = ? AND sh.statut = 'publie'
";
if (!empty($search_disponibles)) {
    $sql_disponibles .= " AND (sh.matricule LIKE ? OR u.nom LIKE ? OR u.prenom LIKE ?)";
    $params_disponibles[] = "%$search_disponibles%";
    $params_disponibles[] = "%$search_disponibles%";
    $params_disponibles[] = "%$search_disponibles%";
}
$sql_disponibles .= " ORDER BY sh.date_demande DESC";
$stmt = $db->prepare($sql_disponibles);
$stmt->execute($params_disponibles);
$disponibles = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Stages — Entreprise</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* ===== STYLES (identiques) ===== */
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

        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        thead th {
            background: var(--blue-main);
            color: white;
            padding: 11px 14px;
            text-align: left;
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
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
        .badge-info { background: #dbeafe; color: #1e40af; }
        .badge-danger { background: #fee2e2; color: #991b1b; }
        .badge-secondary { background: #e2e8f0; color: #475569; }
        .badge-primary { background: var(--blue-main); color: white; }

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
        .btn-outline { background: transparent; border: 1px solid var(--border); color: var(--text); }
        .btn-outline:hover { background: var(--blue-light); }
        .btn-sm { padding: 4px 10px; font-size: 11px; }

        .alert { padding: 12px 16px; border-radius: 12px; margin-bottom: 20px; font-size: 13px; }
        .alert-success { background: #d1fae5; color: #065f46; border: 1px solid #a7f3d0; }
        .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
        .alert-info { background: #dbeafe; color: #1e40af; border: 1px solid #bfdbfe; }
        .empty-state {
            text-align: center;
            padding: 40px 20px;
            color: var(--text-muted);
        }
        .empty-state i { font-size: 48px; margin-bottom: 15px; display: block; }

        .search-bar {
            display: flex;
            gap: 10px;
            margin-bottom: 15px;
            flex-wrap: wrap;
            align-items: center;
        }
        .search-bar input {
            flex: 1;
            min-width: 200px;
            padding: 10px 14px;
            border: 2px solid var(--border);
            border-radius: var(--radius-sm);
            background: var(--bg);
            color: var(--text);
            font-family: inherit;
            font-size: 14px;
            transition: border-color 0.3s, box-shadow 0.3s;
        }
        .search-bar input:focus {
            outline: none;
            border-color: var(--green-main);
            box-shadow: 0 0 0 3px rgba(45,179,74,0.15);
        }
        .search-bar .btn { padding: 10px 20px; }
        .search-bar .btn-outline { border: 2px solid var(--border); }

        .historique-filtre {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
            margin: 10px 0 15px 0;
            padding: 10px 15px;
            background: var(--blue-light);
            border-radius: var(--radius-sm);
            border: 1px solid var(--border);
        }
        .historique-filtre .label {
            font-weight: 600;
            color: var(--text-sec);
            font-size: 14px;
        }
        .historique-filtre .annee-btn {
            padding: 4px 12px;
            border-radius: 20px;
            border: 1px solid var(--border);
            background: var(--surface);
            color: var(--text);
            font-size: 13px;
            font-weight: 500;
            cursor: pointer;
            transition: all .2s;
            text-decoration: none;
        }
        .historique-filtre .annee-btn:hover {
            background: var(--blue-main);
            color: white;
            border-color: var(--blue-main);
        }
        .historique-filtre .annee-btn.active {
            background: var(--blue-main);
            color: white;
            border-color: var(--blue-main);
        }
        .historique-filtre .annee-btn .count {
            background: rgba(255,255,255,0.2);
            padding: 0 6px;
            border-radius: 10px;
            margin-left: 4px;
        }
        .historique-filtre .annee-btn:hover .count {
            background: rgba(255,255,255,0.3);
        }

        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.mobile-open { transform: translateX(0); }
            .main-content { margin-left: 0; }
            .page-inner { padding: 16px; }
            .search-bar input { min-width: 150px; }
            .historique-filtre { flex-direction: column; align-items: stretch; }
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

<!-- ===== SIDEBAR ===== -->
<div class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <div class="sb-brand"><img src="logo.png" alt="Logo SupNum" class="sb-logo">
        <div class="sb-brand-text"><div class="sidebar-logo-title">Sup<span>Num</span> <small class="sb-gpis">GPIS</small></div>
        <div class="sidebar-logo-sub">Institut Supérieur du Numérique</div></div></div>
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
        <a href="dashboard.php" class="menu-item"><i class="fas fa-tachometer-alt"></i><span>Tableau de bord</span></a>
        <a href="stages.php" class="menu-item active"><i class="fas fa-briefcase"></i><span>Stages disponibles</span>
            <span class="menu-badge"><?= $nb_disponibles ?></span>
        </a>
        <a href="conventions_stage.php" class="menu-item"><i class="fas fa-file-contract"></i><span>Conventions de stage</span></a>
        <div class="s-label">Compte</div>
        <a href="signature.php" class="menu-item"><i class="fas fa-signature"></i><span>Signature et tampon</span></a>
        <a href="../logout.php" class="menu-item"><i class="fas fa-sign-out-alt"></i><span>Déconnexion</span></a>
    </div>
</div>

<!-- ===== MAIN CONTENT ===== -->
<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Stages disponibles</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars($entreprise_nom) ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
        <div class="page-title">Stages disponibles</div>

        <?php if ($message): ?>
            <div class="alert alert-success"><?= htmlspecialchars($message) ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <!-- ===== SECTION : Étudiants en recherche de stage ===== -->
        <div class="card">
            <div class="card-header">
                <span class="card-title"> Étudiants en recherche de stage</span>
                <span class="badge badge-info"><?= count($disponibles) ?></span>
            </div>

            <div class="search-bar">
                <form method="GET" action="" style="display:flex; gap:10px; flex-wrap:wrap; width:100%;">
                    <input type="text" name="search_disponibles" placeholder="Rechercher par matricule ou nom..." value="<?= htmlspecialchars($search_disponibles) ?>">
                    <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> Rechercher</button>
                    <?php if (!empty($search_disponibles)): ?>
                        <a href="stages.php" class="btn btn-outline"><i class="fas fa-times"></i> Réinitialiser</a>
                    <?php endif; ?>
                </form>
            </div>

            <?php if (!empty($disponibles)): ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Étudiant</th>
                                <th>Matricule</th>
                                <th>Type</th>
                                <th>CV</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($disponibles as $d): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($d['etudiant_prenom'] . ' ' . $d['etudiant_nom']) ?></strong></td>
                                <td><?= htmlspecialchars($d['matricule'] ?? '—') ?></td>
                                <td><span class="badge badge-info"><?= htmlspecialchars($d['type_stage']) ?></span></td>
                                <td>
                                    <?php if ($d['cv_url']): ?>
                                        <a href="<?= htmlspecialchars($d['cv_url']) ?>" target="_blank" class="btn btn-primary btn-sm"><i class="fas fa-file-pdf"></i> Voir CV</a>
                                    <?php else: ?>
                                        <span class="badge badge-danger">Non fourni</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a href="stages.php?choisir=<?= $d['id'] ?>" class="btn btn-green btn-sm" onclick="return confirm('Voulez-vous choisir cet étudiant ?')">
                                        <i class="fas fa-check"></i> Choisir
                                    </a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="empty-state">
                    <i class="fas fa-users"></i>
                    <p>Aucun étudiant disponible pour le moment.</p>
                    <p style="font-size:13px;color:var(--text-muted);">L'administration doit publier des stages pour qu'ils apparaissent ici.</p>
                </div>
            <?php endif; ?>
        </div>

        <!-- ===== SECTION : Stages que vous avez choisis (avec historique) ===== -->
        <div class="card">
            <div class="card-header">
                <span class="card-title"> Stages que vous avez choisis</span>
                <span class="badge badge-info"><?= count($stages) ?></span>
            </div>

            <!-- HISTORIQUE PAR ANNÉE + RECHERCHE : l'entreprise choisit elle-même l'année -->
            <div class="search-bar">
                <form method="GET" action="" style="display:flex; gap:10px; flex-wrap:wrap; width:100%; align-items:flex-end;">
                    <?php if (!empty($search_disponibles)): ?>
                        <input type="hidden" name="search_disponibles" value="<?= htmlspecialchars($search_disponibles) ?>">
                    <?php endif; ?>
                    <div style="display:flex; flex-direction:column; gap:4px;">
                        <label style="font-size:12px; font-weight:600;"><i class="fas fa-history"></i> Historique : année</label>
                        <input type="number" name="annee_debut" min="1990" max="2100" step="1" list="listeAnnees" placeholder="ex. 2024" value="<?= $annee_debut ?: '' ?>" style="width:130px;">
                    </div>
                    <div style="display:flex; flex-direction:column; gap:4px;">
                        <label style="font-size:12px; font-weight:600;">jusqu'à (facultatif)</label>
                        <input type="number" name="annee_fin" min="1990" max="2100" step="1" list="listeAnnees" placeholder="ex. 2026" value="<?= $annee_fin ?: '' ?>" style="width:130px;">
                    </div>
                    <datalist id="listeAnnees"><?php foreach ($annees_disponibles as $a): ?><option value="<?= (int)$a ?>"><?php endforeach; ?></datalist>
                    <div style="display:flex; flex-direction:column; gap:4px; flex:1; min-width:200px;">
                        <label style="font-size:12px; font-weight:600;">Matricule</label>
                        <input type="text" name="search_choisis" placeholder="Rechercher par matricule..." value="<?= htmlspecialchars($search_choisis) ?>">
                    </div>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> Rechercher</button>
                    <?php if ($annee_debut || !empty($search_choisis)): ?>
                        <a href="stages.php<?= !empty($search_disponibles) ? '?search_disponibles='.urlencode($search_disponibles) : '' ?>" class="btn btn-outline"><i class="fas fa-times"></i> Réinitialiser</a>
                    <?php endif; ?>
                </form>
                <?php if (!empty($annees_disponibles)): ?>
                <div style="margin-top:8px; font-size:12px; color:var(--text-muted);">Années avec des stagiaires :
                    <?php foreach ($annees_disponibles as $a): ?><strong><?= (int)$a ?></strong> (<?= (int)($stats_annees[$a] ?? 0) ?>) &nbsp;<?php endforeach; ?></div>
                <?php endif; ?>
            </div>

            <?php if (!empty($stages)): ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Étudiant</th>
                                <th>Matricule</th>
                                <th>Type</th>
                                <th>CV</th>
                                <th>Statut</th>
                                <th>Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($stages as $s): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($s['etudiant_prenom'] . ' ' . $s['etudiant_nom']) ?></strong></td>
                                <td><?= htmlspecialchars($s['matricule'] ?? '—') ?></td>
                                <td><span class="badge badge-info"><?= htmlspecialchars($s['type_stage']) ?></span></td>
                                <td>
                                    <?php if ($s['cv_url']): ?>
                                        <a href="<?= htmlspecialchars($s['cv_url']) ?>" target="_blank" class="btn btn-primary btn-sm"><i class="fas fa-file-pdf"></i> Voir CV</a>
                                    <?php else: ?>
                                        <span class="badge badge-danger">Non fourni</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php
                                    $statut = $s['statut'];
                                    $badge_class = 'badge-warning';
                                    $label = $statut;
                                    if ($statut === 'valide') { $badge_class = 'badge-success'; $label = 'Validé'; }
                                    elseif ($statut === 'en_attente') { $badge_class = 'badge-warning'; $label = 'En attente'; }
                                    elseif ($statut === 'publie') { $badge_class = 'badge-info'; $label = 'Publié'; }
                                    else { $badge_class = 'badge-secondary'; $label = $statut; }
                                    ?>
                                    <span class="badge <?= $badge_class ?>"><?= $label ?></span>
                                </td>
                                <td><?= date('d/m/Y', strtotime($s['date_demande'])) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="empty-state">
                    <i class="fas fa-briefcase"></i>
                    <p>Vous n'avez pas encore choisi d'étudiant.</p>
                    <p style="font-size:13px;color:var(--text-muted);">Sélectionnez un étudiant dans la liste ci-dessus.</p>
                </div>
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