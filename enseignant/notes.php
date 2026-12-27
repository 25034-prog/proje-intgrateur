<?php
session_start();
require_once '../config/database.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'enseignant') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
require_once __DIR__ . '/../config/jury.php';
require_once __DIR__ . '/../config/soutenance.php';
sout_installer($db);
require_once __DIR__ . '/../config/planning.php';
planning_calculer($db);
$est_jury = est_jury($db, (int)$_SESSION['user_id']);
if (!$est_jury) {
    header('Location: dashboard.php?jury=non');
    exit;
}
$user_id = $_SESSION['user_id'];
$message = '';
$error = '';
$search_matricule = isset($_GET['search']) ? trim($_GET['search']) : '';

$stmt = $db->prepare("SELECT id FROM enseignants WHERE utilisateur_id = ?");
$stmt->execute([$user_id]);
$enseignant = $stmt->fetch();
$enseignant_id = $enseignant['id'] ?? 0;

if (!$enseignant_id) {
    die("Profil enseignant incomplet.");
}

// ============================================================
// RETIRER / RÉTABLIR UN ÉTUDIANT DE LA SOUTENANCE
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'sout_via_bouton' && isset($_POST['sout'])) {
    $parts = explode('|', (string)$_POST['sout']);
    if (count($parts) === 3) { $_POST['action'] = $parts[0]; $_POST['equipe_id'] = $parts[1]; $_POST['etudiant_id'] = $parts[2]; }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['sout_exclure', 'sout_retablir'], true)) {
    $eq = (int)($_POST['equipe_id'] ?? 0);
    $et = (int)($_POST['etudiant_id'] ?? 0);
    $ok = $db->prepare("SELECT 1 FROM jury_groupes WHERE enseignant_id = ? AND equipe_id = ?");
    $ok->execute([$enseignant_id, $eq]);
    $q = $db->prepare("SELECT et.utilisateur_id, et.matricule, eq.nom AS equipe_nom FROM membres_equipe me JOIN etudiants et ON et.id = me.etudiant_id JOIN equipes eq ON eq.id = me.equipe_id WHERE me.equipe_id = ? AND et.id = ?");
    $q->execute([$eq, $et]);
    $info = $q->fetch();
    if (!$ok->fetchColumn() || !$info) {
        $msg = "❌ Ce groupe ne fait pas partie de vos groupes à soutenir.";
    } elseif ($_POST['action'] === 'sout_exclure') {
        $db->prepare("INSERT IGNORE INTO soutenance_exclusions (equipe_id, etudiant_id, exclu_par) VALUES (?, ?, ?)")->execute([$eq, $et, $user_id]);
        $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu) VALUES (?, 'general', ?, ?, 0)")
           ->execute([$info['utilisateur_id'], 'Retiré de la soutenance', "Le jury vous a retiré de la soutenance du groupe « " . $info['equipe_nom'] . " »."]);
        $admins = $db->query("SELECT id FROM utilisateurs WHERE role = 'administrateur'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($admins as $aid) {
            $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu) VALUES (?, 'general', ?, ?, 0)")
               ->execute([$aid, 'Étudiant retiré de la soutenance', "L'étudiant " . $info['matricule'] . " a été retiré de la soutenance du groupe « " . $info['equipe_nom'] . " » par le jury."]);
        }
        $msg = "✅ L'étudiant " . $info['matricule'] . " est retiré de la soutenance. Il ne figure plus dans la liste du groupe.";
    } else {
        $db->prepare("DELETE FROM soutenance_exclusions WHERE equipe_id = ? AND etudiant_id = ?")->execute([$eq, $et]);
        $msg = "✅ L'étudiant " . $info['matricule'] . " est rétabli dans la soutenance.";
    }
    header('Location: notes.php?msg=' . urlencode($msg));
    exit;
}

// ============================================================
// ENREGISTRER LES NOTES (brouillon ou soumis)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'enregistrer_notes') {
    $groupe_note1 = $_POST['groupe_note1'] ?? [];
    $groupe_note2 = $_POST['groupe_note2'] ?? [];
    $groupe_note3 = $_POST['groupe_note3'] ?? [];
    $groupe_note4 = $_POST['groupe_note4'] ?? [];
    $statut = isset($_POST['soumettre']) ? 'soumis' : 'brouillon';

    foreach ($groupe_note1 as $equipe_id => $note1) {
        $note1 = trim($note1) !== '' ? floatval($note1) : null;
        $note2 = isset($groupe_note2[$equipe_id]) && trim($groupe_note2[$equipe_id]) !== '' ? floatval($groupe_note2[$equipe_id]) : null;
        $note3 = isset($groupe_note3[$equipe_id]) && trim($groupe_note3[$equipe_id]) !== '' ? floatval($groupe_note3[$equipe_id]) : null;
        $note4 = isset($groupe_note4[$equipe_id]) && trim($groupe_note4[$equipe_id]) !== '' ? floatval($groupe_note4[$equipe_id]) : null;
        // Barème : Implémentation /10, Présentation /4, Réponses /2, Rapport /4
        $note1 = $note1 !== null ? max(0, min(10, $note1)) : null;
        $note2 = $note2 !== null ? max(0, min(4, $note2)) : null;
        $note3 = $note3 !== null ? max(0, min(2, $note3)) : null;
        $note4 = $note4 !== null ? max(0, min(4, $note4)) : null;
        
        $stmt = $db->prepare("SELECT projet_id FROM equipes WHERE id = ?");
        $stmt->execute([$equipe_id]);
        $projet = $stmt->fetch();
        $projet_id = $projet['projet_id'] ?? null;
        if (!$projet_id) continue;
        
        $stmt = $db->prepare("SELECT id, statut FROM notes_groupes WHERE equipe_id = ? AND enseignant_id = ?");
        $stmt->execute([$equipe_id, $enseignant_id]);
        $existant = $stmt->fetch();
        if ($existant) {
            if ($existant['statut'] === 'publie') continue;
            $stmt = $db->prepare("UPDATE notes_groupes SET note1 = ?, note2 = ?, note3 = ?, note4 = ?, statut = ?, date_soumission = IF(? = 'soumis', NOW(), date_soumission) WHERE id = ?");
            $stmt->execute([$note1, $note2, $note3, $note4, $statut, $statut, $existant['id']]);
        } else {
            $stmt = $db->prepare("INSERT INTO notes_groupes (equipe_id, projet_id, enseignant_id, note1, note2, note3, note4, statut, date_soumission) VALUES (?, ?, ?, ?, ?, ?, ?, ?, IF(? = 'soumis', NOW(), NULL))");
            $stmt->execute([$equipe_id, $projet_id, $enseignant_id, $note1, $note2, $note3, $note4, $statut, $statut]);
        }
    }

    // Notes individuelles (note_globale sur 20)
    $etudiant_note_globale = $_POST['etudiant_note_globale'] ?? [];

    foreach ($etudiant_note_globale as $etudiant_id => $note_globale) {
        $note_globale = trim($note_globale) !== '' ? floatval($note_globale) : null;
        
        $stmt = $db->prepare("SELECT me.equipe_id, e.projet_id FROM membres_equipe me JOIN equipes e ON me.equipe_id = e.id AND e.archivee = 0 WHERE me.etudiant_id = ? ORDER BY me.id DESC LIMIT 1");
        $stmt->execute([$etudiant_id]);
        $infos = $stmt->fetch();
        if (!$infos) continue;
        $equipe_id = $infos['equipe_id'];
        $projet_id = $infos['projet_id'];
        
        // La note individuelle est propre à l'équipe (un étudiant a une équipe par semestre)
        $stmt = $db->prepare("SELECT id, statut FROM notes_individuelles WHERE etudiant_id = ? AND enseignant_id = ? AND (equipe_id = ? OR equipe_id IS NULL) ORDER BY (equipe_id = ?) DESC LIMIT 1");
        $stmt->execute([$etudiant_id, $enseignant_id, $equipe_id, $equipe_id]);
        $existant = $stmt->fetch();
        if ($existant) {
            if ($existant['statut'] === 'publie') continue;
            $stmt = $db->prepare("UPDATE notes_individuelles SET note_globale = ?, statut = ?, date_soumission = IF(? = 'soumis', NOW(), date_soumission) WHERE id = ?");
            $stmt->execute([$note_globale, $statut, $statut, $existant['id']]);
        } else {
            $stmt = $db->prepare("INSERT INTO notes_individuelles (equipe_id, etudiant_id, enseignant_id, projet_id, note_globale, statut, date_soumission) VALUES (?, ?, ?, ?, ?, ?, IF(? = 'soumis', NOW(), NULL))");
            $stmt->execute([$equipe_id, $etudiant_id, $enseignant_id, $projet_id, $note_globale, $statut, $statut]);
        }
    }

    if ($statut === 'soumis') {
        $message = "✅ Notes soumises à l'administration pour validation.";
    } else {
        $message = "✅ Notes enregistrées en brouillon.";
    }
    header('Location: notes.php?msg=' . urlencode($message) . ($search_matricule ? '&search=' . urlencode($search_matricule) : ''));
    exit;
}

if (isset($_GET['msg'])) {
    $message = $_GET['msg'];
}

// ============================================================
// RÉCUPÉRATION DES GROUPES
// ============================================================
$sql = "
    SELECT e.id as equipe_id, e.nom as equipe_nom, p.titre as projet_titre, p.id as projet_id,
           ng.note1 as groupe_note1, ng.note2 as groupe_note2, ng.note3 as groupe_note3, ng.note4 as groupe_note4,
           ng.statut as groupe_statut,
           (SELECT GROUP_CONCAT(et.matricule SEPARATOR ', ') 
            FROM membres_equipe me 
            JOIN etudiants et ON me.etudiant_id = et.id 
            WHERE me.equipe_id = e.id
              AND me.etudiant_id NOT IN (SELECT x.etudiant_id FROM soutenance_exclusions x WHERE x.equipe_id = e.id)) AS matricules_membres
    FROM equipes e
    JOIN projets p ON e.projet_id = p.id
    LEFT JOIN notes_groupes ng ON ng.equipe_id = e.id AND ng.enseignant_id = ?
    WHERE e.projet_id IS NOT NULL AND e.archivee = 0
      AND e.id IN (SELECT jg.equipe_id FROM jury_groupes jg WHERE jg.enseignant_id = ?)
";
if (!empty($search_matricule)) {
    $sql .= " AND (SELECT COUNT(*) FROM membres_equipe me JOIN etudiants et ON me.etudiant_id = et.id WHERE me.equipe_id = e.id AND et.matricule LIKE ?) > 0";
    $sql .= " ORDER BY e.nom";
    $stmt = $db->prepare($sql);
    $stmt->execute([$enseignant_id, $enseignant_id, '%' . $search_matricule . '%']);
} else {
    $sql .= " ORDER BY e.nom";
    $stmt = $db->prepare($sql);
    $stmt->execute([$enseignant_id, $enseignant_id]);
}
$groupes = $stmt->fetchAll();
// membres de chaque groupe (avec indication des étudiants retirés)
foreach ($groupes as &$__g) {
    $m = $db->prepare("SELECT et.id, et.matricule, u.nom, u.prenom, (x.id IS NOT NULL) AS exclu
                       FROM membres_equipe me JOIN etudiants et ON et.id = me.etudiant_id JOIN utilisateurs u ON u.id = et.utilisateur_id
                       LEFT JOIN soutenance_exclusions x ON x.equipe_id = me.equipe_id AND x.etudiant_id = et.id
                       WHERE me.equipe_id = ? ORDER BY et.matricule");
    $m->execute([$__g['equipe_id']]);
    $__g['membres'] = $m->fetchAll();
}
unset($__g);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des notes — Enseignant</title>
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
        .btn-detail { background: #8b5cf6; color: white; }
        .btn-detail:hover { background: #7c3aed; }
        .btn-sm { padding: 4px 10px; font-size: 11px; }

        .alert { padding: 12px 16px; border-radius: 12px; margin-bottom: 20px; font-size: 13px; }
        .alert-success { background: #d1fae5; color: #065f46; border: 1px solid #a7f3d0; }
        .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }

        .search-bar { display: flex; gap: 10px; margin-bottom: 20px; flex-wrap: wrap; align-items: center; }
        .search-bar input { flex: 1; min-width: 200px; padding: 10px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--bg); color: var(--text); }
        .search-bar input:focus { outline: none; border-color: var(--green-main); }

        .groupe-block { border: 1px solid var(--border); border-radius: 8px; padding: 15px; margin-bottom: 20px; background: var(--bg); }
        .groupe-header { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; margin-bottom: 8px; }
        .groupe-membres { font-size: 13px; color: var(--text-muted); margin-bottom: 10px; }
        .groupe-membres strong { color: var(--text); }
        .groupe-inputs { display: flex; gap: 15px; flex-wrap: wrap; align-items: center; }
        .groupe-inputs .input-group { display: flex; align-items: center; gap: 5px; }
        .groupe-inputs input { width: 70px; padding: 4px; border: 1px solid var(--border); border-radius: 4px; background: var(--surface); color: var(--text); text-align: center; }
        .groupe-inputs input:focus { outline: none; border-color: var(--green-main); }
        .groupe-inputs input:disabled { background: #e5e7eb; color: #6b7280; cursor: not-allowed; }

        .sout-membres { display:flex; flex-wrap:wrap; gap:8px; margin-top:6px; }
        .sout-chip { display:inline-flex; align-items:center; gap:8px; background:var(--surface); border:1px solid var(--border); border-radius:999px; padding:4px 6px 4px 12px; font-weight:600; color:var(--text); }
        .sout-chip em { font-style:normal; font-size:11px; font-weight:600; color:#991b1b; }
        .sout-exclu { background:#fee2e2; border-color:#fecaca; text-decoration:line-through; }
        .sout-exclu em { text-decoration:none; }
        .sout-btn { border:none; border-radius:999px; padding:4px 10px; font-size:12px; font-weight:600; cursor:pointer; background:#fee2e2; color:#991b1b; font-family:inherit; }
        .sout-btn:hover { background:#ef4444; color:#fff; }
        .sout-btn.sout-ok { background:#d1fae5; color:#065f46; } .sout-btn.sout-ok:hover { background:#2db34a; color:#fff; }
        .detail-container { margin-top: 15px; border-top: 1px dashed var(--border); padding-top: 15px; display: none; }
        .detail-container.open { display: block; }
        .table-notes { width: 100%; border-collapse: collapse; font-size: 14px; }
        .table-notes th { background: var(--blue-main); color: white; padding: 6px; text-align: left; }
        .table-notes td { padding: 6px; border-bottom: 1px solid var(--border); vertical-align: middle; }
        .table-notes input { width: 60px; padding: 3px; border: 1px solid var(--border); border-radius: 4px; background: var(--surface); color: var(--text); text-align: center; }
        .table-notes input:focus { outline: none; border-color: var(--green-main); }
        .table-notes input:disabled { background: #e5e7eb; color: #6b7280; cursor: not-allowed; }

        .btn-group { margin-top: 20px; display: flex; gap: 10px; flex-wrap: wrap; }

        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.mobile-open { transform: translateX(0); }
            .main-content { margin-left: 0; }
            .page-inner { padding: 16px; }
            .groupe-inputs { flex-direction: column; align-items: stretch; }
            .groupe-inputs .input-group { justify-content: space-between; }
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
        <a href="stages.php" class="menu-item"><i class="fas fa-briefcase"></i><span>Stages</span></a>
        <?php if (!empty($est_jury)): ?>
        <a href="notes.php" class="menu-item active"><i class="fas fa-pen"></i><span>Note du jury</span></a>
        <?php endif; ?>
        <?php if (est_jury_stage($db, (int)$_SESSION['user_id'])): ?><a href="notes_stage.php" class="menu-item"><i class="fas fa-user-tie"></i><span>Note jury stage</span></a><?php endif; ?>
        <div class="s-label">Compte</div>
        <a href="../logout.php" class="menu-item"><i class="fas fa-sign-out-alt"></i><span>Déconnexion</span></a>
    </div>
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
                <span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Enseignant') ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
        <div class="page-title">Gestion des notes</div>
        <?= jury_bandeau($db, (int)$_SESSION['user_id']) ?>
        <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <!-- Barre de recherche par matricule -->
        <div class="search-bar">
            <form method="GET" action="" style="display:flex; gap:10px; flex-wrap:wrap; width:100%;">
                <input type="text" name="search" placeholder="Rechercher un étudiant par matricule..." value="<?= htmlspecialchars($search_matricule) ?>">
                <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> Rechercher</button>
                <?php if (!empty($search_matricule)): ?>
                    <a href="notes.php" class="btn btn-danger"><i class="fas fa-times"></i> Réinitialiser</a>
                <?php endif; ?>
            </form>
        </div>

        <div class="card">
            <div class="card-header"><span class="card-title"> Groupes et notes</span></div>
            <form method="POST" id="formSout">
                <input type="hidden" name="action" value="sout_via_bouton">
            </form>
            <form method="POST">
                <input type="hidden" name="action" value="enregistrer_notes">
                <?php foreach ($groupes as $g):
                    $statut = $g['groupe_statut'] ?? 'brouillon';
                    $disabled = ($statut === 'soumis' || $statut === 'publie') ? 'disabled' : '';
                    $total = ($g['groupe_note1'] ?? 0) + ($g['groupe_note2'] ?? 0) + ($g['groupe_note3'] ?? 0) + ($g['groupe_note4'] ?? 0);
                ?>
                <div class="groupe-block">
                    <div class="groupe-header">
                        <div>
                            <strong>Groupe : <?= htmlspecialchars($g['equipe_nom']) ?></strong>
                            <span class="badge badge-info">Projet : <?= htmlspecialchars($g['projet_titre']) ?></span>
                            <span class="badge <?= $statut === 'publie' ? 'badge-publie' : ($statut === 'soumis' ? 'badge-info' : 'badge-warning') ?>">Statut : <?= $statut ?></span>
                            <span class="badge badge-secondary">Total : <?= number_format($total, 2) ?>/20</span>
                        </div>
                    </div>
                    <!-- Affichage des matricules des membres du groupe -->
                    <div class="groupe-membres">
                        <strong>Membres à soutenir :</strong>
                        <div class="sout-membres">
                        <?php foreach ($g['membres'] as $mb): ?>
                            <span class="sout-chip <?= $mb['exclu'] ? 'sout-exclu' : '' ?>">
                                <?= htmlspecialchars($mb['matricule'] . ' · ' . $mb['prenom'] . ' ' . $mb['nom']) ?>
                                <?php if ($mb['exclu']): ?>
                                    <em>retiré</em>
                                    <button type="submit" form="formSout" name="sout" value="sout_retablir|<?= (int)$g['equipe_id'] ?>|<?= (int)$mb['id'] ?>" class="sout-btn sout-ok" title="Rétablir dans la soutenance"><i class="fas fa-undo"></i></button>
                                <?php else: ?>
                                    <button type="submit" form="formSout" name="sout" value="sout_exclure|<?= (int)$g['equipe_id'] ?>|<?= (int)$mb['id'] ?>" class="sout-btn" title="Retirer de la soutenance" onclick="return confirm('Retirer l\'étudiant <?= htmlspecialchars($mb['matricule']) ?> de la soutenance ? Il ne figurera plus dans la liste du groupe.')"><i class="fas fa-user-times"></i> Retirer</button>
                                <?php endif; ?>
                            </span>
                        <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="groupe-inputs">
                        <div class="input-group"><label>Implémentation /10</label><input type="number" name="groupe_note1[<?= $g['equipe_id'] ?>]" value="<?= $g['groupe_note1'] ?? '' ?>" step="0.01" min="0" max="10" <?= $disabled ?>></div>
                        <div class="input-group"><label>Présentation /4</label><input type="number" name="groupe_note2[<?= $g['equipe_id'] ?>]" value="<?= $g['groupe_note2'] ?? '' ?>" step="0.01" min="0" max="4" <?= $disabled ?>></div>
                        <div class="input-group"><label>Réponses /2</label><input type="number" name="groupe_note3[<?= $g['equipe_id'] ?>]" value="<?= $g['groupe_note3'] ?? '' ?>" step="0.01" min="0" max="2" <?= $disabled ?>></div>
                        <div class="input-group"><label>Rapport /4</label><input type="number" name="groupe_note4[<?= $g['equipe_id'] ?>]" value="<?= $g['groupe_note4'] ?? '' ?>" step="0.01" min="0" max="4" <?= $disabled ?>></div>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php if (empty($groupes)): ?>
                <p style="text-align:center;padding:20px;color:var(--text-muted);">
                    <?= !empty($search_matricule) ? 'Aucun groupe contenant ce matricule.' : "L'administrateur ne vous a pas encore attribué de groupes à soutenir." ?>
                </p>
                <?php endif; ?>
                <?php if (!empty($groupes)): ?>
                <div class="btn-group">
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Enregistrer (brouillon)</button>
                    <button type="submit" name="soumettre" value="1" class="btn btn-green" onclick="return confirm('Soumettre toutes les notes ? Elles ne pourront plus être modifiées.')"><i class="fas fa-paper-plane"></i> Soumettre</button>
                </div>
                <?php endif; ?>
            </form>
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