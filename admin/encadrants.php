<?php
session_start();
require_once '../config/database.php';
require_once '../config/jury_stage.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
$message = '';
$error = '';

// ============================================================
// TRAITEMENT : Envoyer des demandes d'encadrement groupées
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['assigner_groupes'])) {
    $enseignant_id = intval($_POST['enseignant_id']);
    $stages_ids = isset($_POST['stages_ids']) ? array_map('intval', $_POST['stages_ids']) : [];
    
    if (empty($stages_ids)) {
        $error = "❌ Veuillez sélectionner au moins un étudiant.";
    } elseif ($enseignant_id <= 0) {
        $error = "❌ Enseignant invalide.";
    } else {
        try {
            $db->beginTransaction();
            $compteur = 0;
            foreach ($stages_ids as $stage_id) {
                // Déterminer la source : admin ou hors_admin
                $stmt = $db->prepare("SELECT source FROM (
                    SELECT id, 'admin' as source FROM stages_admin WHERE id = ? AND statut = 'valide' AND enseignant_id IS NULL AND type_stage = 'S6'
                    UNION
                    SELECT id, 'hors_admin' as source FROM stages_hors_admin WHERE id = ? AND statut = 'valide' AND entreprise_id IS NOT NULL AND type_stage = 'S6'
                ) t");
                $stmt->execute([$stage_id, $stage_id]);
                $source = $stmt->fetchColumn();
                
                if (!$source) continue; // stage non trouvé, déjà encadré ou non S6 (le S4 n'a pas d'encadrant)

                if ($source === 'admin') {
                    // Vérifier qu'il n'y a pas déjà une demande en attente ou acceptée
                    $stmt = $db->prepare("SELECT id FROM demandes_encadrement WHERE stage_admin_id = ? AND statut IN ('en_attente', 'acceptee')");
                    $stmt->execute([$stage_id]);
                    if ($stmt->fetch()) continue;
                    $stage_admin_id = $stage_id;

                    // Créer la demande
                    $stmt = $db->prepare("INSERT INTO demandes_encadrement (stage_admin_id, enseignant_id, statut, date_demande) VALUES (?, ?, 'en_attente', NOW())");
                    $stmt->execute([$stage_id, $enseignant_id]);
                    
                } else { // source = 'hors_admin'
                    // Récupérer les données du stage hors admin
                    $stmt = $db->prepare("SELECT etudiant_id, entreprise_id, type_stage, matricule, description FROM stages_hors_admin WHERE id = ?");
                    $stmt->execute([$stage_id]);
                    $hors = $stmt->fetch();
                    if (!$hors) continue;

                    // Vérifier qu'il n'y a pas déjà un stage admin correspondant (éviter doublons)
                    $stmt = $db->prepare("SELECT id FROM stages_admin WHERE etudiant_id = ? AND type_stage = ? AND statut = 'valide' AND enseignant_id IS NULL");
                    $stmt->execute([$hors['etudiant_id'], $hors['type_stage']]);
                    $existing = $stmt->fetch();
                    if ($existing) {
                        $stage_admin_id = $existing['id'];
                    } else {
                        // Créer une entrée dans stages_admin
                        $stmt = $db->prepare("INSERT INTO stages_admin (etudiant_id, entreprise_id, type_stage, statut, date_debut, date_fin, description, matricule) VALUES (?, ?, ?, 'valide', NULL, NULL, ?, ?)");
                        $stmt->execute([$hors['etudiant_id'], $hors['entreprise_id'], $hors['type_stage'], $hors['description'], $hors['matricule']]);
                        $stage_admin_id = $db->lastInsertId();
                    }

                    // Vérifier qu'il n'y a pas déjà une demande en attente
                    $stmt = $db->prepare("SELECT id FROM demandes_encadrement WHERE stage_admin_id = ? AND statut = 'en_attente'");
                    $stmt->execute([$stage_admin_id]);
                    if ($stmt->fetch()) continue;

                    // Créer la demande sur le stage admin
                    $stmt = $db->prepare("INSERT INTO demandes_encadrement (stage_admin_id, enseignant_id, statut, date_demande) VALUES (?, ?, 'en_attente', NOW())");
                    $stmt->execute([$stage_admin_id, $enseignant_id]);
                }

                // Notifier l'enseignant
                $stmt = $db->prepare("SELECT utilisateur_id FROM enseignants WHERE id = ?");
                $stmt->execute([$enseignant_id]);
                $enseignant = $stmt->fetch();
                if ($enseignant) {
                    $stmt = $db->prepare("SELECT u.nom, u.prenom, et.matricule FROM stages_admin sa JOIN etudiants et ON sa.etudiant_id = et.id JOIN utilisateurs u ON et.utilisateur_id = u.id WHERE sa.id = ?");
                    $stmt->execute([$stage_admin_id ?? $stage_id]); // utiliser l'ID admin
                    $etudiant = $stmt->fetch();
                    $nom_etudiant = $etudiant['prenom'] . ' ' . $etudiant['nom'] . ' (' . $etudiant['matricule'] . ')';
                    
                    $stmt = $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu) VALUES (?, 'stage', 'Demande d\'encadrement', ?, 0)");
                    $stmt->execute([$enseignant['utilisateur_id'], "Demande d'encadrement pour l'étudiant $nom_etudiant."]);
                    notif_etudiant_stage_admin($db, (int)($stage_admin_id ?? $stage_id), 'Un encadrant vous est proposé', "L'administration a choisi " . nom_enseignant($db, (int)$enseignant_id) . " comme encadrant de votre stage. Il doit encore accepter ; vous serez prévenu(e).");
                }
                $compteur++;
            }
            $db->commit();
            $message = "✅ $compteur demande(s) d'encadrement envoyée(s) avec succès !";
        } catch (Exception $e) {
            $db->rollBack();
            $error = "❌ Erreur : " . msg_erreur($e);
        }
    }
}

// ============================================================
// RÉCUPÉRATION DES DONNÉES
// ============================================================

$enseignants = $db->query("SELECT en.id, u.nom, u.prenom FROM enseignants en JOIN utilisateurs u ON en.utilisateur_id = u.id ORDER BY u.nom")->fetchAll();

// Stages disponibles pour encadrement :
// - stages_admin sans encadrant et sans demande en attente
// - stages_hors_admin validés par une entreprise, sans encadrant (car pas de ligne stages_admin associée) et sans demande en attente
$stages_disponibles_brut = $db->query("
    SELECT t.* FROM (
        SELECT sa.id, 'admin' AS source, sa.etudiant_id, u.nom AS etudiant_nom, u.prenom AS etudiant_prenom,
               COALESCE(NULLIF(sa.matricule, ''), et.matricule) AS stage_matricule, sa.type_stage, e.nom_entreprise
        FROM stages_admin sa
        JOIN etudiants et ON sa.etudiant_id = et.id
        JOIN utilisateurs u ON et.utilisateur_id = u.id
        LEFT JOIN entreprises e ON sa.entreprise_id = e.id
        WHERE sa.statut = 'valide'
        UNION ALL
        SELECT sh.id, 'hors_admin' AS source, sh.etudiant_id, u.nom, u.prenom,
               COALESCE(NULLIF(sh.matricule, ''), et.matricule), sh.type_stage, e.nom_entreprise
        FROM stages_hors_admin sh
        JOIN etudiants et ON sh.etudiant_id = et.id
        JOIN utilisateurs u ON et.utilisateur_id = u.id
        LEFT JOIN entreprises e ON sh.entreprise_id = e.id
        WHERE sh.statut = 'valide' AND sh.entreprise_id IS NOT NULL
    ) t
    WHERE t.type_stage = 'S6'
      AND NOT EXISTS (   -- déjà encadré par un enseignant
          SELECT 1 FROM stages_admin s2
          WHERE s2.etudiant_id = t.etudiant_id AND s2.type_stage = t.type_stage
            AND s2.statut = 'valide' AND s2.enseignant_id IS NOT NULL)
      AND NOT EXISTS (   -- ou demande d'encadrement en attente / acceptée
          SELECT 1 FROM demandes_encadrement de JOIN stages_admin s3 ON de.stage_admin_id = s3.id
          WHERE s3.etudiant_id = t.etudiant_id AND s3.type_stage = t.type_stage
            AND de.statut IN ('en_attente', 'acceptee'))
    ORDER BY t.etudiant_nom, t.source
")->fetchAll();
// Un étudiant n'apparaît qu'une seule fois (la ligne « admin » est préférée à la ligne « entreprise »)
$stages_disponibles = [];
foreach ($stages_disponibles_brut as $__s) {
    $__k = $__s['etudiant_id'] . '|' . $__s['type_stage'];
    if (!isset($stages_disponibles[$__k])) $stages_disponibles[$__k] = $__s;
}
$stages_disponibles = array_values($stages_disponibles);

// Stages encadrés par chaque enseignant (stages_admin uniquement, car c'est là qu'on met l'enseignant)
$stages_encadres_par_enseignant = [];
foreach ($enseignants as $ens) {
    $stmt = $db->prepare("
        SELECT sa.*, 
               u.nom as etudiant_nom, 
               u.prenom as etudiant_prenom,
               COALESCE(NULLIF(sa.matricule, ''), et.matricule) as stage_matricule,
               e.nom_entreprise,
               de.statut as demande_statut
        FROM stages_admin sa
        JOIN etudiants et ON sa.etudiant_id = et.id
        JOIN utilisateurs u ON et.utilisateur_id = u.id
        LEFT JOIN entreprises e ON sa.entreprise_id = e.id
        LEFT JOIN demandes_encadrement de ON sa.id = de.stage_admin_id AND de.statut != 'refusee'
        WHERE sa.enseignant_id = ?
        ORDER BY u.nom
    ");
    $stmt->execute([$ens['id']]);
    $stages_encadres_par_enseignant[$ens['id']] = $stmt->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Encadrants — Administration</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* === Styles identiques === */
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
        .sidebar.collapsed .s-label, .sidebar.collapsed .menu-item span, .sidebar.collapsed .sidebar-text, .sidebar.collapsed .profile-section { display: none; }
        .sidebar.collapsed .menu-item { justify-content: center; padding: 13px; }
        .sidebar-header { padding: 16px; background: var(--blue-dark); display: flex; flex-direction: column; align-items: center; gap: 6px; }
        .sidebar-logo-title { font-size: 18px; font-weight: 800; color: white; }
        .sidebar-logo-title span { color: var(--green-main); }
        .sidebar-logo-sub { font-size: 10px; color: rgba(255,255,255,0.65); text-align: center; }
        .profile-section { padding: 14px 16px; background: var(--blue-light); border-bottom: 1px solid var(--border); display: flex; align-items: center; gap: 10px; }
        .profile-name { font-size: 13px; font-weight: 700; color: var(--text); }
        .profile-role { font-size: 11px; color: var(--text-muted); }
        .s-label { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: .08em; color: var(--text-muted); padding: 12px 16px 4px; }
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
        .menu-item:hover { background: var(--blue-light); color: var(--blue-main); transform: translateX(4px); }
        .menu-item.active { background: var(--blue-light); color: var(--blue-main); font-weight: 600; border-left: 3px solid var(--green-main); padding-left: 11px; }
        .menu-item i { width: 22px; font-size: 17px; text-align: center; }
        .main-content { margin-left: var(--sidebar-w); min-height: 100vh; transition: margin-left .3s; }
        .main-content.expanded { margin-left: 72px; }
        .navbar { position: sticky; top: 0; z-index: 999; background: var(--blue-dark); border-bottom: 3px solid var(--green-main); padding: 0 24px; height: 60px; display: flex; align-items: center; justify-content: space-between; }
        .navbar-left { display: flex; align-items: center; gap: 14px; }
        .navbar-right { display: flex; align-items: center; gap: 10px; }
        .toggle-btn { background: rgba(255,255,255,.12); border: none; cursor: pointer; width: 36px; height: 36px; border-radius: 8px; color: white; font-size: 17px; }
        .toggle-btn:hover { background: rgba(255,255,255,.22); }
        .breadcrumb { font-size: 13px; font-weight: 600; color: rgba(255,255,255,.75); }
        .breadcrumb span { color: var(--green-main); }
        .user-info { display: flex; align-items: center; gap: 8px; padding: 5px 10px; border-radius: 8px; background: rgba(255,255,255,.1); cursor: pointer; }
        .user-info span { font-size: 13px; color: white; }
        .page-inner { padding: 24px 28px; }
        .page-title { font-size: 22px; font-weight: 700; color: var(--text); margin-bottom: 22px; }

        .card { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); padding: 20px; margin-bottom: 18px; }
        .card-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; padding-bottom: 12px; border-bottom: 2px solid var(--border); }
        .card-title { font-size: 16px; font-weight: 700; color: var(--text); }

        .badge { display: inline-flex; align-items: center; padding: 3px 10px; border-radius: 20px; font-size: 11px; font-weight: 600; }
        .badge-info { background: #dbeafe; color: #1e40af; }
        .badge-success { background: #d1fae5; color: #065f46; }
        .badge-warning { background: #fef3c7; color: #92400e; }
        .badge-secondary { background: #e5e7eb; color: #4b5563; }

        .btn { display: inline-flex; align-items: center; gap: 5px; padding: 6px 14px; border-radius: var(--radius-sm); border: none; cursor: pointer; font-size: 12px; font-weight: 600; transition: all .2s; text-decoration: none; }
        .btn-primary { background: var(--blue-main); color: white; }
        .btn-primary:hover { background: var(--blue-dark); }
        .btn-green { background: var(--green-main); color: white; }
        .btn-green:hover { background: var(--green-dark); }
        .btn-sm { padding: 4px 10px; font-size: 11px; }

        .alert { padding: 12px 16px; border-radius: 12px; margin-bottom: 20px; font-size: 13px; }
        .alert-success { background: #d1fae5; color: #065f46; border: 1px solid #a7f3d0; }
        .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }

        .encadrant-block { border: 1px solid var(--border); border-radius: 8px; margin-bottom: 20px; padding: 15px; background: var(--surface); }
        .encadrant-header { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 10px; }
        .encadrant-stages ul { list-style: none; padding-left: 10px; margin: 5px 0 10px 0; }
        .encadrant-stages li { padding: 2px 0; font-size: 14px; }
        .checkbox-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin: 10px 0; }
        .checkbox-grid label { display: flex; align-items: center; gap: 8px; font-size: 13px; padding: 4px 8px; border-radius: 4px; background: var(--bg); cursor: pointer; }
        .checkbox-grid label:hover { background: var(--blue-light); }
        .checkbox-grid input[type="checkbox"] { width: 16px; height: 16px; cursor: pointer; }
        .btn-group { margin-top: 10px; display: flex; gap: 10px; flex-wrap: wrap; }
        .source-badge { font-size: 10px; opacity: 0.7; }
        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.mobile-open { transform: translateX(0); }
            .main-content { margin-left: 0; }
            .page-inner { padding: 16px; }
            .checkbox-grid { grid-template-columns: 1fr; }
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
    <div class="sidebar-header"><div class="sb-brand"><img src="logo.png" alt="Logo SupNum" class="sb-logo"><div class="sb-brand-text"><div class="sidebar-logo-title">Sup<span>Num</span> <small class="sb-gpis">GPIS</small></div><div class="sidebar-logo-sub">Institut Supérieur du Numérique</div></div></div></div>
    <div class="profile-section">
        <div style="width:44px;height:44px;border-radius:50%;background:white;display:flex;align-items:center;justify-content:center;font-size:20px;font-weight:700;color:var(--blue-dark);">A</div>
        <div class="sidebar-text">
            <div class="profile-name"><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></div>
            <div class="profile-role">Administrateur</div>
        </div>
    </div>
    <?php require_once __DIR__ . '/../config/admin_menu.php'; admin_menu('encadrants.php', []); ?>
</div>

<!-- ===== MAIN CONTENT ===== -->
<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Encadrants</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
        <div class="page-title">Gestion des encadrants</div>
        <div class="alert alert-success" style="background:var(--blue-light);color:var(--text);border-color:var(--border);">ℹ️ Seuls les stages <strong>S6</strong> (fin de licence) ont un encadrant. Le stage <strong>S4</strong> n'en a pas : il est noté par le <a href="jury_stage.php">jury stage</a>. Un étudiant déjà encadré n'apparaît plus dans les listes.</div>

        <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <div class="card">
            <div class="card-header">
                <span class="card-title"> Liste des enseignants et leurs stages encadrés</span>
                <span class="badge badge-info"><?= count($enseignants) ?> enseignant(s)</span>
            </div>
            <?php if (!empty($enseignants)): ?>
                <?php foreach ($enseignants as $ens): 
                    $stages_encadres = $stages_encadres_par_enseignant[$ens['id']] ?? [];
                ?>
                <div class="encadrant-block">
                    <div class="encadrant-header">
                        <div>
                            <strong><?= htmlspecialchars($ens['prenom'] . ' ' . $ens['nom']) ?></strong>
                            <span class="badge badge-info"><?= count($stages_encadres) ?> stage(s) encadré(s)</span>
                        </div>
                    </div>
                    <?php if (!empty($stages_encadres)): ?>
                        <div class="encadrant-stages">
                            <strong>Stages encadrés :</strong>
                            <ul>
                                <?php foreach ($stages_encadres as $se): ?>
                                    <li>
                                        • <?= htmlspecialchars($se['etudiant_prenom'] . ' ' . $se['etudiant_nom']) ?> 
                                        (Matricule: <?= htmlspecialchars($se['stage_matricule'] ?? '—') ?>)
                                        <?= htmlspecialchars($se['nom_entreprise'] ? ' - ' . $se['nom_entreprise'] : '') ?>
                                        - <?= htmlspecialchars($se['type_stage']) ?>
                                        <?php if ($se['date_debut'] && $se['date_fin']): ?>
                                            (du <?= date('d/m/Y', strtotime($se['date_debut'])) ?> au <?= date('d/m/Y', strtotime($se['date_fin'])) ?>)
                                        <?php else: ?>
                                            (dates non renseignées)
                                        <?php endif; ?>
                                        <?php if ($se['demande_statut'] === 'en_attente'): ?>
                                            <span class="badge badge-warning">Demande en attente</span>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php else: ?>
                        <p style="color:var(--text-muted); font-size:13px; margin-top:5px;">Aucun stage encadré actuellement.</p>
                    <?php endif; ?>

                    <!-- Formulaire pour assigner des stagiaires à cet enseignant -->
                    <form method="POST" action="">
                        <input type="hidden" name="enseignant_id" value="<?= $ens['id'] ?>">
                        <div style="margin-top:15px; border-top:1px dashed var(--border); padding-top:12px;">
                            <strong><i class="fas fa-user-plus"></i> Ajouter un stagiaire encadré pour <?= htmlspecialchars($ens['prenom'] . ' ' . $ens['nom']) ?></strong>
                            <div class="checkbox-grid">
                                <?php 
                                $found = false;
                                foreach ($stages_disponibles as $stage): 
                                    // Vérifier que ce stage n'est pas déjà encadré par cet enseignant (normalement déjà exclu)
                                    $deja_encadre = false;
                                    foreach ($stages_encadres as $se) {
                                        if ($se['id'] == $stage['id']) {
                                            $deja_encadre = true;
                                            break;
                                        }
                                    }
                                    if ($deja_encadre) continue;
                                    $found = true;
                                ?>
                                    <label>
                                        <input type="checkbox" name="stages_ids[]" value="<?= $stage['id'] ?>">
                                        <span>
                                            <?= htmlspecialchars($stage['etudiant_prenom'] . ' ' . $stage['etudiant_nom']) ?> 
                                            (Matricule: <?= htmlspecialchars($stage['stage_matricule'] ?? '—') ?>) 
                                            - <?= htmlspecialchars($stage['type_stage']) ?>
                                            <?= htmlspecialchars($stage['nom_entreprise'] ? ' - ' . $stage['nom_entreprise'] : '') ?>
                                            <span class="source-badge badge badge-secondary">
                                                <?= $stage['source'] === 'admin' ? 'Admin' : 'Entreprise' ?>
                                            </span>
                                        </span>
                                    </label>
                                <?php endforeach; ?>
                                <?php if (!$found): ?>
                                    <p style="color:var(--text-muted); font-size:13px; grid-column:1/-1;">Aucun étudiant disponible à encadrer pour cet enseignant.</p>
                                <?php endif; ?>
                            </div>
                            <?php if ($found): ?>
                            <div class="btn-group">
                                <button type="submit" name="assigner_groupes" class="btn btn-green" onclick="return confirm('Envoyer les demandes d\'encadrement pour les étudiants sélectionnés à cet enseignant ?')">
                                    <i class="fas fa-paper-plane"></i> Envoyer les demandes
                                </button>
                            </div>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
                <?php endforeach; ?>
            <?php else: ?>
                <p style="text-align:center;padding:20px;color:var(--text-muted);">Aucun enseignant enregistré.</p>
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