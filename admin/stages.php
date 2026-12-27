<?php
session_start();
require_once '../config/database.php';
require_once '../config/jury_stage.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
if (function_exists('sj_installer')) sj_installer($db);
$message = '';
$error = '';

// ============================================================
// PUBLIER UN STAGE INDIVIDUEL
// ============================================================
if (isset($_GET['publier_stage'])) {
    $id = intval($_GET['publier_stage']);
    try {
        $db->beginTransaction();
        $stmt = $db->prepare("SELECT id FROM stages_hors_admin WHERE id = ? AND statut IN ('en_attente', 'rattrapage_en_attente') AND (type_demande = 'recherche' OR est_rattrapage = 1)");
        $stmt->execute([$id]);
        if (!$stmt->fetch()) throw new Exception("Stage non publiable.");
        // Les fiches « entreprise » des partenaires DevLab (créées pour leurs conventions de stage) ne reçoivent pas les publications
        $entreprises = $db->query("SELECT en.id FROM entreprises en LEFT JOIN utilisateurs u ON u.id = en.utilisateur_id WHERE u.role IS NULL OR u.role <> 'partenariat'")->fetchAll(PDO::FETCH_COLUMN);
        if (empty($entreprises)) throw new Exception("Aucune entreprise.");
        $inserted = 0;
        foreach ($entreprises as $ent_id) {
            $check = $db->prepare("SELECT id FROM publications_stages WHERE stage_hors_admin_id = ? AND entreprise_id = ?");
            $check->execute([$id, $ent_id]);
            if (!$check->fetch()) {
                $stmt = $db->prepare("INSERT INTO publications_stages (stage_hors_admin_id, entreprise_id) VALUES (?, ?)");
                $stmt->execute([$id, $ent_id]);
                $inserted++;
            }
        }
        $stmt = $db->prepare("UPDATE stages_hors_admin SET statut = 'publie' WHERE id = ?");
        $stmt->execute([$id]);
        $db->commit();
        notif_etudiant_stage_hors($db, (int)$id, 'Votre demande de stage est publiée', "L'administration a publié votre demande de stage aux entreprises. Une entreprise pourra vous choisir ; son nom s'affichera alors dans la page Stages.");
        $message = "✅ Stage publié vers $inserted entreprises.";
    } catch (Exception $e) {
        $db->rollBack();
        $error = "❌ Erreur : " . msg_erreur($e);
    }
}

// ============================================================
// PUBLIER TOUS LES STAGES EN ATTENTE
// ============================================================
if (isset($_GET['publier_toutes'])) {
    try {
        $db->beginTransaction();
        $stmt = $db->query("SELECT id FROM stages_hors_admin WHERE statut IN ('en_attente', 'rattrapage_en_attente') AND (type_demande = 'recherche' OR est_rattrapage = 1)");
        $stages = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (empty($stages)) {
            $error = "Aucun stage en attente.";
        } else {
            $entreprises = $db->query("SELECT en.id FROM entreprises en LEFT JOIN utilisateurs u ON u.id = en.utilisateur_id WHERE u.role IS NULL OR u.role <> 'partenariat'")->fetchAll(PDO::FETCH_COLUMN);
            if (empty($entreprises)) throw new Exception("Aucune entreprise.");
            $inserted = 0;
            foreach ($stages as $stage_id) {
                foreach ($entreprises as $ent_id) {
                    $check = $db->prepare("SELECT id FROM publications_stages WHERE stage_hors_admin_id = ? AND entreprise_id = ?");
                    $check->execute([$stage_id, $ent_id]);
                    if (!$check->fetch()) {
                        $stmt = $db->prepare("INSERT INTO publications_stages (stage_hors_admin_id, entreprise_id) VALUES (?, ?)");
                        $stmt->execute([$stage_id, $ent_id]);
                        $inserted++;
                    }
                }
            }
            $placeholders = implode(',', array_fill(0, count($stages), '?'));
            $stmt = $db->prepare("UPDATE stages_hors_admin SET statut = 'publie' WHERE id IN ($placeholders)");
            $stmt->execute($stages);
            $db->commit();
            $message = "✅ $inserted publications créées. Stages passés en 'publiés'.";
        }
    } catch (Exception $e) {
        $db->rollBack();
        $error = "❌ Erreur : " . msg_erreur($e);
    }
}

// ============================================================
// REJETER UN STAGE RECHERCHE / RATTRAPAGE
// ============================================================
if (isset($_GET['rejeter_hors'])) {
    $id = intval($_GET['rejeter_hors']);
    try {
        $db->beginTransaction();
        $stmt = $db->prepare("UPDATE stages_hors_admin SET statut = 'rejete' WHERE id = ?");
        $stmt->execute([$id]);
        $db->commit();
        notif_etudiant_stage_hors($db, (int)$id, 'Demande de stage refusée', "L'administration a refusé votre demande de stage. Consultez la page Stages pour en déposer une nouvelle.");
        $message = "❌ Stage rejeté.";
    } catch (Exception $e) {
        $db->rollBack();
        $error = "❌ Erreur : " . msg_erreur($e);
    }
}

// ============================================================
// VALIDER UN STAGE HORS ADMIN (trouvé par l'étudiant) + conversion en stage admin
// ============================================================
if (isset($_GET['valider_hors_admin'])) {
    $id = intval($_GET['valider_hors_admin']);
    try {
        $db->beginTransaction();

        // Récupérer le stage hors admin
        $stmt = $db->prepare("SELECT * FROM stages_hors_admin WHERE id = ? AND statut = 'en_attente' AND type_demande = 'trouve'");
        $stmt->execute([$id]);
        $stage = $stmt->fetch();
        if (!$stage) throw new Exception("Stage hors admin introuvable ou déjà traité.");

        // Gérer l'entreprise (créer si inexistante)
        $entreprise_id = null;
        if (!empty($stage['entreprise_nom'])) {
            $stmt = $db->prepare("SELECT id FROM entreprises WHERE nom_entreprise = ?");
            $stmt->execute([$stage['entreprise_nom']]);
            $entreprise_id = $stmt->fetchColumn();
            if (!$entreprise_id) {
                $stmt = $db->prepare("INSERT INTO entreprises (nom_entreprise) VALUES (?)");
                $stmt->execute([$stage['entreprise_nom']]);
                $entreprise_id = $db->lastInsertId();
            }
        }

        // Créer le stage admin
        $stmt = $db->prepare("
            INSERT INTO stages_admin 
            (etudiant_id, entreprise_id, type_stage, description, matricule, statut, date_debut, date_fin, enseignant_id)
            VALUES (?, ?, ?, ?, ?, 'valide', NULL, NULL, NULL)
        ");
        $stmt->execute([
            $stage['etudiant_id'],
            $entreprise_id,
            $stage['type_stage'],
            $stage['description'],
            $stage['matricule']
        ]);
        $new_stage_admin_id = $db->lastInsertId();

        // Mettre à jour le stage hors admin avec le nouveau stage_admin_id et passer à 'valide'
        $stmt = $db->prepare("UPDATE stages_hors_admin SET statut = 'valide', stage_admin_id = ? WHERE id = ?");
        $stmt->execute([$new_stage_admin_id, $id]);

        $db->commit();
        notif_etudiant_stage_hors($db, (int)$id, 'Votre stage est validé', "L'administration a validé votre stage. Retrouvez-le dans la page Stages.");
        $message = "✅ Stage hors admin validé et converti en stage administré (ID $new_stage_admin_id).";
    } catch (Exception $e) {
        $db->rollBack();
        $error = "❌ Erreur : " . msg_erreur($e);
    }
}

// ============================================================
// REJETER UN STAGE HORS ADMIN (trouvé)
// ============================================================
if (isset($_GET['rejeter_hors_admin'])) {
    $id = intval($_GET['rejeter_hors_admin']);
    try {
        $db->beginTransaction();
        $stmt = $db->prepare("UPDATE stages_hors_admin SET statut = 'rejete' WHERE id = ?");
        $stmt->execute([$id]);
        $db->commit();
        notif_etudiant_stage_hors($db, (int)$id, 'Stage refusé', "L'administration a refusé le stage que vous avez déclaré. Consultez la page Stages.");
        $message = "❌ Stage hors admin rejeté.";
    } catch (Exception $e) {
        $db->rollBack();
        $error = "❌ Erreur : " . msg_erreur($e);
    }
}

// ============================================================
// PUBLIER LES NOTES D'UN STAGE
// ============================================================
if (isset($_GET['publier_notes']) && isset($_GET['stage_id']) && isset($_GET['source'])) {
    $stage_id = intval($_GET['stage_id']);
    $source = $_GET['source']; // 'admin' ou 'hors_admin'
    try {
        $table = ($source === 'admin') ? 'stages_admin' : 'stages_hors_admin';
        $stmt = $db->prepare("UPDATE $table SET notes_publication = 1 WHERE id = ?");
        $stmt->execute([$stage_id]);
        // Le même stage peut exister dans les deux tables (recherche puis stage administré) : on publie les deux
        $q = $db->prepare("SELECT etudiant_id, type_stage FROM $table WHERE id = ?"); $q->execute([$stage_id]); $ref = $q->fetch();
        if ($ref) {
            $db->prepare("UPDATE stages_admin SET notes_publication = 1 WHERE etudiant_id = ? AND type_stage = ? AND statut = 'valide'")->execute([$ref['etudiant_id'], $ref['type_stage']]);
            $db->prepare("UPDATE stages_hors_admin SET notes_publication = 1 WHERE etudiant_id = ? AND type_stage = ? AND statut = 'valide'")->execute([$ref['etudiant_id'], $ref['type_stage']]);
            notif_etudiant($db, (int)$ref['etudiant_id'], 'Votre note de stage est publiée', "Votre note du jury de stage " . $ref['type_stage'] . " est publiée : ouvrez la page Stages pour la consulter.");
        }
        $message = "✅ Notes publiées pour ce stage. L'étudiant peut désormais les voir.";
    } catch (Exception $e) {
        $error = "❌ Erreur : " . msg_erreur($e);
    }
}

// ============================================================
// ATTRIBUER UN ENCADRANT (crée une demande en attente)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'attribuer_encadrant') {
    $stage_id = intval($_POST['stage_id']);
    $enseignant_id = intval($_POST['enseignant_id']);
    if ($enseignant_id <= 0) {
        $error = "❌ Veuillez sélectionner un enseignant.";
    } else {
        try {
            $db->beginTransaction();
            $stmt = $db->prepare("SELECT id FROM stages_admin WHERE id = ? AND statut = 'valide' AND type_stage = 'S6'");
            $stmt->execute([$stage_id]);
            if (!$stmt->fetch()) {
                throw new Exception("Stage non trouvé, non valide, ou de type S4 (le stage S4 n'a pas d'encadrant).");
            }
            // Vérifier si une demande existe déjà
            $stmt = $db->prepare("SELECT id, statut FROM demandes_encadrement WHERE stage_admin_id = ?");
            $stmt->execute([$stage_id]);
            $existing = $stmt->fetch();
            if ($existing) {
                if ($existing['statut'] === 'en_attente') {
                    $stmt = $db->prepare("UPDATE demandes_encadrement SET enseignant_id = ? WHERE stage_admin_id = ?");
                    $stmt->execute([$enseignant_id, $stage_id]);
                    $message = "✅ Demande mise à jour (toujours en attente).";
                } else {
                    throw new Exception("Une demande existe déjà avec le statut '" . $existing['statut'] . "'.");
                }
            } else {
                $stmt = $db->prepare("INSERT INTO demandes_encadrement (stage_admin_id, enseignant_id, statut, date_demande) VALUES (?, ?, 'en_attente', NOW())");
                $stmt->execute([$stage_id, $enseignant_id]);
                $message = "✅ Demande d'encadrement envoyée à l'enseignant. En attente d'acceptation.";
            }
            $db->commit();
            notif_etudiant_stage_admin($db, $stage_id, 'Un encadrant vous est proposé', "L'administration a choisi " . nom_enseignant($db, $enseignant_id) . " comme encadrant de votre stage. Il doit encore accepter ; vous serez prévenu(e).");
        } catch (Exception $e) {
            $db->rollBack();
            $error = "❌ Erreur : " . msg_erreur($e);
        }
    }
}

// ============================================================
// RÉCUPÉRATION DES DONNÉES
// ============================================================
$search = isset($_GET['search']) ? trim($_GET['search']) : '';

function searchCondition($search) {
    if (empty($search)) return '';
    return " AND (u.nom LIKE '%$search%' OR u.prenom LIKE '%$search%' OR sh.matricule LIKE '%$search%' OR sh.type_stage LIKE '%$search%' OR sh.entreprise_nom LIKE '%$search%')";
}
$search_cond = searchCondition($search);

// --- Stages de recherche / rattrapage (statut en attente ou publié) ---
$sql_recherche = "
    SELECT sh.*, u.nom as etudiant_nom, u.prenom as etudiant_prenom,
           CASE WHEN sh.est_rattrapage = 1 THEN 'Rattrapage S4' ELSE 'Recherche' END as type_label
    FROM stages_hors_admin sh
    JOIN etudiants et ON sh.etudiant_id = et.id
    JOIN utilisateurs u ON et.utilisateur_id = u.id
    WHERE (sh.type_demande = 'recherche' OR sh.est_rattrapage = 1)
    AND sh.statut IN ('en_attente', 'rattrapage_en_attente', 'publie')
    $search_cond
    ORDER BY sh.date_demande DESC
";
$stages_recherche = $db->query($sql_recherche)->fetchAll();

// --- Stages trouvés hors admin (en attente) ---
$sql_trouve = "
    SELECT sh.*, u.nom as etudiant_nom, u.prenom as etudiant_prenom
    FROM stages_hors_admin sh
    JOIN etudiants et ON sh.etudiant_id = et.id
    JOIN utilisateurs u ON et.utilisateur_id = u.id
    WHERE sh.type_demande = 'trouve' AND sh.est_rattrapage = 0 AND sh.statut = 'en_attente'
    $search_cond
    ORDER BY sh.date_demande DESC
";
$stages_trouve = $db->query($sql_trouve)->fetchAll();

// --- Stages attribués (validés) avec notes_publication ---
$sql_attribues = "
    SELECT 
        'admin' as source,
        sa.id,
        sa.etudiant_id,
        sa.entreprise_id,
        e.nom_entreprise,
        sa.type_stage,
        sa.statut,
        sa.date_debut,
        sa.date_fin,
        sa.description,
        sa.enseignant_id,
        sa.note_moyenne,
        sa.notes_publication,
        en.nom as enseignant_nom,
        en.prenom as enseignant_prenom,
        de.statut as demande_statut,
        u.nom as etudiant_nom,
        u.prenom as etudiant_prenom,
        COALESCE(NULLIF(sa.matricule, ''), et.matricule) as matricule,
        NULL as cv_url,
        NULL as type_demande,
        0 as est_rattrapage,
        sa.date_debut as date_creation
    FROM stages_admin sa
    JOIN etudiants et ON sa.etudiant_id = et.id
    JOIN utilisateurs u ON et.utilisateur_id = u.id
    LEFT JOIN entreprises e ON sa.entreprise_id = e.id
    LEFT JOIN demandes_encadrement de ON sa.id = de.stage_admin_id
    LEFT JOIN enseignants ens ON sa.enseignant_id = ens.id
    LEFT JOIN utilisateurs en ON ens.utilisateur_id = en.id
    WHERE sa.statut = 'valide'
    UNION
    SELECT 
        'hors_admin' as source,
        sh.id,
        sh.etudiant_id,
        sh.entreprise_id,
        e.nom_entreprise,
        sh.type_stage,
        sh.statut,
        NULL as date_debut,
        NULL as date_fin,
        sh.description,
        NULL as enseignant_id,
        sh.note_moyenne,
        sh.notes_publication,
        NULL as enseignant_nom,
        NULL as enseignant_prenom,
        NULL as demande_statut,
        u.nom as etudiant_nom,
        u.prenom as etudiant_prenom,
        COALESCE(NULLIF(sh.matricule, ''), et.matricule) as matricule,
        sh.cv_url,
        sh.type_demande,
        sh.est_rattrapage,
        sh.date_demande as date_creation
    FROM stages_hors_admin sh
    JOIN etudiants et ON sh.etudiant_id = et.id
    JOIN utilisateurs u ON et.utilisateur_id = u.id
    LEFT JOIN entreprises e ON sh.entreprise_id = e.id
    WHERE sh.statut = 'valide' AND sh.entreprise_id IS NOT NULL
";
if (!empty($search)) {
    $sql_attribues .= " AND (u.nom LIKE '%$search%' OR u.prenom LIKE '%$search%' OR sh.matricule LIKE '%$search%' OR e.nom_entreprise LIKE '%$search%' OR sh.type_stage LIKE '%$search%')";
}
$sql_attribues .= " ORDER BY date_creation DESC";
$stages_attribues = $db->query($sql_attribues)->fetchAll();

// Statistiques
$stats_recherche = $db->query("
    SELECT statut, est_rattrapage FROM stages_hors_admin 
    WHERE (type_demande = 'recherche' OR est_rattrapage = 1)
")->fetchAll();
$nb_attente = 0;
$nb_publies = 0;
$nb_rattrapage_attente = 0;
foreach ($stats_recherche as $s) {
    if ($s['statut'] === 'en_attente' || $s['statut'] === 'rattrapage_en_attente') {
        $nb_attente++;
        if ($s['est_rattrapage']) $nb_rattrapage_attente++;
    }
    elseif ($s['statut'] === 'publie') $nb_publies++;
}
$nb_hors_admin_attente = $db->query("SELECT COUNT(*) FROM stages_hors_admin WHERE type_demande = 'trouve' AND est_rattrapage = 0 AND statut = 'en_attente'")->fetchColumn();
$nb_admin_attribues = $db->query("SELECT COUNT(*) FROM stages_admin WHERE statut = 'valide'")->fetchColumn();
$nb_hors_attribues = $db->query("SELECT COUNT(*) FROM stages_hors_admin WHERE statut = 'valide' AND entreprise_id IS NOT NULL")->fetchColumn();
$nb_attribues_total = $nb_admin_attribues + $nb_hors_attribues;

$enseignants = $db->query("
    SELECT e.id, u.nom, u.prenom 
    FROM enseignants e 
    JOIN utilisateurs u ON e.utilisateur_id = u.id 
    ORDER BY u.nom
")->fetchAll();

$active_tab = 'tab-recherche';
if (!empty($search)) {
    if (!empty($stages_recherche)) $active_tab = 'tab-recherche';
    elseif (!empty($stages_trouve)) $active_tab = 'tab-trouve';
    elseif (!empty($stages_attribues)) $active_tab = 'tab-attribues';
    else $active_tab = 'tab-recherche';
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Stages — Administration</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* --- STYLES (identiques à la version précédente) --- */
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
        tbody tr:hover { background: var(--blue-light); }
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
        .badge-rattrapage { background: #8b5cf6; color: white; }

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
        .btn-green { background: linear-gradient(135deg, #10b981, #059669); color: white; }
        .btn-green:hover { background: linear-gradient(135deg, #059669, #047857); }
        .btn-primary { background: linear-gradient(135deg, #3b82f6, #2563eb); color: white; }
        .btn-primary:hover { background: linear-gradient(135deg, #2563eb, #1d4ed8); }
        .btn-warning { background: linear-gradient(135deg, #f59e0b, #d97706); color: white; }
        .btn-warning:hover { background: linear-gradient(135deg, #d97706, #b45309); }
        .btn-danger { background: linear-gradient(135deg, #ef4444, #dc2626); color: white; }
        .btn-danger:hover { background: linear-gradient(135deg, #dc2626, #b91c1c); }
        .btn-sm { padding: 4px 12px; font-size: 11px; }

        .alert { padding: 12px 16px; border-radius: 12px; margin-bottom: 20px; font-size: 13px; }
        .alert-success { background: #d1fae5; color: #065f46; border: 1px solid #a7f3d0; }
        .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }

        .tab-container { display: flex; gap: 10px; margin-bottom: 20px; border-bottom: 2px solid var(--border); padding-bottom: 10px; flex-wrap: wrap; }
        .tab-btn {
            padding: 10px 22px; border: none; background: var(--bg); border-radius: 8px;
            cursor: pointer; font-size: 14px; font-weight: 600; color: var(--text-muted);
            transition: all 0.3s ease;
        }
        .tab-btn:hover { background: var(--blue-light); transform: translateY(-2px); }
        .tab-btn.active { background: var(--blue-main); color: white; box-shadow: 0 4px 12px rgba(26,58,143,0.3); }
        .tab-content { display: none; }
        .tab-content.active { display: block; }

        .search-bar {
            display: flex;
            gap: 10px;
            margin-bottom: 22px;
            flex-wrap: wrap;
            align-items: center;
            background: var(--surface);
            padding: 12px 18px;
            border-radius: var(--radius);
            border: 1px solid var(--border);
            box-shadow: var(--shadow);
        }
        .search-bar input {
            flex: 1;
            min-width: 250px;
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
        .search-bar .btn { padding: 10px 24px; }
        .search-bar .btn-outline { border: 2px solid var(--border); }

        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.mobile-open { transform: translateX(0); }
            .main-content { margin-left: 0; }
            .page-inner { padding: 12px; }
            .stats-grid { grid-template-columns: repeat(2,1fr); gap: 12px; }
            .tab-btn { flex: 1 1 calc(50% - 6px); text-align: center; padding: 8px 12px; font-size: 13px; }
            .search-bar input { min-width: 150px; }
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
    <?php require_once __DIR__ . '/../config/admin_menu.php'; admin_menu('stages.php', []); ?>
</div>

<!-- ========== MAIN CONTENT ========== -->
<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left"><button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button><div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Gestion des stages</span></div></div></div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <a href="?publier_toutes=1" class="btn btn-warning" onclick="return confirm('Publier tous les stages en attente vers toutes les entreprises ?')"><i class="fas fa-share-alt"></i> Publier toutes</a>
            <div class="user-info"><span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></span></div>
        </div>
    </nav>

    <div class="page-inner">
        <div class="page-title">Gestion des stages</div>

        <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <!-- STATISTIQUES -->
        <div class="stats-grid">
            <div class="stat-card"><div class="stat-icon"><i class="fas fa-clock"></i></div><div class="stat-value"><?= $nb_attente ?></div><div class="stat-label">En attente (recherche + rattrapage)</div></div>
            <div class="stat-card"><div class="stat-icon"><i class="fas fa-share-alt"></i></div><div class="stat-value"><?= $nb_publies ?></div><div class="stat-label">Publiés</div></div>
            <div class="stat-card"><div class="stat-icon"><i class="fas fa-briefcase"></i></div><div class="stat-value"><?= $nb_hors_admin_attente ?></div><div class="stat-label">Hors admin en attente</div></div>
            <div class="stat-card"><div class="stat-icon"><i class="fas fa-check-circle"></i></div><div class="stat-value"><?= $nb_attribues_total ?></div><div class="stat-label">Validés (attribués)</div></div>
            <div class="stat-card"><div class="stat-icon"><i class="fas fa-exclamation-triangle"></i></div><div class="stat-value"><?= $nb_rattrapage_attente ?></div><div class="stat-label">Dont rattrapages en attente</div></div>
        </div>

        <!-- RECHERCHE -->
        <div class="search-bar">
            <form method="GET" action="" style="display:flex; gap:10px; flex-wrap:wrap; width:100%;">
                <input type="text" name="search" placeholder="Rechercher par matricule, nom, entreprise, type..." value="<?= htmlspecialchars($search) ?>">
                <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> Rechercher</button>
                <?php if (!empty($search)): ?>
                    <a href="stages.php" class="btn btn-outline"><i class="fas fa-times"></i> Réinitialiser</a>
                <?php endif; ?>
            </form>
        </div>

        <!-- ONGLETS -->
        <div class="tab-container">
            <button class="tab-btn <?= $active_tab === 'tab-recherche' ? 'active' : '' ?>" data-tab="tab-recherche">
                 Recherche & Rattrapage
                <?php if (!empty($search)): ?>
                    <span class="badge badge-info"><?= count($stages_recherche) ?></span>
                <?php endif; ?>
            </button>
            <button class="tab-btn <?= $active_tab === 'tab-trouve' ? 'active' : '' ?>" data-tab="tab-trouve">
                Hors Admin
                <?php if (!empty($search)): ?>
                    <span class="badge badge-info"><?= count($stages_trouve) ?></span>
                <?php endif; ?>
            </button>
            <button class="tab-btn <?= $active_tab === 'tab-attribues' ? 'active' : '' ?>" data-tab="tab-attribues">
                ✅ Attribués
                <?php if (!empty($search)): ?>
                    <span class="badge badge-info"><?= count($stages_attribues) ?></span>
                <?php endif; ?>
            </button>
        </div>

        <!-- ========== ONGLET RECHERCHE & RATTRAPAGE ========== -->
        <div id="tab-recherche" class="tab-content <?= $active_tab === 'tab-recherche' ? 'active' : '' ?>">
            <div class="card">
                <div class="card-header"><span class="card-title">Stages en attente / publiés</span><span class="badge badge-info"><?= count($stages_recherche) ?></span></div>
                <?php if (!empty($stages_recherche)): ?>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Matricule</th><th>Étudiant</th><th>Type</th><th>Statut</th><th>Actions</th></tr></thead>
                        <tbody>
                            <?php foreach ($stages_recherche as $s): ?>
                            <tr>
                                <td><?= htmlspecialchars($s['matricule'] ?? '—') ?></td>
                                <td><?= htmlspecialchars($s['etudiant_prenom'] . ' ' . $s['etudiant_nom']) ?></td>
                                <td>
                                    <?php if ($s['est_rattrapage']): ?>
                                        <span class="badge badge-rattrapage"><i class="fas fa-exclamation-triangle"></i> Rattrapage S4</span>
                                    <?php else: ?>
                                        <span class="badge badge-info">Recherche</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php
                                    $statut = $s['statut'] ?? '';
                                    $badge = 'badge-secondary';
                                    $label = $statut;
                                    if ($statut === 'en_attente' || $statut === 'rattrapage_en_attente') { $badge = 'badge-warning'; $label = 'En attente'; }
                                    elseif ($statut === 'publie') { $badge = 'badge-info'; $label = 'Publié'; }
                                    elseif ($statut === 'rejete') { $badge = 'badge-danger'; $label = 'Rejeté'; }
                                    ?>
                                    <span class="badge <?= $badge ?>"><?= htmlspecialchars($label) ?></span>
                                </td>
                                <td>
                                    <?php if ($s['statut'] === 'en_attente' || $s['statut'] === 'rattrapage_en_attente'): ?>
                                        <a href="?publier_stage=<?= $s['id'] ?>" class="btn btn-green btn-sm" onclick="return confirm('Publier ce stage vers toutes les entreprises ?')"><i class="fas fa-share-alt"></i> Publier</a>
                                        <a href="?rejeter_hors=<?= $s['id'] ?>" class="btn btn-danger btn-sm" onclick="return confirm('Rejeter ce stage ?')"><i class="fas fa-times"></i> Rejeter</a>
                                    <?php elseif ($s['statut'] === 'publie'): ?>
                                        <span class="badge badge-info">En attente d'une entreprise</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                <p style="text-align:center;padding:20px;color:var(--text-muted);">
                    <?= !empty($search) ? 'Aucun résultat pour cette recherche.' : 'Aucun stage de recherche ou rattrapage.' ?>
                </p>
                <?php endif; ?>
            </div>
        </div>

        <!-- ========== ONGLET HORS ADMIN ========== -->
        <div id="tab-trouve" class="tab-content <?= $active_tab === 'tab-trouve' ? 'active' : '' ?>">
            <div class="card">
                <div class="card-header"><span class="card-title"> Stages déclarés hors administration (en attente)</span><span class="badge badge-warning"><?= count($stages_trouve) ?></span></div>
                <?php if (!empty($stages_trouve)): ?>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Matricule</th><th>Étudiant</th><th>Entreprise</th><th>Type</th><th>CV</th><th>Actions</th></tr></thead>
                        <tbody>
                            <?php foreach ($stages_trouve as $s): ?>
                            <tr>
                                <td><?= htmlspecialchars($s['matricule'] ?? '—') ?></td>
                                <td><?= htmlspecialchars($s['etudiant_prenom'] . ' ' . $s['etudiant_nom']) ?></td>
                                <td><?= htmlspecialchars($s['entreprise_nom']) ?></td>
                                <td><span class="badge badge-info"><?= htmlspecialchars($s['type_stage']) ?></span></td>
                                <td>
                                    <?php if ($s['cv_url']): ?>
                                        <a href="<?= htmlspecialchars($s['cv_url']) ?>" target="_blank" class="btn btn-primary btn-sm"><i class="fas fa-file-pdf"></i></a>
                                    <?php else: ?>
                                        <span class="badge badge-danger">Non fourni</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a href="?valider_hors_admin=<?= $s['id'] ?>" class="btn btn-green btn-sm" onclick="return confirm('Valider ce stage hors admin ?')"><i class="fas fa-check"></i></a>
                                    <a href="?rejeter_hors_admin=<?= $s['id'] ?>" class="btn btn-danger btn-sm" onclick="return confirm('Rejeter ce stage ?')"><i class="fas fa-times"></i></a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                <p style="text-align:center;padding:20px;color:var(--text-muted);">
                    <?= !empty($search) ? 'Aucun résultat pour cette recherche.' : 'Aucune déclaration hors admin.' ?>
                </p>
                <?php endif; ?>
            </div>
        </div>

        <!-- ========== ONGLET ATTRIBUÉS ========== -->
        <div id="tab-attribues" class="tab-content <?= $active_tab === 'tab-attribues' ? 'active' : '' ?>">
            <div class="card">
                <div class="card-header"><span class="card-title">✅ Stages validés (attribués)</span><span class="badge badge-success"><?= count($stages_attribues) ?></span></div>
                <?php if (!empty($stages_attribues)): ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Matricule</th>
                                <th>Étudiant</th>
                                <th>Entreprise</th>
                                <th>Type</th>
                                <th>Début</th>
                                <th>Fin</th>
                                <th>Encadrant</th>
                                <th>Source</th>
                                <th>Notes</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($stages_attribues as $s): ?>
                            <?php
                            // Récupérer les notes (lecture seule)
                            if ($s['source'] === 'admin') {
                                $notes = $db->prepare("SELECT type, note FROM notes_stage WHERE stage_admin_id = ?");
                                $notes->execute([$s['id']]);
                            } else {
                                $notes = $db->prepare("SELECT type, note FROM notes_stage WHERE stage_hors_admin_id = ?");
                                $notes->execute([$s['id']]);
                            }
                            $notes_data = [];
                            while ($n = $notes->fetch()) {
                                $notes_data[$n['type']] = $n['note'];
                            }
                            $tech = $notes_data['technique'] ?? null;
                            $comp = $notes_data['comportement'] ?? null;
                            $ens = $notes_data['enseignant'] ?? null;
                            $jur = $notes_data['jury'] ?? null;
                            if ($jur === null && $s['source'] === 'hors_admin') {
                                $qj = $db->prepare("SELECT n.note FROM notes_stage n JOIN stages_hors_admin h ON h.stage_admin_id = n.stage_admin_id WHERE h.id = ? AND n.type = 'jury'");
                                $qj->execute([$s['id']]);
                                $jr = $qj->fetchColumn();
                                $jur = ($jr !== false && $jr !== null) ? $jr : null;
                            }
                            $a_des_notes = ($jur !== null);
                            ?>
                            <tr>
                                <td><?= htmlspecialchars($s['matricule'] ?? '—') ?></td>
                                <td><?= htmlspecialchars($s['etudiant_prenom'] . ' ' . $s['etudiant_nom']) ?></td>
                                <td><?= htmlspecialchars($s['nom_entreprise'] ?? '—') ?></td>
                                <td><span class="badge badge-info"><?= htmlspecialchars($s['type_stage']) ?></span></td>
                                <td><?= $s['date_debut'] ? date('d/m/Y', strtotime($s['date_debut'])) : '—' ?></td>
                                <td><?= $s['date_fin'] ? date('d/m/Y', strtotime($s['date_fin'])) : '—' ?></td>
                                <td>
                                    <?php if ($s['type_stage'] === 'S4'): ?>
                                        <span class="badge badge-secondary">Pas d'encadrant (S4)</span>
                                    <?php elseif ($s['source'] === 'admin'): ?>
                                        <?php if ($s['demande_statut'] === 'acceptee' && $s['enseignant_nom']): ?>
                                            <?= htmlspecialchars($s['enseignant_prenom'] . ' ' . $s['enseignant_nom']) ?>
                                        <?php elseif ($s['demande_statut'] === 'en_attente'): ?>
                                            <span class="badge badge-warning">Demande en attente</span>
                                        <?php elseif ($s['demande_statut'] === 'refusee'): ?>
                                            <span class="badge badge-danger">Refusée</span>
                                        <?php else: ?>
                                            <span class="badge badge-secondary">Non assigné</span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge badge-secondary">—</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($s['source'] === 'admin'): ?>
                                        <span class="badge badge-info">Administration</span>
                                    <?php else: ?>
                                        <span class="badge badge-success">Entreprise</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div style="display:flex; flex-direction:column; gap:2px; font-size:12px;">
                                        <span><strong>Jury: <?= $jur !== null ? $jur : '—' ?></strong></span>
                                    </div>
                                </td>
                                <td>
                                    <!-- Bouton "Publier les notes" -->
                                    <?php if ($a_des_notes && $s['notes_publication'] == 0): ?>
                                        <a href="?publier_notes=1&stage_id=<?= $s['id'] ?>&source=<?= $s['source'] ?>" class="btn btn-warning btn-sm" onclick="return confirm('Publier les notes pour ce stage ?')">
                                            <i class="fas fa-share-alt"></i> Publier les notes
                                        </a>
                                    <?php elseif ($s['notes_publication'] == 1): ?>
                                        <span class="badge badge-success">Notes publiées</span>
                                    <?php else: ?>
                                        <span class="badge badge-secondary">Aucune note</span>
                                    <?php endif; ?>

                                    <!-- Gestion de l'encadrant (si stage admin) : S6 uniquement -->
                                    <?php if ($s['source'] === 'admin' && $s['type_stage'] === 'S6'): ?>
                                        <?php if ($s['demande_statut'] === 'acceptee' && $s['enseignant_nom']): ?>
                                            <span class="badge badge-success">Encadré</span>
                                        <?php elseif ($s['demande_statut'] === 'en_attente'): ?>
                                            <form method="POST" style="display:inline-flex; gap:5px; flex-wrap:wrap; align-items:center; margin-top:5px;">
                                                <input type="hidden" name="action" value="attribuer_encadrant">
                                                <input type="hidden" name="stage_id" value="<?= $s['id'] ?>">
                                                <select name="enseignant_id" required style="padding:5px; border:1px solid var(--border); border-radius:6px; background:var(--bg); color:var(--text);">
                                                    <option value="">-- Choisir --</option>
                                                    <?php foreach ($enseignants as $ens): ?>
                                                        <option value="<?= $ens['id'] ?>"><?= htmlspecialchars($ens['prenom'] . ' ' . $ens['nom']) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-user-edit"></i> Modifier</button>
                                            </form>
                                        <?php elseif ($s['demande_statut'] === 'refusee'): ?>
                                            <form method="POST" style="display:inline-flex; gap:5px; flex-wrap:wrap; align-items:center; margin-top:5px;">
                                                <input type="hidden" name="action" value="attribuer_encadrant">
                                                <input type="hidden" name="stage_id" value="<?= $s['id'] ?>">
                                                <select name="enseignant_id" required style="padding:5px; border:1px solid var(--border); border-radius:6px; background:var(--bg); color:var(--text);">
                                                    <option value="">-- Choisir --</option>
                                                    <?php foreach ($enseignants as $ens): ?>
                                                        <option value="<?= $ens['id'] ?>"><?= htmlspecialchars($ens['prenom'] . ' ' . $ens['nom']) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-user-plus"></i> Reproposer</button>
                                            </form>
                                        <?php else: ?>
                                            <form method="POST" style="display:flex; gap:5px; flex-wrap:wrap; align-items:center;">
                                                <input type="hidden" name="action" value="attribuer_encadrant">
                                                <input type="hidden" name="stage_id" value="<?= $s['id'] ?>">
                                                <select name="enseignant_id" required style="padding:5px; border:1px solid var(--border); border-radius:6px; background:var(--bg); color:var(--text);">
                                                    <option value="">-- Choisir --</option>
                                                    <?php foreach ($enseignants as $ens): ?>
                                                        <option value="<?= $ens['id'] ?>"><?= htmlspecialchars($ens['prenom'] . ' ' . $ens['nom']) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-user-plus"></i> Proposer</button>
                                            </form>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge badge-secondary">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                <p style="text-align:center;padding:20px;color:var(--text-muted);">
                    <?= !empty($search) ? 'Aucun résultat pour cette recherche.' : 'Aucun stage validé.' ?>
                </p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<script>
    document.querySelectorAll('.tab-btn').forEach(btn => {
        btn.addEventListener('click', function() {
            document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
            document.querySelectorAll('.tab-content').forEach(c => c.classList.remove('active'));
            this.classList.add('active');
            document.getElementById(this.dataset.tab).classList.add('active');
        });
    });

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