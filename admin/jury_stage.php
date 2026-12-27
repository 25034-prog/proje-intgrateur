<?php
session_start();
require_once '../config/database.php';
require_once '../config/jury_stage.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') { header('Location: ../login.php'); exit; }

$db = getDB();
sj_installer($db);
sj_expirer($db);
$message = $_GET['msg'] ?? '';
$error = '';
$fmt = fn($d) => date('d/m/Y H:i', strtotime($d));
function sj_retour(string $m) { header('Location: jury_stage.php?msg=' . urlencode($m)); exit; }

// Stagiaires non encore attribués à un jury stage en cours
function sj_stages_dispos(PDO $db): array {
    return $db->query("SELECT sa.id, sa.type_stage, u.nom, u.prenom, et.matricule, en.nom_entreprise
        FROM stages_admin sa JOIN etudiants et ON et.id = sa.etudiant_id JOIN utilisateurs u ON u.id = et.utilisateur_id
        LEFT JOIN entreprises en ON en.id = sa.entreprise_id
        WHERE sa.statut = 'valide' AND sa.type_stage IN ('S4','S6')
          AND sa.id NOT IN (SELECT jss.stage_admin_id FROM jury_stage_stages jss
                            WHERE EXISTS (SELECT 1 FROM jury_stage_membres m WHERE m.communaute_id = jss.communaute_id AND m.date_fin >= NOW()))
        ORDER BY u.nom, u.prenom")->fetchAll();
}
function sj_notifier(PDO $db, int $uid, string $titre, string $msg) {
    $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu, lien) VALUES (?, 'general', ?, ?, 0, 'notes_stage.php')")->execute([$uid, $titre, $msg]);
}

// ---------- Nommer un jury stage ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'nommer') {
    $type = in_array($_POST['type_stage'] ?? '', ['S4', 'S6'], true) ? $_POST['type_stage'] : '';
    $ids = array_values(array_unique(array_filter(array_map('intval', $_POST['enseignants'] ?? []))));
    $debut = sj_date($_POST['date_debut'] ?? ''); $fin = sj_date($_POST['date_fin'] ?? '');
    $sids = array_values(array_unique(array_filter(array_map('intval', $_POST['stages'] ?? []))));
    $valides = [];
    foreach (sj_stages_dispos($db) as $d) if ($d['type_stage'] === $type) $valides[(int)$d['id']] = true;
    $sids = array_values(array_filter($sids, fn($s) => isset($valides[$s])));
    if ($type === '') $error = "Choisissez d'abord le type de stage : S4 ou S6.";
    elseif (count($ids) < 2) $error = "Un jury stage compte au moins 2 enseignants : cochez-en au moins deux.";
    elseif (!$debut || !$fin) $error = "Renseignez la date de début et la date de fin.";
    elseif (strtotime($fin) <= strtotime($debut)) $error = "La date de fin doit être après la date de début.";
    elseif (strtotime($fin) <= time()) $error = "La date de fin est déjà passée.";
    elseif (!$sids) $error = "Cochez au moins un stagiaire " . $type . " à faire noter par ce jury.";
    else {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $q = $db->prepare("SELECT DISTINCT CONCAT(u.prenom, ' ', u.nom) FROM jury_stage_membres j JOIN enseignants e ON e.id = j.enseignant_id JOIN utilisateurs u ON u.id = e.utilisateur_id WHERE j.enseignant_id IN ($in) AND j.date_fin >= NOW()");
        $q->execute($ids); $deja = $q->fetchAll(PDO::FETCH_COLUMN);
        if ($deja) $error = "Déjà dans un jury stage en cours : " . implode(', ', $deja) . ". Retirez-les de leur jury actuel d'abord.";
    }
    if (!$error) {
        $comm = (int)$db->query("SELECT COALESCE(MAX(communaute_id), 0) + 1 FROM jury_stage_membres")->fetchColumn();
        $qe = $db->prepare("SELECT e.id, e.utilisateur_id AS uid FROM enseignants e WHERE e.id = ?");
        $nb = 0;
        foreach ($ids as $eid) {
            $qe->execute([$eid]); if (!($e = $qe->fetch())) continue;
            $db->prepare("INSERT INTO jury_stage_membres (communaute_id, type_stage, enseignant_id, date_debut, date_fin, nomme_par) VALUES (?, ?, ?, ?, ?, ?)")->execute([$comm, $type, $eid, $debut, $fin, $_SESSION['user_id']]);
            sj_notifier($db, (int)$e['uid'], 'Vous êtes nommé membre du jury stage ' . $type, "Jury stage $type du " . $fmt($debut) . " au " . $fmt($fin) . " : " . count($sids) . " stagiaire(s) à noter. Ouvrez « Note jury stage » dans votre menu.");
            $nb++;
        }
        foreach ($sids as $s) $db->prepare("INSERT IGNORE INTO jury_stage_stages (communaute_id, stage_admin_id) VALUES (?, ?)")->execute([$comm, $s]);
        sj_retour("✅ Jury stage $type créé : $nb enseignant(s) nommé(s), " . count($sids) . " stagiaire(s) à noter. Ils sont notifiés sur la plateforme.");
    }
}
// ---------- Modifier les stagiaires d'un jury ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'stages_jury') {
    $cid = (int)($_POST['communaute_id'] ?? 0);
    $q = $db->prepare("SELECT m.type_stage, e.utilisateur_id AS uid FROM jury_stage_membres m JOIN enseignants e ON e.id = m.enseignant_id WHERE m.communaute_id = ? AND m.date_fin >= NOW()");
    $q->execute([$cid]); $mem = $q->fetchAll();
    if ($mem) {
        $type = $mem[0]['type_stage'];
        $act = $db->prepare("SELECT stage_admin_id FROM jury_stage_stages WHERE communaute_id = ?"); $act->execute([$cid]);
        $autorises = array_map('intval', $act->fetchAll(PDO::FETCH_COLUMN));
        foreach (sj_stages_dispos($db) as $d) if ($d['type_stage'] === $type) $autorises[] = (int)$d['id'];
        $sids = array_values(array_intersect(array_unique(array_filter(array_map('intval', $_POST['stages'] ?? []))), $autorises));
        if (!$sids) $error = "Un jury doit garder au moins un stagiaire. Pour l'arrêter, utilisez « Dissoudre ».";
        else {
            $db->prepare("DELETE FROM jury_stage_stages WHERE communaute_id = ?")->execute([$cid]);
            foreach ($sids as $s) $db->prepare("INSERT IGNORE INTO jury_stage_stages (communaute_id, stage_admin_id) VALUES (?, ?)")->execute([$cid, $s]);
            foreach ($mem as $m) sj_notifier($db, (int)$m['uid'], 'Stagiaires à noter', "Votre jury stage $type a maintenant " . count($sids) . " stagiaire(s) à noter.");
            sj_retour("✅ " . count($sids) . " stagiaire(s) attribué(s) à tous les enseignants de ce jury.");
        }
    }
}
// ---------- Dates ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'dates') {
    $cid = (int)($_POST['communaute_id'] ?? 0);
    $debut = sj_date($_POST['date_debut'] ?? ''); $fin = sj_date($_POST['date_fin'] ?? '');
    if (!$debut || !$fin || strtotime($fin) <= strtotime($debut)) $error = "Dates invalides.";
    else {
        $db->prepare("UPDATE jury_stage_membres SET date_debut = ?, date_fin = ?, notif_fin = IF(? > NOW(), 0, notif_fin) WHERE communaute_id = ? AND date_fin >= NOW()")->execute([$debut, $fin, $fin, $cid]);
        sj_retour("✅ Dates mises à jour pour tous les enseignants de ce jury.");
    }
}
// ---------- Dissoudre / supprimer ----------
if (isset($_GET['dissoudre'])) {
    $q = $db->prepare("SELECT m.id, e.utilisateur_id AS uid FROM jury_stage_membres m JOIN enseignants e ON e.id = m.enseignant_id WHERE m.communaute_id = ? AND m.date_fin >= NOW()");
    $q->execute([(int)$_GET['dissoudre']]);
    foreach ($q->fetchAll() as $r) {
        $db->prepare("UPDATE jury_stage_membres SET date_fin = DATE_SUB(NOW(), INTERVAL 1 SECOND), notif_fin = 1 WHERE id = ?")->execute([$r['id']]);
        $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu) VALUES (?, 'general', 'Fin de votre rôle de jury stage', 'L\'administration a mis fin à votre jury stage. La rubrique « Note jury stage » n\'est plus accessible.', 0)")->execute([$r['uid']]);
    }
    sj_retour("Jury stage dissous : ses enseignants sont retirés.");
}
if (isset($_GET['supprimer_comm'])) {
    $cid = (int)$_GET['supprimer_comm'];
    $q = $db->prepare("SELECT COUNT(*) FROM jury_stage_membres WHERE communaute_id = ? AND date_fin >= NOW()"); $q->execute([$cid]);
    if (!(int)$q->fetchColumn()) {
        $db->prepare("DELETE FROM jury_stage_membres WHERE communaute_id = ?")->execute([$cid]);
        $db->prepare("DELETE FROM jury_stage_stages WHERE communaute_id = ?")->execute([$cid]);
        sj_retour("Jury supprimé de l'historique. Les notes déjà saisies sont conservées.");
    }
}

// ---------- Valeurs conservées après une erreur ----------
$garde = ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'nommer' && $error !== '');
$g_type = $garde ? (string)($_POST['type_stage'] ?? '') : '';
$g_ens = $garde ? array_map('intval', (array)($_POST['enseignants'] ?? [])) : [];
$g_st = $garde ? array_map('intval', (array)($_POST['stages'] ?? [])) : [];
$g_debut = $garde ? htmlspecialchars((string)($_POST['date_debut'] ?? '')) : '';
$g_fin = $garde ? htmlspecialchars((string)($_POST['date_fin'] ?? '')) : '';

// ---------- Données ----------
$dispos = sj_stages_dispos($db);
$enseignants = $db->query("SELECT e.id, e.specialite, u.nom, u.prenom FROM enseignants e JOIN utilisateurs u ON u.id = e.utilisateur_id ORDER BY u.nom, u.prenom")->fetchAll();
$occupes = array_map('intval', $db->query("SELECT DISTINCT enseignant_id FROM jury_stage_membres WHERE date_fin >= NOW()")->fetchAll(PDO::FETCH_COLUMN));
$communautes = [];
foreach ($db->query("SELECT m.*, u.nom, u.prenom FROM jury_stage_membres m JOIN enseignants e ON e.id = m.enseignant_id JOIN utilisateurs u ON u.id = e.utilisateur_id ORDER BY m.date_fin DESC, m.id")->fetchAll() as $m) {
    $communautes[(int)$m['communaute_id']]['membres'][] = $m;
}
$qst = $db->prepare("SELECT sa.id, sa.type_stage, u.nom, u.prenom, et.matricule, en.nom_entreprise,
        (SELECT COUNT(*) FROM notes_jury_stage n WHERE n.stage_admin_id = sa.id AND n.statut = 'soumis') AS nb_soumises
    FROM jury_stage_stages jss JOIN stages_admin sa ON sa.id = jss.stage_admin_id JOIN etudiants et ON et.id = sa.etudiant_id
    JOIN utilisateurs u ON u.id = et.utilisateur_id LEFT JOIN entreprises en ON en.id = sa.entreprise_id
    WHERE jss.communaute_id = ? ORDER BY u.nom, u.prenom");
foreach ($communautes as $k => &$cm) {
    $cm['type'] = $cm['membres'][0]['type_stage'];
    $cm['debut'] = min(array_map(fn($x) => $x['date_debut'], $cm['membres']));
    $cm['fin'] = max(array_map(fn($x) => $x['date_fin'], $cm['membres']));
    $cm['actif'] = strtotime($cm['fin']) >= time();
    $qst->execute([$k]); $cm['stages'] = $qst->fetchAll();
}
unset($cm);
uasort($communautes, fn($a, $b) => ($b['actif'] <=> $a['actif']) ?: strcmp($b['fin'], $a['fin']));
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Jury stage — Administration</title>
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
        [data-theme="dark"] { --bg: #0a0f1a; --surface: #111827; --border: #2db34a; --text: #2db34a; --text-sec: #39d353; --text-muted: #1a7a32; }
        *, *::before, *::after { margin:0; padding:0; box-sizing:border-box; }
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
        .page-title { font-size:24px; font-weight:700; color:var(--text); margin-bottom:22px; }
        .card { background:var(--surface); border:1px solid var(--border); border-radius:var(--radius); padding:20px; margin-bottom:18px; }
        .card-header { display:flex; justify-content:space-between; align-items:center; margin-bottom:16px; padding-bottom:12px; border-bottom:2px solid var(--border); }
        .card-title { font-size:18px; font-weight:700; color:var(--text); }
        .table-wrap { overflow-x:auto; }
        table { width:100%; border-collapse:collapse; font-size:14px; }
        thead th { background:var(--blue-main); color:white; padding:11px 14px; text-align:left; font-size:13px; font-weight:600; }
        td { padding:11px 14px; border-bottom:1px solid var(--border); vertical-align:middle; }
        tr:hover td { background:var(--blue-light); }
        .badge { display:inline-flex; align-items:center; padding:3px 10px; border-radius:20px; font-size:11px; font-weight:600; }
        .badge-success { background:#d1fae5; color:#065f46; }
        .badge-warning { background:#fef3c7; color:#92400e; }
        .badge-danger { background:#fee2e2; color:#991b1b; }
        .badge-info { background:#dbeafe; color:#1e40af; }
        .btn { display:inline-flex; align-items:center; gap:5px; padding:6px 14px; border-radius:var(--radius-sm); border:none; cursor:pointer; font-size:12px; font-weight:600; transition:all .2s; text-decoration:none; }
        .btn-green { background:var(--green-main); color:white; }
        .btn-green:hover { background:var(--green-dark); }
        .btn-primary { background:var(--blue-main); color:white; }
        .btn-primary:hover { background:var(--blue-dark); }
        .btn-danger { background:#ef4444; color:white; }
        .btn-danger:hover { background:#dc2626; }
        .btn-sm { padding:4px 10px; font-size:11px; }
        .alert { padding:12px 16px; border-radius:12px; margin-bottom:20px; font-size:13px; }
        .alert-success { background:#d1fae5; color:#065f46; border:1px solid #a7f3d0; }
        .alert-error { background:#fee2e2; color:#991b1b; border:1px solid #fecaca; }
        .tab-container { display:flex; gap:10px; margin-bottom:20px; border-bottom:2px solid var(--border); padding-bottom:10px; flex-wrap:wrap; }
        .tab-btn { padding:8px 20px; border:none; background:var(--bg); border-radius:var(--radius-sm); cursor:pointer; font-size:14px; font-weight:600; color:var(--text-muted); transition:all .2s; }
        .tab-btn:hover { background:var(--blue-light); color:var(--blue-main); }
        .tab-btn.active { background:var(--blue-main); color:white; }
        .tab-content { display:none; }
        .tab-content.active { display:block; }
        .filtre-semestre { display:flex; align-items:center; gap:10px; margin-bottom:15px; flex-wrap:wrap; }
        .filtre-semestre label { font-weight:600; color:var(--text-sec); font-size:14px; }
        .filtre-semestre select { padding:6px 12px; border:1.5px solid var(--border); border-radius:var(--radius-sm); background:var(--bg); color:var(--text); font-size:14px; }
        .projets-voix { font-size:13px; line-height:1.8; }
        .projets-voix .badge { font-size:11px; margin:2px; }
        .matricules-list { font-size:13px; color:var(--text-muted); font-family:monospace; }
        .modif-form { display:flex; flex-wrap:wrap; gap:8px; align-items:center; }
        .modif-form select { padding:6px 10px; border:1.5px solid var(--border); border-radius:var(--radius-sm); background:var(--bg); color:var(--text); font-size:13px; }
        .col-num { text-align:center; width:50px; font-weight:600; color:var(--text-muted); }
        @media (max-width:768px) { .sidebar { transform:translateX(-100%); } .sidebar.mobile-open { transform:translateX(0); } .main-content { margin-left:0; } .page-inner { padding:16px; } .modif-form { flex-direction:column; align-items:stretch; } }
            .jr-list { max-height:340px; overflow:auto; display:grid; grid-template-columns:repeat(auto-fill,minmax(260px,1fr)); gap:8px; border:1px solid var(--border); border-radius:10px; padding:12px; background:var(--bg); }
        .jr-item { display:flex; gap:10px; align-items:center; font-size:13px; cursor:pointer; padding:6px 8px; border-radius:8px; }
        .jr-item:hover { background:var(--blue-light); }
        .jr-row { display:flex; gap:14px; flex-wrap:wrap; align-items:flex-end; margin:14px 0; }
        .jr-row label { display:block; font-size:12px; font-weight:600; margin-bottom:4px; color:var(--text-sec); }
        .jr-row input[type=datetime-local], .jr-row input[type=text] { padding:8px 12px; border:1.5px solid var(--border); border-radius:var(--radius-sm); background:var(--bg); color:var(--text); font-family:inherit; }
        .badge-purple { background:#ede9fe; color:#5b21b6; }

        .rp-box { border:2px dashed var(--border); border-radius:var(--radius); padding:26px; text-align:center; background:var(--bg); }
        .rp-box i.big { font-size:38px; color:var(--blue-main); margin-bottom:10px; display:block; }
        .rp-file { margin-top:10px; font-size:14px; font-weight:600; color:var(--blue-main); min-height:20px; }
        .rp-actions { display:flex; gap:12px; justify-content:center; flex-wrap:wrap; margin-top:14px; }
        .rp-info { display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:14px; margin-bottom:6px; }
        .rp-info div small { display:block; font-size:11px; text-transform:uppercase; letter-spacing:.06em; color:var(--text-muted); font-weight:700; }
        .rp-info div b { font-size:15px; }
        .rp-members { list-style:none; display:flex; flex-wrap:wrap; gap:8px; margin-top:8px; }
        .rp-members li { background:var(--blue-light); border:1px solid var(--border); border-radius:20px; padding:4px 12px; font-size:13px; }
        .rp-members li.chef { background:#fef3c7; border-color:#fde68a; font-weight:700; }
        .rp-search { padding:8px 12px; border:1.5px solid var(--border); border-radius:var(--radius-sm); background:var(--bg); color:var(--text); min-width:240px; font-family:inherit; }
        .rp-bar { display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:16px; }
        .rp-fbtn { padding:7px 16px; border:none; border-radius:var(--radius-sm); background:var(--bg); color:var(--text-muted); font-weight:600; cursor:pointer; font-family:inherit; }
        .rp-fbtn.active { background:var(--blue-main); color:#fff; }
        .rp-group { background:var(--surface); border:1px solid var(--border); border-left:5px solid var(--green-main); border-radius:var(--radius); padding:18px 20px; margin-bottom:14px; box-shadow:var(--shadow); }
        .rp-group.sans { border-left-color:#f59e0b; }
        .rp-group h3 { font-size:17px; display:flex; flex-wrap:wrap; gap:8px; align-items:center; }
        .rp-rapport { margin-top:12px; padding:12px 14px; border-radius:var(--radius-sm); background:#ecfdf5; color:#065f46; display:flex; flex-wrap:wrap; gap:12px; align-items:center; justify-content:space-between; }
        .rp-rapport.vide { background:#fef3c7; color:#92400e; }
    
.av-bar { height:14px; background:var(--bg); border:1px solid var(--border); border-radius:999px; overflow:hidden; }
.av-fill { height:100%; border-radius:999px; background:linear-gradient(90deg,#1a3a8f,#2db34a); transition:width .6s ease; }
.av-head { display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:10px; }
.av-pct { font-size:26px; font-weight:800; color:var(--text); }
.av-meta { font-size:12px; color:var(--text-muted); margin-top:6px; }
.av-form { margin-top:14px; padding-top:14px; border-top:1px dashed var(--border); display:grid; gap:10px; }
.av-form label { font-size:13px; font-weight:600; color:var(--text); }
.av-form select, .av-form textarea, .av-form input[type=number] { width:100%; padding:9px 12px; border:1.5px solid var(--border); border-radius:10px; background:var(--bg); color:var(--text); font-family:inherit; font-size:14px; }
.av-form input[type=range] { width:100%; accent-color:#2db34a; }
.av-row { display:flex; gap:12px; align-items:center; flex-wrap:wrap; }
.av-hist { margin-top:10px; font-size:13px; }
.av-hist summary { cursor:pointer; font-weight:600; color:var(--text); }
.av-hist li { margin:6px 0 0 18px; color:var(--text); }
.av-aide { background:var(--blue-light,#eef2fb); border:1px solid var(--border); border-radius:12px; padding:12px 16px; font-size:13px; margin-bottom:18px; color:var(--text); }
.av-aide ul { margin:6px 0 0 18px; }
.av-low { background:linear-gradient(90deg,#ef4444,#f59e0b); } .av-mid { background:linear-gradient(90deg,#f59e0b,#2db34a); }

.cv-card { border:1.5px solid var(--border); border-left:5px solid #1a3a8f; border-radius:12px; padding:16px 18px; margin-top:14px; background:var(--surface); color:var(--text); }
.cv-head { display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:6px; }
.cv-steps { display:flex; gap:6px; margin:12px 0; flex-wrap:wrap; }
.cv-step { flex:1; min-width:90px; text-align:center; padding:7px 4px; border-radius:8px; font-size:12px; font-weight:700; background:var(--bg); border:1px solid var(--border); color:var(--text-muted); }
.cv-step.ok { background:#d1fae5; color:#065f46; border-color:#a7f3d0; } .cv-step.now { background:#1a3a8f; color:#fff; border-color:#1a3a8f; }
.cv-actions { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-top:10px; }
.cv-actions form { display:inline-flex; gap:6px; align-items:center; flex-wrap:wrap; }
.cv-actions input[type=file] { font-size:12px; max-width:230px; }
.cv-meta { font-size:12px; color:var(--text-muted); }
.cv-gen summary { cursor:pointer; font-weight:700; color:var(--text); padding:6px 0; }
.cv-form { display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:10px; margin-top:10px; }
.cv-form label { font-size:12px; font-weight:600; color:var(--text); display:flex; flex-direction:column; gap:4px; }
.cv-form input, .cv-form select { padding:8px 10px; border:1.5px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); font-family:inherit; }
.cv-sig { display:grid; grid-template-columns:repeat(auto-fit,minmax(260px,1fr)); gap:14px; margin-top:12px; }
.cv-sig .bx { border:1.5px dashed var(--border); border-radius:12px; padding:12px; background:var(--bg); }
.cv-sig .bx h4 { font-size:14px; margin-bottom:8px; color:var(--text); }
.cv-sig .bx img { max-height:90px; max-width:100%; background:#fff; border:1px solid var(--border); border-radius:8px; padding:6px; display:block; margin-bottom:8px; }
.cv-sig .bx form { display:flex; gap:6px; flex-wrap:wrap; align-items:center; margin-top:6px; }
.cv-sig input[type=file] { font-size:12px; max-width:220px; }
.cv-esign { display:inline-flex; align-items:center; gap:5px; background:#d1fae5; color:#065f46; border:1px solid #a7f3d0; border-radius:999px; padding:2px 10px; font-size:11px; font-weight:700; margin-top:6px; }
.cv-actions input[type=text] { padding:5px 9px; border:1.5px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); font-size:12px; font-family:inherit; min-width:180px; }
.cv-retard { background:#fee2e2; color:#991b1b; border:1px solid #fecaca; border-radius:999px; padding:2px 10px; font-size:12px; font-weight:700; }
.badge-purple { background:#ede9fe; color:#5b21b6; }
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
    <?php require_once __DIR__ . '/../config/admin_menu.php'; admin_menu('jury_stage.php', []); ?>
</div>

<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Jury stage</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
<style>
.cv-card { border:1.5px solid var(--border); border-left:5px solid #1a3a8f; border-radius:12px; padding:16px 18px; margin-top:14px; background:var(--surface); color:var(--text); }
.cv-head { display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:6px; }
.cv-steps { display:flex; gap:6px; margin:12px 0; flex-wrap:wrap; }
.cv-step { flex:1; min-width:90px; text-align:center; padding:7px 4px; border-radius:8px; font-size:12px; font-weight:700; background:var(--bg); border:1px solid var(--border); color:var(--text-muted); }
.cv-step.ok { background:#d1fae5; color:#065f46; border-color:#a7f3d0; } .cv-step.now { background:#1a3a8f; color:#fff; border-color:#1a3a8f; }
.cv-actions { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-top:10px; }
.cv-actions form { display:inline-flex; gap:6px; align-items:center; flex-wrap:wrap; }
.cv-actions input[type=file] { font-size:12px; max-width:230px; }
.cv-actions input[type=text] { padding:5px 9px; border:1.5px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); font-size:12px; font-family:inherit; min-width:180px; }
.cv-meta { font-size:12px; color:var(--text-muted); }
.cv-sg { display:flex; gap:8px; flex-wrap:wrap; margin-top:8px; }
.cv-chip { display:inline-flex; align-items:center; gap:5px; border-radius:999px; padding:3px 11px; font-size:11px; font-weight:700; }
.cv-chip.ok { background:#d1fae5; color:#065f46; border:1px solid #a7f3d0; } .cv-chip.wait { background:#fef3c7; color:#92400e; border:1px solid #fde68a; }
.cv-gen summary { cursor:pointer; font-weight:700; color:var(--text); padding:6px 0; }
.cv-form { display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:10px; margin-top:10px; }
.cv-form label { font-size:12px; font-weight:600; color:var(--text); display:flex; flex-direction:column; gap:4px; }
.cv-form input, .cv-form textarea { padding:8px 10px; border:1.5px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); font-family:inherit; }
.cv-sign { background:var(--blue-light); border:1.5px solid var(--border); border-radius:12px; padding:14px 16px; margin-top:12px; width:100%; }
.cv-sign h4 { font-size:14px; margin-bottom:8px; color:var(--text); }
.cv-sign label.chk { display:flex; gap:8px; align-items:flex-start; font-size:13px; color:var(--text); margin-bottom:8px; }
.cv-sign input[type=text] { padding:8px 12px; border:1.5px solid var(--border); border-radius:8px; background:var(--surface); color:var(--text); font-family:inherit; min-width:240px; }
.cv-aide { background:var(--blue-light); border:1px solid var(--border); border-radius:12px; padding:12px 16px; font-size:13px; margin-bottom:6px; color:var(--text); }
.badge-purple { background:#ede9fe; color:#5b21b6; }
</style>
<style>
.js-type { display:flex; gap:12px; flex-wrap:wrap; margin:10px 0; }
.js-type label { display:flex; gap:8px; align-items:center; padding:10px 18px; border:2px solid var(--border); border-radius:12px; cursor:pointer; font-weight:700; color:var(--text); background:var(--bg); }
.js-type input { accent-color:#1a3a8f; } .js-type label:has(input:checked) { border-color:#1a3a8f; background:var(--blue-light); }
.jr-box > summary { cursor:pointer; font-weight:700; color:var(--text); padding:8px 0; }
.jr-list { max-height:340px; overflow:auto; display:grid; grid-template-columns:repeat(auto-fill,minmax(270px,1fr)); gap:8px; border:1px solid var(--border); border-radius:10px; padding:12px; background:var(--bg); }
.jr-item { display:flex; gap:10px; align-items:center; font-size:13px; cursor:pointer; padding:6px 8px; border-radius:8px; color:var(--text); }
.jr-item:hover { background:var(--blue-light); } .jr-item.off { opacity:.5; cursor:not-allowed; }
.jr-row { display:flex; gap:14px; flex-wrap:wrap; align-items:flex-end; margin:14px 0; }
.jr-row label { display:block; font-size:12px; font-weight:600; margin-bottom:4px; color:var(--text); }
.jr-row input[type=datetime-local] { padding:8px 12px; border:1.5px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); font-family:inherit; }
.js-rand { display:inline-flex; gap:6px; align-items:center; margin:10px 0; flex-wrap:wrap; }
.js-rand button.pm { width:32px; height:32px; border:1.5px solid var(--border); background:var(--surface); border-radius:8px; font-size:18px; cursor:pointer; color:var(--text); }
.js-rand input { width:60px; text-align:center; padding:6px; border:1.5px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); }
.js-chip { display:inline-flex; background:var(--blue-light); border:1px solid var(--border); border-radius:20px; padding:3px 11px; font-size:12px; margin:2px; color:var(--text); }
.js-tag { display:inline-block; padding:2px 10px; border-radius:999px; font-size:11px; font-weight:800; background:#ede9fe; color:#5b21b6; }
.js-note input[type=number] { width:90px; padding:7px; border:1.5px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); font-family:inherit; }
.js-note textarea { width:100%; padding:7px; border:1.5px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); font-family:inherit; font-size:13px; }
.js-ligne { border:1.5px solid var(--border); border-left:5px solid #7c3aed; border-radius:12px; padding:14px 16px; margin-top:12px; background:var(--surface); color:var(--text); }
.js-grid { display:grid; grid-template-columns:110px 1fr; gap:10px; align-items:start; margin-top:8px; }
.js-banner { border-left:6px solid #7c3aed; padding:14px 18px; }
@media (max-width:600px){ .js-grid { grid-template-columns:1fr; } }
</style>

        <div class="page-title">Jury stage</div>
        <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <div class="cv-aide"><strong>Jury stage ≠ jury projet.</strong> Ce jury note les <strong>stagiaires</strong> (stage S4 ou S6) ; ses notes vont dans les <strong>notes de stage</strong>. Les accès sont éphémères : retirés automatiquement à la date de fin. Le jury de projet se gère dans <a href="jury.php">Jury projet</a>.</div>

        <div class="card">
            <div class="card-header"><span class="card-title"><i class="fas fa-user-tie"></i> Nommer un jury stage</span></div>
            <form method="POST" id="formNommer">
                <input type="hidden" name="action" value="nommer">
                <strong>1. Pour quel type de stage ?</strong>
                <div class="js-type">
                    <label><input type="radio" name="type_stage" value="S4" required <?= $g_type === 'S4' ? 'checked' : '' ?>> Stage S4</label>
                    <label><input type="radio" name="type_stage" value="S6" required <?= $g_type === 'S6' ? 'checked' : '' ?>> Stage S6 (fin de licence)</label>
                </div>
                <p class="cv-meta">La période de soutenance n'est pas la même pour S4 et S6 : le jury est propre à un type de stage.</p>

                <details class="jr-box" style="margin-top:12px;" <?= $garde ? 'open' : '' ?>><summary>2. Enseignants du jury (au moins 2) <span class="cv-meta" id="cptEns">— 0 coché</span></summary>
                    <div class="jr-list">
                        <?php foreach ($enseignants as $e): $occ = in_array((int)$e['id'], $occupes, true); ?>
                        <label class="jr-item <?= $occ ? 'off' : '' ?>"><input type="checkbox" name="enseignants[]" value="<?= (int)$e['id'] ?>" <?= $occ ? 'disabled' : '' ?> <?= (!$occ && in_array((int)$e['id'], $g_ens, true)) ? 'checked' : '' ?>>
                            <span><?= htmlspecialchars($e['prenom'] . ' ' . $e['nom']) ?><?= $occ ? ' <em>(déjà dans un jury stage)</em>' : '' ?></span></label>
                        <?php endforeach; ?>
                    </div>
                </details>

                <div class="jr-row">
                    <div><label>Début du mandat</label><input type="datetime-local" name="date_debut" required value="<?= $g_debut ?>"></div>
                    <div><label>Fin du mandat</label><input type="datetime-local" name="date_fin" required value="<?= $g_fin ?>"></div>
                </div>

                <details class="jr-box" <?= $garde ? 'open' : '' ?>><summary>3. Stagiaires à noter <span class="cv-meta" id="cptSt">— choisissez d'abord le type</span></summary>
                    <div class="js-rand">
                        <button type="button" class="pm" id="moins">−</button><input type="number" id="nbAlea" value="3" min="1">
                        <button type="button" class="pm" id="plus">+</button>
                        <button type="button" class="btn btn-primary btn-sm" id="aleatoire"><i class="fas fa-dice"></i> Aléatoire</button>
                        <button type="button" class="btn btn-sm" id="toutCocher" style="background:var(--bg);border:1px solid var(--border);color:var(--text);">Tout cocher</button>
                        <button type="button" class="btn btn-sm" id="toutDecocher" style="background:var(--bg);border:1px solid var(--border);color:var(--text);">Tout décocher</button>
                    </div>
                    <?php foreach (['S4', 'S6'] as $__t): ?>
                    <div class="jr-list" id="lst<?= $__t ?>" style="display:none;">
                        <?php $__n = 0; foreach ($dispos as $d): if ($d['type_stage'] !== $__t) continue; $__n++; ?>
                        <label class="jr-item"><input type="checkbox" name="stages[]" value="<?= (int)$d['id'] ?>" disabled <?= in_array((int)$d['id'], $g_st, true) ? 'checked' : '' ?>>
                            <span><?= htmlspecialchars($d['prenom'] . ' ' . $d['nom']) ?> <span class="cv-meta">(<?= htmlspecialchars((string)$d['matricule']) ?>) · <?= htmlspecialchars((string)($d['nom_entreprise'] ?? '—')) ?></span></span></label>
                        <?php endforeach; if (!$__n): ?><p class="cv-meta">Aucun stagiaire <?= $__t ?> validé disponible (déjà attribués à un jury, ou aucun stage validé).</p><?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </details>
                <div style="margin-top:16px;"><button type="submit" class="btn btn-green"><i class="fas fa-gavel"></i> Nommer le jury stage</button></div>
            </form>
        </div>

        <div class="card">
            <div class="card-header"><span class="card-title"><i class="fas fa-users"></i> Jurys stage</span><span class="badge badge-info"><?= count($communautes) ?></span></div>
            <?php if (empty($communautes)): ?><p style="color:var(--text-muted);">Aucun jury stage pour le moment.</p><?php endif; ?>
            <?php $__no = 0; foreach ($communautes as $cid => $cm): $__no++; ?>
            <div class="cv-card" style="border-left-color:<?= $cm['actif'] ? '#7c3aed' : '#9ca3af' ?>;">
                <div class="cv-head">
                    <div><strong>Jury stage n°<?= (int)$cid ?></strong> <span class="js-tag">Stage <?= htmlspecialchars($cm['type']) ?></span><br>
                        <span class="cv-meta">Du <?= $fmt($cm['debut']) ?> au <?= $fmt($cm['fin']) ?> · <?= count($cm['stages']) ?> stagiaire(s)</span></div>
                    <span class="badge <?= $cm['actif'] ? 'badge-success' : 'badge-secondary' ?>"><?= $cm['actif'] ? 'En cours' : 'Terminé' ?></span>
                </div>
                <div><?php foreach ($cm['membres'] as $m): ?><span class="js-chip"><?= htmlspecialchars($m['prenom'] . ' ' . $m['nom']) ?></span><?php endforeach; ?></div>
                <details class="jr-box" style="margin-top:8px;"><summary>Stagiaires de ce jury (<?= count($cm['stages']) ?>)</summary>
                    <?php foreach ($cm['stages'] as $s): ?>
                        <div class="cv-meta" style="padding:3px 0;">• <?= htmlspecialchars($s['prenom'] . ' ' . $s['nom']) ?> (<?= htmlspecialchars((string)$s['matricule']) ?>) — <?= htmlspecialchars((string)($s['nom_entreprise'] ?? '—')) ?> · notes soumises : <strong><?= (int)$s['nb_soumises'] ?>/<?= count($cm['membres']) ?></strong></div>
                    <?php endforeach; ?>
                    <?php if ($cm['actif']): ?>
                    <form method="POST" style="margin-top:10px;"><input type="hidden" name="action" value="stages_jury"><input type="hidden" name="communaute_id" value="<?= (int)$cid ?>">
                        <div class="cv-meta" style="margin-bottom:6px;">Modifier la liste (stagiaires <?= htmlspecialchars($cm['type']) ?> de ce jury + ceux encore disponibles) :</div>
                        <div class="jr-list">
                            <?php $__ass = array_map(fn($x) => (int)$x['id'], $cm['stages']);
                            foreach ($dispos as $d): if ($d['type_stage'] !== $cm['type']) continue; $__ass[] = (int)$d['id']; endforeach;
                            $__nom = [];
                            foreach ($cm['stages'] as $s) $__nom[(int)$s['id']] = $s; foreach ($dispos as $d) $__nom[(int)$d['id']] = $d;
                            foreach (array_unique($__ass) as $sid): $s = $__nom[$sid]; $in = in_array($sid, array_map(fn($x) => (int)$x['id'], $cm['stages']), true); ?>
                            <label class="jr-item"><input type="checkbox" name="stages[]" value="<?= $sid ?>" <?= $in ? 'checked' : '' ?>> <span><?= htmlspecialchars($s['prenom'] . ' ' . $s['nom']) ?> <span class="cv-meta">(<?= htmlspecialchars((string)$s['matricule']) ?>)</span></span></label>
                            <?php endforeach; ?>
                        </div>
                        <div style="margin-top:8px;"><button class="btn btn-green btn-sm" type="submit"><i class="fas fa-save"></i> Enregistrer la liste</button></div>
                    </form>
                    <?php endif; ?>
                </details>
                <div class="cv-actions">
                    <?php if ($cm['actif']): ?>
                    <form method="POST"><input type="hidden" name="action" value="dates"><input type="hidden" name="communaute_id" value="<?= (int)$cid ?>">
                        <input type="datetime-local" name="date_debut" required value="<?= date('Y-m-d\TH:i', strtotime($cm['debut'])) ?>" style="padding:5px;border:1.5px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);">
                        <input type="datetime-local" name="date_fin" required value="<?= date('Y-m-d\TH:i', strtotime($cm['fin'])) ?>" style="padding:5px;border:1.5px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);">
                        <button class="btn btn-primary btn-sm" type="submit"><i class="fas fa-calendar-check"></i> Changer les dates</button></form>
                    <a class="btn btn-danger btn-sm" style="margin-left:auto;" href="?dissoudre=<?= (int)$cid ?>" onclick="return confirm('Dissoudre ce jury stage ? Ses enseignants perdent l\'accès immédiatement.')"><i class="fas fa-user-slash"></i> Dissoudre</a>
                    <?php else: ?>
                    <a class="btn btn-danger btn-sm" style="margin-left:auto;" href="?supprimer_comm=<?= (int)$cid ?>" onclick="return confirm('Supprimer ce jury de l\'historique ?')"><i class="fas fa-trash"></i> Supprimer</a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<script>
(function(){
  var f = document.getElementById('formNommer'); if (!f) return;
  function listeActive(){ var r = f.querySelector('input[name=type_stage]:checked'); return r ? document.getElementById('lst' + r.value) : null; }
  function majStages(){
    ['S4','S6'].forEach(function(t){ var l = document.getElementById('lst'+t); var on = (l === listeActive());
      l.style.display = on ? '' : 'none'; l.querySelectorAll('input[type=checkbox]').forEach(function(c){ c.disabled = !on; if (!on) c.checked = false; }); });
    compte();
  }
  function compte(){
    var l = listeActive(), s = document.getElementById('cptSt');
    s.textContent = l ? '— ' + l.querySelectorAll('input:checked').length + ' coché(s) sur ' + l.querySelectorAll('input').length : "— choisissez d'abord le type";
    document.getElementById('cptEns').textContent = '— ' + f.querySelectorAll('input[name="enseignants[]"]:checked').length + ' coché(s)';
  }
  f.querySelectorAll('input[name=type_stage]').forEach(function(r){ r.addEventListener('change', majStages); });
  f.addEventListener('change', compte);
  var nb = document.getElementById('nbAlea');
  document.getElementById('moins').onclick = function(){ nb.value = Math.max(1, (parseInt(nb.value)||1) - 1); };
  document.getElementById('plus').onclick = function(){ nb.value = (parseInt(nb.value)||0) + 1; };
  document.getElementById('aleatoire').onclick = function(){
    var l = listeActive(); if (!l) { alert("Choisissez d'abord le type de stage (S4 ou S6)."); return; }
    var cs = Array.prototype.slice.call(l.querySelectorAll('input[type=checkbox]')); cs.forEach(function(c){ c.checked = false; });
    for (var i = cs.length - 1; i > 0; i--) { var j = Math.floor(Math.random() * (i + 1)); var t = cs[i]; cs[i] = cs[j]; cs[j] = t; }
    cs.slice(0, Math.max(1, parseInt(nb.value) || 1)).forEach(function(c){ c.checked = true; }); compte();
  };
  document.getElementById('toutCocher').onclick = function(){ var l = listeActive(); if (l) { l.querySelectorAll('input').forEach(function(c){ c.checked = true; }); compte(); } };
  document.getElementById('toutDecocher').onclick = function(){ var l = listeActive(); if (l) { l.querySelectorAll('input').forEach(function(c){ c.checked = false; }); compte(); } };
  majStages();
})();
</script>
<script>
document.getElementById('toggleBtn').addEventListener('click', function() {
    document.getElementById('sidebar').classList.toggle('collapsed');
    document.getElementById('mainContent').classList.toggle('expanded');
});
const themeBtn = document.getElementById('themeBtn');
if (localStorage.getItem('supnum_theme') === 'dark') { document.documentElement.setAttribute('data-theme', 'dark'); themeBtn.innerHTML = '<i class="fas fa-sun"></i>'; }
themeBtn.addEventListener('click', function() {
    const dark = document.documentElement.getAttribute('data-theme') === 'dark';
    if (dark) { document.documentElement.removeAttribute('data-theme'); localStorage.setItem('supnum_theme', 'light'); themeBtn.innerHTML = '<i class="fas fa-moon"></i>'; }
    else { document.documentElement.setAttribute('data-theme', 'dark'); localStorage.setItem('supnum_theme', 'dark'); themeBtn.innerHTML = '<i class="fas fa-sun"></i>'; }
});
</script>
<script src="../assets/responsive.js"></script>
</body>
</html>
