<?php
session_start();
require_once '../config/database.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
require_once '../config/soutenance.php';
sout_installer($db);
$message = '';
$error = '';
$modification_active = isset($_GET['modifier']) ? intval($_GET['modifier']) : 0;
$search = isset($_GET['search']) ? trim($_GET['search']) : '';

// ============================================================
// EXPORTER EN CSV (sans bibliothèque externe)
// ============================================================
if (isset($_GET['exporter'])) {
    $sql = "
        SELECT 
            et.matricule,
            COALESCE(ni.note_globale, (ng.note1 + ng.note2 + ng.note3 + ng.note4)) as note_finale
        FROM etudiants et
        JOIN membres_equipe me ON et.id = me.etudiant_id
        JOIN equipes eq ON me.equipe_id = eq.id AND eq.archivee = 0
        JOIN projets p ON eq.projet_id = p.id
        LEFT JOIN notes_groupes ng ON ng.equipe_id = eq.id AND ng.statut = 'publie'
        LEFT JOIN notes_individuelles ni ON ni.etudiant_id = et.id AND ni.equipe_id = eq.id AND ni.statut = 'publie'
        WHERE eq.projet_id IS NOT NULL
          AND et.id NOT IN (SELECT x.etudiant_id FROM soutenance_exclusions x WHERE x.equipe_id = eq.id)
          AND (ng.note1 IS NOT NULL OR ng.note2 IS NOT NULL OR ng.note3 IS NOT NULL OR ng.note4 IS NOT NULL)
        ORDER BY et.matricule
    ";
    $stmt = $db->prepare($sql);
    $stmt->execute();
    $data = $stmt->fetchAll();

    // Entêtes HTTP pour forcer le téléchargement
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="notes_etudiants_' . date('Y-m-d') . '.csv"');

    // Ajout du BOM UTF-8 pour que Excel reconnaisse l'encodage
    echo "\xEF\xBB\xBF";

    $output = fopen('php://output', 'w');
    // Séparateur point-virgule (compatible avec Excel en région française)
    fputcsv($output, ['Matricule', 'Note finale'], ';');
    foreach ($data as $row) {
        $note = $row['note_finale'] !== null ? number_format($row['note_finale'], 2) : '—';
        fputcsv($output, [$row['matricule'], $note], ';');
    }
    fclose($output);
    exit;
}

// ============================================================
// PUBLIER UNE NOTE
// ============================================================
if (isset($_GET['publier'])) {
    $id = intval($_GET['publier']);
    $type = isset($_GET['type']) && $_GET['type'] === 'groupe' ? 'groupe' : 'individuelle';
    $table = ($type === 'groupe') ? 'notes_groupes' : 'notes_individuelles';
    $stmt = $db->prepare("UPDATE $table SET statut = 'publie', date_publication = NOW() WHERE id = ? AND statut = 'soumis'");
    $stmt->execute([$id]);
    if ($stmt->rowCount() > 0) $message = "✅ Note publiée avec succès !";
    else $error = "❌ Erreur ou note déjà publiée.";
}

// ============================================================
// PUBLIER TOUTES LES NOTES SOUMISES
// ============================================================
if (isset($_GET['publier_toutes'])) {
    $db->beginTransaction();
    try {
        $stmt = $db->prepare("UPDATE notes_groupes SET statut = 'publie', date_publication = NOW() WHERE statut = 'soumis'");
        $stmt->execute();
        $stmt = $db->prepare("UPDATE notes_individuelles SET statut = 'publie', date_publication = NOW() WHERE statut = 'soumis' AND note_globale IS NOT NULL");
        $stmt->execute();
        $db->commit();
        $message = "✅ Toutes les notes soumises (non vides) ont été publiées !";
    } catch (Exception $e) {
        $db->rollBack();
        $error = "❌ Erreur : " . msg_erreur($e);
    }
}

// ============================================================
// MODIFIER UNE NOTE (admin)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'modifier_note') {
    $id = intval($_POST['note_id']);
    $type = $_POST['type'] ?? 'individuelle';
    $table = ($type === 'groupe') ? 'notes_groupes' : 'notes_individuelles';

    if ($type === 'individuelle') {
        $note_globale = isset($_POST['note_globale']) && trim($_POST['note_globale']) !== '' ? floatval($_POST['note_globale']) : null;
        if ($note_globale === null) {
            $error = "❌ La note individuelle ne peut pas être vide.";
        } else {
            $stmt = $db->prepare("UPDATE $table SET note_globale = ?, statut = 'soumis' WHERE id = ?");
            $stmt->execute([$note_globale, $id]);
            if ($stmt->rowCount() > 0) $message = "✅ Note modifiée (remise en statut 'soumis').";
            else $error = "❌ Aucune modification effectuée.";
        }
    } else {
        $note1 = isset($_POST['note1']) && trim($_POST['note1']) !== '' ? floatval($_POST['note1']) : null;
        $note2 = isset($_POST['note2']) && trim($_POST['note2']) !== '' ? floatval($_POST['note2']) : null;
        $note3 = isset($_POST['note3']) && trim($_POST['note3']) !== '' ? floatval($_POST['note3']) : null;
        $note4 = isset($_POST['note4']) && trim($_POST['note4']) !== '' ? floatval($_POST['note4']) : null;
        // Barème : Implémentation /10, Présentation /4, Réponses /2, Rapport /4
        $note1 = $note1 !== null ? max(0, min(10, $note1)) : null;
        $note2 = $note2 !== null ? max(0, min(4, $note2)) : null;
        $note3 = $note3 !== null ? max(0, min(2, $note3)) : null;
        $note4 = $note4 !== null ? max(0, min(4, $note4)) : null;
        if ($note1 === null && $note2 === null && $note3 === null && $note4 === null) {
            $error = "❌ Au moins une note de groupe doit être renseignée.";
        } else {
            $stmt = $db->prepare("UPDATE $table SET note1 = ?, note2 = ?, note3 = ?, note4 = ?, statut = 'soumis' WHERE id = ?");
            $stmt->execute([$note1, $note2, $note3, $note4, $id]);
            if ($stmt->rowCount() > 0) $message = "✅ Note modifiée (remise en statut 'soumis').";
            else $error = "❌ Aucune modification effectuée.";
        }
    }
}

// ============================================================
// SUPPRIMER UNE NOTE
// ============================================================
if (isset($_GET['supprimer'])) {
    $id = intval($_GET['supprimer']);
    $type = isset($_GET['type']) && $_GET['type'] === 'groupe' ? 'groupe' : 'individuelle';
    $table = ($type === 'groupe') ? 'notes_groupes' : 'notes_individuelles';
    $stmt = $db->prepare("DELETE FROM $table WHERE id = ?");
    $stmt->execute([$id]);
    $message = "🗑️ Note supprimée.";
}

// ============================================================
// RÉCUPÉRATION DES NOTES (avec recherche)
// ============================================================
$sql_indiv = "
    SELECT 
        'individuelle' as type,
        ni.id,
        ni.equipe_id,
        eq.nom as equipe_nom,
        ni.etudiant_id,
        u_etud.nom as etudiant_nom,
        u_etud.prenom as etudiant_prenom,
        et.matricule,
        ni.projet_id,
        p.titre as projet_titre,
        ni.note_globale,
        NULL as note1,
        NULL as note2,
        NULL as note3,
        NULL as note4,
        ni.enseignant_id,
        u_ens.nom as enseignant_nom,
        u_ens.prenom as enseignant_prenom,
        ni.statut,
        ni.date_soumission,
        ni.date_publication
    FROM notes_individuelles ni
    JOIN equipes eq ON ni.equipe_id = eq.id AND eq.archivee = 0
    JOIN etudiants et ON ni.etudiant_id = et.id
    JOIN utilisateurs u_etud ON et.utilisateur_id = u_etud.id
    JOIN projets p ON ni.projet_id = p.id
    JOIN enseignants ens ON ni.enseignant_id = ens.id
    JOIN utilisateurs u_ens ON ens.utilisateur_id = u_ens.id
    WHERE ni.note_globale IS NOT NULL
";

$sql_group = "
    SELECT 
        'groupe' as type,
        ng.id,
        ng.equipe_id,
        eq.nom as equipe_nom,
        NULL as etudiant_id,
        NULL as etudiant_nom,
        NULL as etudiant_prenom,
        (SELECT GROUP_CONCAT(CONCAT(et.matricule, ' · ', um.prenom, ' ', um.nom) ORDER BY et.matricule SEPARATOR ', ') 
         FROM membres_equipe me 
         JOIN etudiants et ON me.etudiant_id = et.id 
         JOIN utilisateurs um ON um.id = et.utilisateur_id
         WHERE me.equipe_id = eq.id
           AND me.etudiant_id NOT IN (SELECT x.etudiant_id FROM soutenance_exclusions x WHERE x.equipe_id = eq.id)) as matricule,
        ng.projet_id,
        p.titre as projet_titre,
        NULL as note_globale,
        ng.note1,
        ng.note2,
        ng.note3,
        ng.note4,
        ng.enseignant_id,
        u_ens.nom as enseignant_nom,
        u_ens.prenom as enseignant_prenom,
        ng.statut,
        ng.date_soumission,
        ng.date_publication
    FROM notes_groupes ng
    JOIN equipes eq ON ng.equipe_id = eq.id AND eq.archivee = 0
    JOIN projets p ON ng.projet_id = p.id
    JOIN enseignants ens ON ng.enseignant_id = ens.id
    JOIN utilisateurs u_ens ON ens.utilisateur_id = u_ens.id
    WHERE ng.note1 IS NOT NULL OR ng.note2 IS NOT NULL OR ng.note3 IS NOT NULL OR ng.note4 IS NOT NULL
";

$sql = $sql_indiv . " UNION " . $sql_group;
if (!empty($search)) {
    $sql = "SELECT * FROM ($sql) as t WHERE t.matricule LIKE '%$search%' OR t.equipe_nom LIKE '%$search%' OR t.projet_titre LIKE '%$search%' OR t.etudiant_nom LIKE '%$search%' OR t.etudiant_prenom LIKE '%$search%'";
}
$sql .= " ORDER BY date_soumission DESC";
$notes = $db->query($sql)->fetchAll();

$nb_soumis = count(array_filter($notes, fn($n) => $n['statut'] === 'soumis'));
$nb_publie = count(array_filter($notes, fn($n) => $n['statut'] === 'publie'));
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des notes — Administration</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* ===== STYLES COMPLETS (inchangés) ===== */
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
        *, *::before, *::after { margin:0; padding:0; box-sizing:border-box; }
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
        .menu-item { display: flex; align-items: center; gap: 12px; padding: 11px 14px; margin: 2px 8px; border-radius: var(--radius-sm); cursor: pointer; color: var(--text-sec); font-size: 14px; font-weight: 500; transition: all .2s; text-decoration: none; }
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
        .page-title { font-size: 24px; font-weight: 700; color: var(--text); margin-bottom: 22px; }

        .card { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); padding: 20px; margin-bottom: 18px; }
        .card-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; padding-bottom: 12px; border-bottom: 2px solid var(--border); }
        .card-title { font-size: 18px; font-weight: 700; color: var(--text); }

        .badge { display: inline-flex; align-items: center; padding: 3px 10px; border-radius: 20px; font-size: 11px; font-weight: 600; }
        .badge-success { background: #d1fae5; color: #065f46; }
        .badge-warning { background: #fef3c7; color: #92400e; }
        .badge-danger { background: #fee2e2; color: #991b1b; }
        .badge-info { background: #dbeafe; color: #1e40af; }
        .badge-publie { background: #10b981; color: white; }
        .badge-secondary { background: #e5e7eb; color: #4b5563; }

        .btn { display: inline-flex; align-items: center; gap: 5px; padding: 6px 14px; border-radius: var(--radius-sm); border: none; cursor: pointer; font-size: 12px; font-weight: 600; transition: all .2s; text-decoration: none; }
        .btn-green { background: var(--green-main); color: white; }
        .btn-green:hover { background: var(--green-dark); }
        .btn-primary { background: var(--blue-main); color: white; }
        .btn-primary:hover { background: var(--blue-dark); }
        .btn-danger { background: #ef4444; color: white; }
        .btn-danger:hover { background: #dc2626; }
        .btn-warning { background: #f59e0b; color: white; }
        .btn-warning:hover { background: #d97706; }
        .btn-sm { padding: 4px 10px; font-size: 11px; }
        .btn-export { background: #10b981; color: white; }
        .btn-export:hover { background: #059669; }

        .alert { padding: 12px 16px; border-radius: 12px; margin-bottom: 20px; font-size: 13px; }
        .alert-success { background: #d1fae5; color: #065f46; border: 1px solid #a7f3d0; }
        .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }

        .search-bar { display: flex; gap: 10px; margin-bottom: 20px; flex-wrap: wrap; align-items: center; }
        .search-bar input { flex: 1; min-width: 200px; padding: 10px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--bg); color: var(--text); }
        .search-bar input:focus { outline: none; border-color: var(--green-main); }

        .stats-notes { display: flex; gap: 20px; flex-wrap: wrap; margin-bottom: 15px; }
        .stats-notes .stat { background: var(--bg); padding: 10px 20px; border-radius: var(--radius-sm); border: 1px solid var(--border); }

        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        thead th { background: var(--blue-main); color: white; padding: 11px 14px; text-align: left; font-size: 13px; font-weight: 600; }
        td { padding: 11px 14px; border-bottom: 1px solid var(--border); vertical-align: middle; }
        tr:hover td { background: var(--blue-light); }

        .form-modif { display: inline-flex; gap: 3px; align-items: center; flex-wrap: wrap; }
        .form-modif input { width: 65px; padding: 4px; border: 1px solid var(--border); border-radius: 4px; background: var(--bg); color: var(--text); text-align: center; }
        .form-modif input:focus { outline: none; border-color: var(--green-main); }

        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.mobile-open { transform: translateX(0); }
            .main-content { margin-left: 0; }
            .page-inner { padding: 16px; }
            .form-modif { flex-direction: column; align-items: stretch; }
            .form-modif input { width: 100%; }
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
        <div style="width:44px;height:44px;border-radius:50%;background:white;display:flex;align-items:center;justify-content:center;font-size:20px;font-weight:700;color:var(--blue-dark);">A</div>
        <div class="sidebar-text">
            <div class="profile-name"><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></div>
            <div class="profile-role">Administrateur</div>
        </div>
    </div>
    <?php require_once __DIR__ . '/../config/admin_menu.php'; admin_menu('notes.php', []); ?>
</div>

<!-- ===== MAIN CONTENT ===== -->
<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Gestion des notes</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
        <div class="page-title">Gestion des notes</div>

        <?php if ($message): ?><div class="alert alert-success"><?= $message ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <!-- Barre de recherche -->
        <div class="search-bar">
            <form method="GET" action="" style="display:flex; gap:10px; flex-wrap:wrap; width:100%;">
                <input type="text" name="search" placeholder="Rechercher par matricule, groupe, projet, nom..." value="<?= htmlspecialchars($search) ?>">
                <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> Rechercher</button>
                <?php if (!empty($search)): ?>
                    <a href="notes.php" class="btn btn-danger"><i class="fas fa-times"></i> Réinitialiser</a>
                <?php endif; ?>
            </form>
        </div>

        <!-- Boutons d'action -->
        <div style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom:15px;">
            <a href="?exporter" class="btn btn-export"><i class="fas fa-file-csv"></i> Exporter (CSV)</a>
            <?php if ($nb_soumis > 0): ?>
                <a href="?publier_toutes" class="btn btn-green" onclick="return confirm('Publier toutes les notes soumises ?')"><i class="fas fa-check-double"></i> Publier toutes</a>
            <?php endif; ?>
        </div>

        <div class="stats-notes">
            <div class="stat">Total : <strong><?= count($notes) ?></strong></div>
            <div class="stat"> En attente (soumis) : <strong><?= $nb_soumis ?></strong></div>
            <div class="stat">✅ Publiées : <strong><?= $nb_publie ?></strong></div>
        </div>

        <div class="card">
            <div class="card-header">
                <span class="card-title">Liste des notes</span>
                <span class="badge badge-info"><?= count($notes) ?> note(s)</span>
            </div>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Type</th>
                            <th>Étudiant / Groupe</th>
                            <th>Matricule / Membres</th>
                            <th>Projet</th>
                            <th>Note(s)</th>
                            <th>Enseignant</th>
                            <th>Statut</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($notes as $n):
                            $statut = $n['statut'] ?? 'brouillon';
                            $badge = $statut === 'publie' ? 'badge-publie' : ($statut === 'soumis' ? 'badge-info' : 'badge-warning');
                            $modifiable = ($modification_active == $n['id']);
                            $nom = ($n['type'] === 'individuelle') 
                                ? htmlspecialchars($n['etudiant_prenom'] . ' ' . $n['etudiant_nom'])
                                : htmlspecialchars($n['equipe_nom']);
                            $matricules = $n['matricule'] ?? '—';

                            if ($n['type'] === 'individuelle') {
                                $note_aff = $modifiable ? 
                                    '<input type="number" name="note_globale" value="'.$n['note_globale'].'" step="0.01" min="0" max="20" form="formModif'.$n['id'].'">' :
                                    ($n['note_globale'] ?? '—') . ' /20';
                            } else {
                                if ($modifiable) {
                                    $note_aff = '<input type="number" name="note1" title="Implémentation /10" value="'.$n['note1'].'" step="0.01" min="0" max="10" form="formModif'.$n['id'].'" style="width:50px;"> ';
                                    $note_aff .= '<input type="number" name="note2" title="Présentation /4" value="'.$n['note2'].'" step="0.01" min="0" max="4" form="formModif'.$n['id'].'" style="width:50px;"> ';
                                    $note_aff .= '<input type="number" name="note3" title="Réponses /2" value="'.$n['note3'].'" step="0.01" min="0" max="2" form="formModif'.$n['id'].'" style="width:50px;"> ';
                                    $note_aff .= '<input type="number" name="note4" title="Rapport /4" value="'.$n['note4'].'" step="0.01" min="0" max="4" form="formModif'.$n['id'].'" style="width:50px;">';
                                } else {
                                    $total = ($n['note1'] ?? 0) + ($n['note2'] ?? 0) + ($n['note3'] ?? 0) + ($n['note4'] ?? 0);
                                    $note_aff = 'I:'.$n['note1'].' | P:'.$n['note2'].' | R:'.$n['note3'].' | Rap:'.$n['note4'].' = <strong>'.number_format($total,2).'</strong>/20';
                                }
                            }
                        ?>
                        <tr>
                            <td><span class="badge badge-secondary"><?= $n['type'] === 'individuelle' ? 'Individuelle' : 'Groupe' ?></span></td>
                            <td><?= $nom ?></td>
                            <td><?= str_replace(', ', '<br>', htmlspecialchars($matricules)) ?></td>
                            <td><?= htmlspecialchars($n['projet_titre']) ?></td>
                            <td><?= $note_aff ?></td>
                            <td><?= htmlspecialchars($n['enseignant_prenom'] . ' ' . $n['enseignant_nom']) ?></td>
                            <td><span class="badge <?= $badge ?>"><?= $statut ?></span></td>
                            <td>
                                <?php if ($statut !== 'publie'): ?>
                                    <a href="?modifier=<?= $n['id'] ?>" class="btn btn-warning btn-sm"><i class="fas fa-edit"></i> Modifier</a>
                                    <?php if ($modifiable): ?>
                                        <form method="POST" style="display:inline;" id="formModif<?= $n['id'] ?>">
                                            <input type="hidden" name="action" value="modifier_note">
                                            <input type="hidden" name="note_id" value="<?= $n['id'] ?>">
                                            <input type="hidden" name="type" value="<?= $n['type'] ?>">
                                            <?php if ($n['type'] === 'individuelle'): ?>
                                                <input type="hidden" name="note_globale" value="<?= $n['note_globale'] ?? '' ?>">
                                            <?php else: ?>
                                                <input type="hidden" name="note1" title="Implémentation /10" value="<?= $n['note1'] ?? '' ?>">
                                                <input type="hidden" name="note2" value="<?= $n['note2'] ?? '' ?>">
                                                <input type="hidden" name="note3" value="<?= $n['note3'] ?? '' ?>">
                                                <input type="hidden" name="note4" value="<?= $n['note4'] ?? '' ?>">
                                            <?php endif; ?>
                                            <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-save"></i> Enregistrer</button>
                                        </form>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <?php if ($statut === 'soumis'): ?>
                                    <a href="?publier=<?= $n['id'] ?>&type=<?= $n['type'] ?>" class="btn btn-green btn-sm"><i class="fas fa-check"></i> Publier</a>
                                <?php endif; ?>
                                <a href="rapport_evaluation.php?equipe=<?= (int)$n['equipe_id'] ?>" class="btn btn-primary btn-sm" title="Rapport d'évaluation (imprimable)"><i class="fas fa-file-alt"></i> Rapport</a>
                                <a href="?supprimer=<?= $n['id'] ?>&type=<?= $n['type'] ?>" class="btn btn-danger btn-sm" onclick="return confirm('Supprimer cette note ?')"><i class="fas fa-trash"></i></a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($notes)): ?>
                        <tr><td colspan="8" style="text-align:center;padding:30px;color:var(--text-muted);">Aucune note renseignée.</td></tr>
                        <?php endif; ?>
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
</body>
</html>