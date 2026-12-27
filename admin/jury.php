<?php
session_start();
require_once '../config/database.php';
require_once '../config/jury.php';
require_once '../config/soutenance.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
$message = '';
$error = '';
jury_expirer($db);
sout_installer($db);
require_once __DIR__ . '/../config/planning.php';
planning_installer($db);

function jr_date(string $v): ?string {
    $v = str_replace('T', ' ', trim($v));
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $v)) return null;
    return strlen($v) === 16 ? $v . ':00' : $v;
}
$fmt = fn($d) => date('d/m/Y H:i', strtotime($d));

// ---------- Nommer des enseignants ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'nommer') {
    $ids = array_values(array_unique(array_filter(array_map('intval', $_POST['enseignants'] ?? []))));
    $debut = jr_date($_POST['date_debut'] ?? '');
    $fin = jr_date($_POST['date_fin'] ?? '');
    $salle = mb_substr(trim($_POST['salle'] ?? ''), 0, 60);
    if (count($ids) < 2) {
        $error = "Une communauté de jury compte au moins 2 enseignants : cochez-en au moins deux.";
    } elseif ($salle === '') {
        $error = "Renseignez le numéro de salle.";
    } elseif (!$debut || !$fin) {
        $error = "Renseignez la date de début et la date de fin.";
    } elseif (strtotime($fin) <= strtotime($debut)) {
        $error = "La date de fin doit être après la date de début.";
    } elseif (strtotime($fin) <= time()) {
        $error = "La date de fin est déjà passée.";
    } else {
        $in_e = implode(',', array_fill(0, count($ids), '?'));
        $dej = $db->prepare("SELECT DISTINCT CONCAT(u.prenom, ' ', u.nom) FROM jury_membres j JOIN enseignants e ON e.id = j.enseignant_id JOIN utilisateurs u ON u.id = e.utilisateur_id WHERE j.enseignant_id IN ($in_e) AND j.date_fin >= NOW()");
        $dej->execute($ids);
        $deja = $dej->fetchAll(PDO::FETCH_COLUMN);
    }
    if (!$error && !empty($deja)) {
        $error = "Déjà dans un jury en cours : " . implode(', ', $deja) . ". Retirez-les de leur jury actuel avant de les placer dans une nouvelle communauté.";
    }
    if (!$error) {
        $comm_id = (int)$db->query("SELECT COALESCE(MAX(communaute_id), 0) + 1 FROM jury_membres")->fetchColumn();
        $nb = 0; $mails_ok = 0; $mails_ko = 0; $smtp_ko = false; $derniere_erreur = '';
        $q_ens = $db->prepare("SELECT e.id, u.id AS uid, u.email, u.nom, u.prenom FROM enseignants e JOIN utilisateurs u ON u.id = e.utilisateur_id WHERE e.id = ?");
        foreach ($ids as $eid) {
            $q_ens->execute([$eid]);
            if (!($e = $q_ens->fetch())) continue;
            $db->prepare("INSERT INTO jury_membres (enseignant_id, date_debut, date_fin, nomme_par, communaute_id, salle) VALUES (?, ?, ?, ?, ?, ?)")->execute([$eid, $debut, $fin, $_SESSION['user_id'], $comm_id, $salle]);
            $nb++;
            $texte = 'Vous êtes nommé membre du jury du ' . $fmt($debut) . ' au ' . $fmt($fin) . '. La rubrique « Note du jury » est désormais disponible dans votre menu.'
                   . ' Salle : ' . $salle . '. Les groupes que vous soutiendrez sont attribués automatiquement selon l\'emploi du temps.';
            $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu, lien) VALUES (?, 'general', ?, ?, 0, 'notes.php')")
               ->execute([$e['uid'], 'Vous êtes nommé membre du jury', $texte]);
            if (!$smtp_ko) {
                $corps = "<html><head><meta charset='UTF-8'></head><body style='font-family:Arial,sans-serif;'>
                    <h2>Vous avez été nommé membre du jury</h2>
                    <p>Bonjour " . htmlspecialchars($e['prenom'] . ' ' . $e['nom']) . ",</p>
                    <p>L'administration vous a nommé <strong>membre du jury</strong> sur la plateforme SupNum,
                    du <strong>" . $fmt($debut) . "</strong> au <strong>" . $fmt($fin) . "</strong>.</p>
                    <p>Connectez-vous à votre espace enseignant : la rubrique <strong>Note du jury</strong> est maintenant disponible.
                    À la fin de cette période, cet accès sera retiré automatiquement.</p>
                    <p>Cordialement,<br>L'équipe SupNum</p></body></html>";
                if (jury_envoyer_email($e['email'], 'Vous êtes nommé membre du jury — SupNum', $corps)) { $mails_ok++; }
                else { $mails_ko++; $smtp_ko = true; $derniere_erreur = jury_derniere_erreur(); }   // serveur mail injoignable : on n'insiste pas
            } else { $mails_ko++; }
        }
        $message = "✅ Communauté de jury créée : $nb enseignant(s) nommé(s)" . ' (salle ' . $salle . ')' . ". Notification envoyée sur la plateforme"
                 . ($mails_ok ? " et $mails_ok email(s) envoyé(s)" : '')
                 . ($mails_ko ? " ($mails_ko email(s) NON envoyé(s)" . ($derniere_erreur ? " — cause : $derniere_erreur" : '') . ')' : '') . '.';
    }
}

// ---------- Ajouter un enseignant à une communauté ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ajouter_membre') {
    $cid = (int)($_POST['communaute_id'] ?? 0);
    $eid = (int)($_POST['enseignant_id'] ?? 0);
    $ref = $db->prepare("SELECT enseignant_id, date_debut, date_fin, salle FROM jury_membres WHERE communaute_id = ? AND date_fin >= NOW() ORDER BY id LIMIT 1");
    $ref->execute([$cid]);
    $r = $ref->fetch();
    $dej = $db->prepare("SELECT 1 FROM jury_membres WHERE enseignant_id = ? AND date_fin >= NOW()");
    $dej->execute([$eid]);
    $ue = $db->prepare("SELECT utilisateur_id FROM enseignants WHERE id = ?");
    $ue->execute([$eid]);
    $uid_new = $ue->fetchColumn();
    if (!$r || !$uid_new) { $error = "Jury ou enseignant introuvable."; }
    elseif ($dej->fetchColumn()) { $error = "Cet enseignant est déjà dans un jury en cours."; }
    else {
        $db->prepare("INSERT INTO jury_membres (enseignant_id, date_debut, date_fin, nomme_par, communaute_id, salle) VALUES (?, ?, ?, ?, ?, ?)")->execute([$eid, $r['date_debut'], $r['date_fin'], $_SESSION['user_id'], $cid, $r['salle']]);
        $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu, lien) VALUES (?, 'general', ?, ?, 0, 'notes.php')")
           ->execute([$uid_new, 'Vous êtes nommé membre du jury', 'Vous rejoignez un jury du ' . $fmt($r['date_debut']) . ' au ' . $fmt($r['date_fin']) . '. La rubrique « Note du jury » est disponible dans votre menu.']);
        $message = "✅ Enseignant ajouté à ce jury (mêmes dates, mêmes groupes).";
    }
}
// ---------- Dissoudre un jury ----------
if (isset($_GET['dissoudre'])) {
    $cid = (int)$_GET['dissoudre'];
    $q = $db->prepare("SELECT j.id, e.utilisateur_id FROM jury_membres j JOIN enseignants e ON e.id = j.enseignant_id WHERE j.communaute_id = ? AND j.date_fin >= NOW()");
    $q->execute([$cid]);
    foreach ($q->fetchAll() as $r) {
        $db->prepare("UPDATE jury_membres SET date_fin = NOW(), notif_fin = 1 WHERE id = ?")->execute([$r['id']]);
        $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu) VALUES (?, 'general', 'Fin de votre rôle de jury', 'L\'administration a mis fin à votre jury. La rubrique « Note du jury » n\'est plus accessible.', 0)")->execute([$r['utilisateur_id']]);
    }
    $message = "Jury dissous : tous ses enseignants sont retirés.";
}
if (isset($_GET['supprimer_comm'])) {
    $db->prepare("DELETE FROM jury_membres WHERE communaute_id = ? AND date_fin < NOW()")->execute([(int)$_GET['supprimer_comm']]);
    $message = "Jury supprimé de l'historique.";
}
// ---------- Rétablir un étudiant retiré de la soutenance ----------
if (isset($_GET['retablir_exclusion'])) {
    $db->prepare("DELETE FROM soutenance_exclusions WHERE id = ?")->execute([(int)$_GET['retablir_exclusion']]);
    $message = "Étudiant rétabli dans la soutenance.";
}

// ---------- Modifier les dates ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'dates') {
    $cid = (int)($_POST['communaute_id'] ?? 0);
    $debut = jr_date($_POST['date_debut'] ?? '');
    $fin = jr_date($_POST['date_fin'] ?? '');
    $salle = mb_substr(trim($_POST['salle'] ?? ''), 0, 60);
    if (!$debut || !$fin || strtotime($fin) <= strtotime($debut)) {
        $error = "Dates invalides.";
    } elseif ($salle === '') {
        $error = "Renseignez le numéro de salle.";
    } else {
        $db->prepare("UPDATE jury_membres SET date_debut = ?, date_fin = ?, salle = ?, notif_fin = IF(? > NOW(), 0, notif_fin) WHERE communaute_id = ? AND date_fin >= NOW()")->execute([$debut, $fin, $salle, $fin, $cid]);
        $message = "Dates et salle mises à jour pour tous les enseignants de ce jury : les groupes sont replacés automatiquement dans l'emploi du temps.";
    }
}

// ---------- Retirer maintenant ----------
if (isset($_GET['retirer'])) {
    $id = (int)$_GET['retirer'];
    $st = $db->prepare("SELECT j.id, e.utilisateur_id FROM jury_membres j JOIN enseignants e ON e.id = j.enseignant_id WHERE j.id = ? AND j.date_fin >= NOW()");
    $st->execute([$id]);
    if ($r = $st->fetch()) {
        $db->prepare("UPDATE jury_membres SET date_fin = NOW(), notif_fin = 1 WHERE id = ?")->execute([$id]);
        $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu) VALUES (?, 'general', 'Fin de votre rôle de jury', 'L\'administration a mis fin à votre rôle de jury. La rubrique « Note du jury » n\'est plus accessible.', 0)")->execute([$r['utilisateur_id']]);
        $message = "Enseignant retiré du jury.";
    }
}
if (isset($_GET['supprimer'])) {
    $db->prepare("DELETE FROM jury_membres WHERE id = ? AND date_fin < NOW()")->execute([(int)$_GET['supprimer']]);
    $message = "Ligne supprimée de l'historique.";
}

// ---------- Données ----------
$jury = $enseignants = [];
try {
    $jury = $db->query("SELECT j.*, u.nom, u.prenom, u.email FROM jury_membres j JOIN enseignants e ON e.id = j.enseignant_id JOIN utilisateurs u ON u.id = e.utilisateur_id ORDER BY j.date_fin DESC")->fetchAll();
} catch (Exception $ex) {
    $error = $error ?: "Table du jury absente : importez migration_jury.sql dans phpMyAdmin.";
}
$enseignants = $db->query("SELECT e.id, e.specialite, u.nom, u.prenom, u.email FROM enseignants e JOIN utilisateurs u ON u.id = e.utilisateur_id ORDER BY u.nom, u.prenom")->fetchAll();
$communautes = [];
foreach ($jury as $m) {
    $k = (int)($m['communaute_id'] ?: $m['id']);
    $communautes[$k]['membres'][] = $m;
}
$__lignes = planning_calculer($db);
$__jur = planning_jurys($db);
$__plan = [];
foreach ($__lignes as $__l) if ($__l['communaute_id']) $__plan[$__l['communaute_id']][] = $__l['nom'];
foreach ($communautes as $k => &$cm) {
    $cm['debut'] = min(array_map(fn($x) => $x['date_debut'], $cm['membres']));
    $cm['fin'] = max(array_map(fn($x) => $x['date_fin'], $cm['membres']));
    $cm['salle'] = (string)($cm['membres'][0]['salle'] ?? '');
    $cm['nb_creneaux'] = isset($__jur[$k]) ? count($__jur[$k]['creneaux']) : 0;
    $cm['planifies'] = $__plan[$k] ?? [];
    $cm['actifs'] = array_values(array_filter($cm['membres'], fn($x) => strtotime($x['date_fin']) >= time()));
    $cm['termine'] = count($cm['actifs']) === 0;
    $cm['a_venir'] = !$cm['termine'] && strtotime($cm['debut']) > time();
}
unset($cm);
uasort($communautes, fn($a, $b) => strcmp($b['fin'], $a['fin']));
$actifs = [];
foreach ($jury as $m) {
    if (strtotime($m['date_debut']) <= time() && strtotime($m['date_fin']) >= time()) $actifs[(int)$m['enseignant_id']] = true;
}
// Seuls les groupes déclarés « prêts à soutenir » par leur enseignant peuvent être attribués à un jury
$exclusions = $db->query("SELECT x.id, eq.nom AS equipe_nom, et.matricule, u.nom, u.prenom, x.motif, x.date_exclusion FROM soutenance_exclusions x JOIN equipes eq ON eq.id = x.equipe_id JOIN etudiants et ON et.id = x.etudiant_id JOIN utilisateurs u ON u.id = et.utilisateur_id ORDER BY x.date_exclusion DESC")->fetchAll();
$dflt_debut = date('Y-m-d\TH:i');
$dflt_fin = date('Y-m-d\TH:i', strtotime('+7 days'));
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Jury — Administration</title>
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
            .jr-details > summary { cursor:pointer; font-weight:600; font-size:13px; color:var(--text); }
        details.jr-liste { border:1.5px solid var(--border); border-radius:12px; padding:0 14px 14px; margin:12px 0; background:var(--surface); }
        details.jr-liste > summary { cursor:pointer; list-style:none; padding:14px 0; font-weight:700; font-size:15px; color:var(--text); display:flex; align-items:center; gap:10px; }
        details.jr-liste > summary::-webkit-details-marker { display:none; }
        details.jr-liste > summary::after { content:''; width:18px; height:18px; margin-left:2px; background:no-repeat center / 18px url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%237c3aed' stroke-width='3' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E"); transition:transform .2s; }
        details.jr-liste[open] > summary::after { transform:rotate(180deg); }
        .jr-count { font-size:12px; font-weight:600; background:#ede9fe; color:#5b21b6; border-radius:999px; padding:2px 10px; }
        .jr-tirage { display:flex; align-items:center; gap:12px; flex-wrap:wrap; padding:12px; margin:4px 0 8px; border-radius:10px; background:rgba(124,58,237,.08); }
        .jr-compteur { display:inline-flex; align-items:center; border:1.5px solid var(--border); border-radius:10px; overflow:hidden; background:var(--bg); }
        .jr-compteur button { width:34px; height:34px; border:none; background:var(--surface); color:var(--text); font-size:20px; cursor:pointer; }
        .jr-compteur button:hover { background:#ede9fe; }
        .jr-compteur input { width:54px; height:34px; border:none; text-align:center; font-size:16px; font-weight:700; background:var(--bg); color:var(--text); -moz-appearance:textfield; }
        .jr-tirage-res { font-size:13px; margin:0 0 8px; color:var(--text); }
        .jr-note { font-size:12px; color:var(--text-muted); margin-top:8px; }
        .jr-comm { border:1.5px solid var(--border); border-left:5px solid #7c3aed; border-radius:12px; padding:14px 16px; margin-top:12px; background:var(--surface); }
        .jr-comm-fin { opacity:.7; border-left-color:#9ca3af; }
        .jr-comm-head { display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:10px; color:var(--text); }
        .jr-chips { display:flex; flex-wrap:wrap; gap:8px; margin-bottom:10px; }
        .jr-chip { display:inline-flex; align-items:center; gap:8px; background:#ede9fe; color:#5b21b6; border-radius:999px; padding:5px 12px; font-size:13px; font-weight:600; }
        .jr-chip a { color:#b91c1c; text-decoration:none; font-weight:700; }
        .jr-chip-fin { background:#e5e7eb; color:#6b7280; text-decoration:line-through; }
        .jr-dates { display:flex; gap:10px; flex-wrap:wrap; align-items:flex-end; margin-bottom:10px; }
        .jr-dates label { font-size:12px; font-weight:600; color:var(--text); display:flex; flex-direction:column; gap:3px; }
        .jr-dates input, .jr-ajout select { padding:6px 8px; border:1.5px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); }
        .jr-ajout { display:flex; gap:8px; margin-top:10px; flex-wrap:wrap; }
        .jr-meta { font-size:13px; color:var(--text-muted); }
        .jr-hint { margin-left:8px; font-size:12px; color:#7c3aed; font-weight:600; }
        .jr-groupes-row td { background:rgba(124,58,237,.05); }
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
    <?php require_once __DIR__ . '/../config/admin_menu.php'; admin_menu('jury.php', []); ?>
</div>

<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Jury</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
        <div class="page-title">Jury</div>
        <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <div class="card" style="border-left:5px solid #7c3aed;">
            <div class="card-header">
                <span class="card-title"><i class="fas fa-gavel"></i> Choisir le jury</span>
                <button type="button" class="btn btn-primary" id="btnChoisir" onclick="document.getElementById('panelJury').style.display = document.getElementById('panelJury').style.display === 'none' ? 'block' : 'none'"><i class="fas fa-user-check"></i> Choisir le jury</button>
            </div>
            <p style="font-size:13px;color:var(--text-muted);">Seuls les enseignants nommés ici voient la rubrique « Note du jury ». L'accès est retiré automatiquement à la date de fin.</p>

            <div id="panelJury" style="display:<?= ($error && ($_POST['action'] ?? '') === 'nommer') ? 'block' : 'none' ?>;margin-top:14px;">
                <form method="POST">
                    <input type="hidden" name="action" value="nommer">
                    <details class="jr-liste">
                        <summary>Liste des enseignants <span class="jr-count" id="cntEns">0 choisi(s)</span></summary>
                        <div class="jr-row">
                            <div><label>Rechercher</label><input type="text" id="jrSearch" placeholder="Nom d'un enseignant…" oninput="jrFiltre()"></div>
                            <button type="button" class="btn btn-primary btn-sm" onclick="jrTous(true)">Tout cocher</button>
                            <button type="button" class="btn btn-danger btn-sm" onclick="jrTous(false)">Tout décocher</button>
                        </div>
                        <div class="jr-list">
                            <?php foreach ($enseignants as $e): ?>
                            <label class="jr-item" data-search="<?= htmlspecialchars(mb_strtolower($e['prenom'] . ' ' . $e['nom'] . ' ' . $e['email'])) ?>">
                                <input type="checkbox" name="enseignants[]" value="<?= (int)$e['id'] ?>" onchange="jrCompte()">
                                <span><strong><?= htmlspecialchars($e['prenom'] . ' ' . $e['nom']) ?></strong>
                                    <?php if (!empty($actifs[(int)$e['id']])): ?><span class="badge badge-purple">jury en cours</span><?php endif; ?>
                                    <br><small style="color:var(--text-muted);"><?= 'Enseignant · ✉ ' . htmlspecialchars($e['email']) ?></small></span>
                            </label>
                            <?php endforeach; ?>
                            <?php if (empty($enseignants)): ?><p style="color:var(--text-muted);">Aucun enseignant.</p><?php endif; ?>
                        </div>
                    </details>

                    <div class="jr-row">
                        <div><label>Numéro de salle *</label><input type="text" name="salle" value="<?= htmlspecialchars($_POST['salle'] ?? '') ?>" maxlength="60" placeholder="Ex : 12" required style="max-width:140px;"></div>
                        <div><label>Date et heure de début *</label><input type="datetime-local" name="date_debut" value="<?= $dflt_debut ?>" required></div>
                        <div><label>Date et heure de fin *</label><input type="datetime-local" name="date_fin" value="<?= $dflt_fin ?>" required></div>
                        <button type="submit" class="btn btn-green"><i class="fas fa-paper-plane"></i> Nommer et notifier (plateforme + email)</button>
                        <div style="flex-basis:100%;font-size:12px;color:var(--text-muted);">Si la plage couvre <strong>plusieurs jours</strong>, les soutenances ont lieu <strong>chaque jour</strong> de l'heure de début à l'heure de fin (ex. du 25/10 à 08:00 au 29/10 à 16:00 = chaque jour de 08:00 à 16:00). Vous placez ensuite chaque groupe prêt (date + heure, 15 min) dans la page « Emploi du temps ».</div>
                    </div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><span class="card-title">Jurys (communautés d'enseignants)</span><span class="badge badge-purple"><?= count(array_filter($communautes, fn($c) => !$c['termine'])) ?> en cours</span></div>
            <?php if (empty($communautes)): ?>
                <p style="color:var(--text-muted);">Aucun jury n'a encore été formé. Cliquez sur « Choisir le jury », cochez au moins 2 enseignants et leurs groupes.</p>
            <?php endif; ?>
            <?php $no = 0; foreach ($communautes as $cid => $cm): $no++;
                if ($cm['termine']) { $s = ['Terminé', 'badge-danger']; } elseif ($cm['a_venir']) { $s = ['À venir', 'badge-warning']; } else { $s = ['En cours', 'badge-success']; } ?>
            <div class="jr-comm <?= $cm['termine'] ? 'jr-comm-fin' : '' ?>">
                <div class="jr-comm-head">
                    <strong>Jury n°<?= (int)$cid ?></strong>
                    <span class="badge <?= $s[1] ?>"><?= $s[0] ?></span>
                    <span class="badge badge-purple"><?= count($cm['actifs'] ?: $cm['membres']) ?> enseignant(s)</span>
                    <span class="badge badge-info"><i class="fas fa-door-open"></i> Salle <?= htmlspecialchars((string)($cm['salle'] ?: '—')) ?></span>
                    <?php if (!$cm['termine']): ?>
                        <a href="?dissoudre=<?= (int)$cid ?>" class="btn btn-danger btn-sm" style="margin-left:auto;" onclick="return confirm('Dissoudre ce jury ? Tous ses enseignants perdent leur rôle de jury.')"><i class="fas fa-users-slash"></i> Dissoudre</a>
                    <?php else: ?>
                        <a href="?supprimer_comm=<?= (int)$cid ?>" class="btn btn-danger btn-sm" style="margin-left:auto;" onclick="return confirm('Supprimer ce jury de l\'historique ?')"><i class="fas fa-trash"></i></a>
                    <?php endif; ?>
                </div>
                <div class="jr-chips">
                    <?php foreach ($cm['membres'] as $m): $actif = strtotime($m['date_fin']) >= time(); ?>
                        <span class="jr-chip <?= $actif ? '' : 'jr-chip-fin' ?>"><?= htmlspecialchars($m['prenom'] . ' ' . $m['nom']) ?>
                            <?php if ($actif): ?><a href="?retirer=<?= (int)$m['id'] ?>" title="Retirer cet enseignant" onclick="return confirm('Retirer cet enseignant du jury maintenant ?')">✕</a><?php endif; ?></span>
                    <?php endforeach; ?>
                </div>
                <?php if (!$cm['termine']): ?>
                <form method="POST" class="jr-dates">
                    <input type="hidden" name="action" value="dates"><input type="hidden" name="communaute_id" value="<?= (int)$cid ?>">
                    <label>Salle <input type="text" name="salle" value="<?= htmlspecialchars((string)($cm['salle'] ?? '')) ?>" maxlength="60" required style="width:90px;"></label>
                    <label>Début <input type="datetime-local" name="date_debut" value="<?= date('Y-m-d\TH:i', strtotime($cm['debut'])) ?>" required></label>
                    <label>Fin <input type="datetime-local" name="date_fin" value="<?= date('Y-m-d\TH:i', strtotime($cm['fin'])) ?>" required></label>
                    <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-save"></i> Dates (pour tous)</button>
                </form>
                <div class="jr-meta" style="margin:8px 0;"><i class="fas fa-calendar-check"></i> Groupes placés par vous dans l'emploi du temps : <strong><?= count($cm['planifies'] ?? []) ?></strong> (capacité : <?= (int)$cm['nb_creneaux'] ?> créneau(x) de <?= PL_DUREE ?> min)
                    <?php if (!empty($cm['planifies'])): ?>— <?= htmlspecialchars(implode(', ', $cm['planifies'])) ?><?php endif; ?>
                    · <a href="emploi_du_temps.php">Placer les groupes</a></div>
                <?php $libres_ens = array_filter($enseignants, fn($e) => empty($actifs[(int)$e['id']])); if ($libres_ens): ?>
                <form method="POST" class="jr-ajout">
                    <input type="hidden" name="action" value="ajouter_membre"><input type="hidden" name="communaute_id" value="<?= (int)$cid ?>">
                    <select name="enseignant_id" required><option value="">+ Ajouter un enseignant à ce jury…</option>
                        <?php foreach ($libres_ens as $e): ?><option value="<?= (int)$e['id'] ?>"><?= htmlspecialchars($e['prenom'] . ' ' . $e['nom']) ?></option><?php endforeach; ?></select>
                    <button type="submit" class="btn btn-primary btn-sm">Ajouter</button>
                </form>
                <?php endif; ?>
                <?php else: ?><div class="jr-meta"><?= $fmt($cm['debut']) ?> → <?= $fmt($cm['fin']) ?></div><?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="card">
            <div class="card-header"><span class="card-title"><i class="fas fa-user-times"></i> Étudiants retirés de la soutenance</span><span class="badge badge-warning"><?= count($exclusions) ?></span></div>
            <?php if (empty($exclusions)): ?>
                <p style="color:var(--text-muted);">Aucun étudiant n'a été retiré d'une soutenance.</p>
            <?php else: ?>
            <div class="table-wrap"><table>
                <thead><tr><th>Matricule</th><th>Étudiant</th><th>Groupe</th><th>Date</th><th>Action</th></tr></thead>
                <tbody>
                <?php foreach ($exclusions as $x): ?>
                    <tr><td><strong><?= htmlspecialchars($x['matricule']) ?></strong></td><td><?= htmlspecialchars($x['prenom'] . ' ' . $x['nom']) ?></td><td><?= htmlspecialchars($x['equipe_nom']) ?></td><td><?= $fmt($x['date_exclusion']) ?><?= !empty($x['motif']) ? '<br><small style="color:var(--text-muted)">' . htmlspecialchars($x['motif']) . '</small>' : '' ?></td>
                        <td><a href="?retablir_exclusion=<?= (int)$x['id'] ?>" class="btn btn-primary btn-sm" onclick="return confirm('Rétablir cet étudiant dans la soutenance ?')"><i class="fas fa-undo"></i> Rétablir</a></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
function jrCompte() {
    document.getElementById('cntEns').textContent = document.querySelectorAll('input[name="enseignants[]"]:checked').length + ' choisi(s)';
}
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
function jrTous(v) { document.querySelectorAll('.jr-item').forEach(function (l) { if (l.style.display !== 'none') l.querySelector('input').checked = v; }); }
function jrFiltre() {
    var q = document.getElementById('jrSearch').value.toLowerCase();
    document.querySelectorAll('.jr-item').forEach(function (l) { l.style.display = l.dataset.search.indexOf(q) >= 0 ? '' : 'none'; });
}
</script>
<script src="../assets/responsive.js"></script>
</body>
</html>
