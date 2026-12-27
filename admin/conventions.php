<?php
session_start();
require_once '../config/database.php';
require_once '../config/convention.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
conv_installer($db);
require_once '../config/devlab.php';
dl_installer($db);
conv_rappels($db);
$message = $_GET['msg'] ?? '';
$error = '';
$statuts = conv_statuts();
$fmt = fn($d) => date('d/m/Y', strtotime($d));

if (isset($_GET['telecharger'])) {
    $c = conv_get($db, (int)$_GET['telecharger']);
    if ($c) conv_telecharger($c);
    http_response_code(404); exit('Introuvable.');
}
if (isset($_GET['img']) && in_array($_GET['img'], ['signature', 'tampon'], true)) conv_envoyer_image($_GET['img']);
function conv_retour(string $msg) { header('Location: conventions.php?msg=' . urlencode($msg)); exit; }

// ---------- Générer la convention ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'generer') {
    $pid = (int)($_POST['projet_id'] ?? 0);
    $duree = (int)($_POST['duree'] ?? 1) === 2 ? 2 : 1;
    $ref_nom = trim($_POST['referent_nom'] ?? '');
    $ref_mail = trim($_POST['referent_email'] ?? '');
    $ref_tel = trim($_POST['referent_tel'] ?? '');
    $sign = trim($_POST['signataire_supnum'] ?? '');
    $stages = isset($_POST['stages']) ? 1 : 0;
    $ok = $db->prepare("SELECT 1 FROM projets_partenariat WHERE id = ? AND statut = 'approuve'");
    $ok->execute([$pid]);
    $deja = $db->prepare("SELECT 1 FROM conventions WHERE projet_partenariat_id = ?");
    $deja->execute([$pid]);
    if (!$ok->fetchColumn()) $error = "Ce projet n'est pas un projet partenaire approuvé.";
    elseif ($deja->fetchColumn()) $error = "Une convention existe déjà pour ce projet.";
    elseif ($ref_nom === '' || $sign === '') $error = "Le nom du référent et le représentant de SUPNUM sont obligatoires.";
    elseif ($ref_mail !== '' && !filter_var($ref_mail, FILTER_VALIDATE_EMAIL)) $error = "Adresse e-mail du référent invalide.";
    else {
        $db->prepare("INSERT INTO conventions (projet_partenariat_id, duree_semestres, referent_nom, referent_email, referent_tel, signataire_supnum, stages) VALUES (?, ?, ?, ?, ?, ?, ?)")
           ->execute([$pid, $duree, $ref_nom, $ref_mail ?: null, $ref_tel ?: null, $sign, $stages]);
        conv_retour("✅ Convention générée. Vous pouvez l'ouvrir, l'imprimer en PDF puis l'envoyer à l'organisation.");
    }
}
// ---------- Ma signature et mon tampon (enregistrés une seule fois) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reglage') {
    $type = $_POST['type'] ?? '';
    if (isset($_POST['supprimer'])) { if (in_array($type, ['signature', 'tampon'], true)) conv_supprimer_reglage($type); conv_retour("Image supprimée."); }
    $err = conv_sauver_reglage($type, $_FILES['image'] ?? []);
    if ($err === '') conv_retour("✅ " . ($type === 'tampon' ? "Tampon" : "Signature") . " enregistré(e). Il sera ajouté automatiquement aux prochaines conventions que vous signerez.");
    $error = $err;
}
// ---------- Signer électroniquement et envoyer ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'signer_envoyer') {
    $c0 = conv_get($db, (int)($_POST['id'] ?? 0));
    $err = $c0 ? conv_signer_admin($db, $c0, $_POST['nom_signataire'] ?? '') : "Convention introuvable.";
    if ($err === '') conv_retour("✅ Convention signée par SUPNUM et envoyée. L'organisation est notifiée : elle peut la lire et la signer.");
    $error = $err;
}
// ---------- Marquer envoyée ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'envoyer') {
    $c = conv_get($db, (int)($_POST['id'] ?? 0));
    if ($c && $c['statut'] === 'en_attente') {
        $db->prepare("UPDATE conventions SET statut = 'envoyee', date_envoi = NOW(), rappel_envoye = 0 WHERE id = ?")->execute([$c['id']]);
        if ($c['org_uid']) $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu, lien) VALUES (?, 'general', ?, ?, 0, 'conventions.php')")
            ->execute([$c['org_uid'], 'Convention à signer', "La convention de partenariat du projet « " . $c['titre'] . " » vous a été envoyée. Téléchargez-la, signez-la puis déposez le document signé dans la rubrique Conventions."]);
        conv_retour("✅ Convention marquée comme envoyée. L'organisation est notifiée sur la plateforme.");
    }
    $error = "Action impossible sur cette convention.";
}
// ---------- Déposer le document signé ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'signee') {
    $err = conv_enregistrer_signe($db, (int)($_POST['id'] ?? 0), $_FILES['signe'] ?? []);
    if ($err === '') conv_retour("✅ Document signé enregistré : convention signée.");
    $error = $err;
}
// ---------- Archiver ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'archiver') {
    $c = conv_get($db, (int)($_POST['id'] ?? 0));
    if ($c && $c['statut'] === 'signee' && ($c['fichier_signe'] || !empty($c['sig_part_date']))) {
        $db->prepare("UPDATE conventions SET statut = 'archivee', date_archivage = NOW() WHERE id = ?")->execute([$c['id']]);
        conv_retour("✅ Convention archivée.");
    }
    $error = "Seule une convention signée (avec son document) peut être archivée.";
}
// ---------- Supprimer (uniquement avant signature) ----------
if (isset($_GET['supprimer'])) {
    $c = conv_get($db, (int)$_GET['supprimer']);
    if ($c && in_array($c['statut'], ['en_attente', 'envoyee'], true)) {
        $db->prepare("DELETE FROM conventions WHERE id = ?")->execute([$c['id']]);
        foreach (['signature', 'tampon'] as $__t) foreach (['png', 'jpg', 'jpeg'] as $__x) @unlink(conv_dossier() . 'sig' . (int)$c['id'] . '_' . $__t . '.' . $__x);
        conv_retour("Convention supprimée.");
    }
    $error = "Impossible : la convention est déjà signée ou archivée.";
}

// ---------- Données ----------
$filtre = $_GET['f'] ?? 'tous';
$sans = $db->query("SELECT p.id, p.titre, p.organisation, p.domaine, p.duree_semestres, p.contact_nom, p.contact_email, p.contact_tel, u.nom, u.prenom, u.email, u.telephone
    FROM projets_partenariat p LEFT JOIN utilisateurs u ON u.id = p.utilisateur_id
    WHERE p.statut = 'approuve' AND p.id NOT IN (SELECT projet_partenariat_id FROM conventions) ORDER BY p.titre")->fetchAll();
$q = "SELECT c.*, p.titre, p.organisation FROM conventions c JOIN projets_partenariat p ON p.id = c.projet_partenariat_id";
$params = [];
if (isset($statuts[$filtre])) { $q .= " WHERE c.statut = ?"; $params[] = $filtre; }
$q .= " ORDER BY c.id DESC";
$st = $db->prepare($q); $st->execute($params);
$conventions = $st->fetchAll();
$compte = array_fill_keys(array_keys($statuts), 0);
foreach ($db->query("SELECT statut, COUNT(*) n FROM conventions GROUP BY statut")->fetchAll() as $r) $compte[$r['statut']] = (int)$r['n'];
$img_sig = conv_reglage_img('signature'); $img_tam = conv_reglage_img('tampon');
$nb_retard = 0;
foreach ($db->query("SELECT * FROM conventions WHERE statut = 'envoyee'")->fetchAll() as $r) if (conv_retard($r)) $nb_retard++;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Conventions — Administration</title>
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
    <?php require_once __DIR__ . '/../config/admin_menu.php'; admin_menu('conventions.php', []); ?>
</div>

<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Conventions</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
        <div class="page-title">Conventions de partenariat</div>
        <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <?php if ($nb_retard): ?><div class="alert alert-error">⚠️ <?= $nb_retard ?> convention(s) envoyée(s) depuis plus de <?= CONV_DELAI_RAPPEL ?> jours sans signature.</div><?php endif; ?>

        <div class="card" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
            <a href="conventions.php" class="btn btn-sm <?= $filtre === 'tous' ? 'btn-primary' : 'btn-ghost' ?>" style="<?= $filtre === 'tous' ? '' : 'border:1px solid var(--border);color:var(--text)' ?>">Toutes (<?= array_sum($compte) ?>)</a>
            <?php foreach ($statuts as $k => [$lib, $cls]): ?>
            <a href="?f=<?= $k ?>" class="btn btn-sm <?= $filtre === $k ? 'btn-primary' : 'btn-ghost' ?>" style="<?= $filtre === $k ? '' : 'border:1px solid var(--border);color:var(--text)' ?>"><?= $lib ?> (<?= $compte[$k] ?>)</a>
            <?php endforeach; ?>
        </div>

        <div class="card">
            <details <?= ($img_sig && $img_tam) ? '' : 'open' ?>>
                <summary style="cursor:pointer;font-weight:700;font-size:16px;"><i class="fas fa-signature"></i> Ma signature et mon tampon
                    <span class="badge <?= $img_sig ? 'badge-success' : 'badge-warning' ?>"><?= $img_sig ? 'Enregistrés' : 'À enregistrer' ?></span></summary>
                <p class="cv-meta" style="margin-top:8px;">À faire <strong>une seule fois</strong> : déposez une image de votre signature et de votre tampon (PNG à fond transparent ou JPG sur fond blanc, 2 Mo max). Ils seront ajoutés automatiquement dans la case « Pour SUPNUM » quand vous cliquerez sur <strong>Signer et envoyer</strong>. Sans image, votre nom apparaît comme signature.</p>
                <div class="cv-sig">
                    <?php foreach (['signature' => ['Signature', $img_sig], 'tampon' => ['Tampon', $img_tam]] as $__t => [$__lib, $__img]): ?>
                    <div class="bx"><h4><?= $__lib ?></h4>
                        <?php if ($__img): ?><img src="?img=<?= $__t ?>&v=<?= (int)@filemtime(conv_dossier() . $__img) ?>" alt="<?= $__lib ?>"><?php else: ?><p class="cv-meta">Aucune image enregistrée.</p><?php endif; ?>
                        <form method="POST" enctype="multipart/form-data"><input type="hidden" name="action" value="reglage"><input type="hidden" name="type" value="<?= $__t ?>">
                            <input type="file" name="image" accept=".png,.jpg,.jpeg" required><button class="btn btn-green btn-sm" type="submit"><i class="fas fa-upload"></i> <?= $__img ? 'Remplacer' : 'Enregistrer' ?></button></form>
                        <?php if ($__img): ?><form method="POST"><input type="hidden" name="action" value="reglage"><input type="hidden" name="type" value="<?= $__t ?>"><button class="btn btn-danger btn-sm" name="supprimer" value="1" type="submit"><i class="fas fa-trash"></i> Supprimer</button></form><?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            </details>
        </div>

        <div class="card">
            <div class="card-header"><span class="card-title"><i class="fas fa-file-circle-plus"></i> Projets partenaires sans convention</span><span class="badge badge-warning"><?= count($sans) ?></span></div>
            <?php if (empty($sans)): ?>
                <p style="color:var(--text-muted);">Aucun projet approuvé en attente de convention. Les projets partenaires doivent d'abord être validés (page Projets partenariat).</p>
            <?php endif; ?>
            <?php foreach ($sans as $p): ?>
            <details class="cv-card cv-gen">
                <summary><?= htmlspecialchars($p['titre']) ?> <span class="cv-meta">— <?= htmlspecialchars($p['organisation']) ?></span> <span class="badge badge-info">Générer la convention</span></summary>
                <form method="POST" class="cv-form">
                    <input type="hidden" name="action" value="generer"><input type="hidden" name="projet_id" value="<?= (int)$p['id'] ?>">
                    <label>Durée du projet
                        <select name="duree"><option value="1">1 semestre</option><option value="2" <?= (int)($p['duree_semestres'] ?? 0) === 2 ? 'selected' : '' ?>>2 semestres (année)</option></select>
                        <?php if (!empty($p['duree_semestres'])): ?><small style="font-weight:400;color:var(--text-muted);">Repris de l'avis de sélection</small><?php endif; ?></label>
                    <label>Référent de l'organisation *
                        <input type="text" name="referent_nom" required value="<?= htmlspecialchars($p['contact_nom'] ?: trim(($p['prenom'] ?? '') . ' ' . ($p['nom'] ?? ''))) ?>"></label>
                    <label>E-mail du référent
                        <input type="email" name="referent_email" value="<?= htmlspecialchars($p['contact_email'] ?: ($p['email'] ?? '')) ?>"></label>
                    <label>Téléphone du référent
                        <input type="text" name="referent_tel" value="<?= htmlspecialchars($p['contact_tel'] ?: ($p['telephone'] ?? '')) ?>"></label>
                    <label>Représentant de SUPNUM *
                        <input type="text" name="signataire_supnum" required value="Le Directeur de SUPNUM"></label>
                    <label style="flex-direction:row;align-items:center;gap:8px;"><input type="checkbox" name="stages" value="1" checked> Stages possibles à l'issue du projet</label>
                    <div><button type="submit" class="btn btn-green"><i class="fas fa-file-signature"></i> Générer</button></div>
                </form>
            </details>
            <?php endforeach; ?>
        </div>

        <div class="card">
            <div class="card-header"><span class="card-title"><i class="fas fa-file-signature"></i> Conventions</span><span class="badge badge-info"><?= count($conventions) ?></span></div>
            <?php if (empty($conventions)): ?><p style="color:var(--text-muted);">Aucune convention<?= isset($statuts[$filtre]) ? ' avec ce statut' : '' ?>.</p><?php endif; ?>
            <?php foreach ($conventions as $c): [$lib, $cls] = $statuts[$c['statut']]; $ret = conv_retard($c); ?>
            <div class="cv-card">
                <div class="cv-head">
                    <div><strong><?= conv_ref((int)$c['id']) ?></strong> — <?= htmlspecialchars($c['titre']) ?><br>
                        <span class="cv-meta"><?= htmlspecialchars($c['organisation']) ?> · <?= (int)$c['duree_semestres'] ?> semestre(s) · Référent : <?= htmlspecialchars($c['referent_nom']) ?></span></div>
                    <div><span class="badge <?= $cls ?>"><?= $lib ?></span> <?php if ($ret): ?><span class="cv-retard">⚠ non signée depuis <?= $ret ?> j</span><?php endif; ?></div>
                </div>
                <div class="cv-steps"><?php $__ordre = ['en_attente' => 0, 'envoyee' => 1, 'signee' => 2, 'archivee' => 3]; $__i = $__ordre[$c['statut']];
    foreach (['En attente', 'Envoyée', 'Signée', 'Archivée'] as $__k => $__l): ?><div class="cv-step <?= $__k < $__i ? 'ok' : ($__k === $__i ? 'now' : '') ?>"><?= $__l ?></div><?php endforeach; ?></div>
                <div class="cv-meta">Créée le <?= $fmt($c['date_creation']) ?><?= $c['date_envoi'] ? ' · envoyée le ' . $fmt($c['date_envoi']) : '' ?><?= $c['date_signature'] ? ' · signée le ' . $fmt($c['date_signature']) : '' ?><?= $c['date_archivage'] ? ' · archivée le ' . $fmt($c['date_archivage']) : '' ?></div>
                <?php if (!empty($c['sig_admin_date'])): ?><span class="cv-esign"><i class="fas fa-check"></i> Signée par SUPNUM (<?= htmlspecialchars($c['sig_admin_par']) ?>) le <?= date('d/m/Y H:i', strtotime($c['sig_admin_date'])) ?></span><?php endif; ?>
                <?php if (!empty($c['sig_part_date'])): ?><span class="cv-esign"><i class="fas fa-check"></i> Signée par l'organisation (<?= htmlspecialchars($c['sig_part_par']) ?>) le <?= date('d/m/Y H:i', strtotime($c['sig_part_date'])) ?></span><?php endif; ?>
                <div class="cv-actions">
                    <a class="btn btn-primary btn-sm" href="convention_doc.php?id=<?= (int)$c['id'] ?>" target="_blank"><i class="fas fa-print"></i> Ouvrir / imprimer</a>
                    <?php if ($c['statut'] === 'en_attente'): ?>
                        <form method="POST"><input type="hidden" name="action" value="signer_envoyer"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                            <input type="text" name="nom_signataire" required minlength="3" value="<?php require_once __DIR__ . '/../config/signature_perso.php'; echo htmlspecialchars(sp_nom_get((int)$_SESSION['user_id']) ?: ($_SESSION['user_nom'] ?? '')); ?>" title="Nom du signataire SUPNUM" placeholder="Nom du signataire">
                            <button class="btn btn-green btn-sm" type="submit"><i class="fas fa-signature"></i> Signer et envoyer</button></form>
                        <form method="POST"><input type="hidden" name="action" value="envoyer"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><button class="btn btn-sm" style="background:var(--bg);border:1px solid var(--border);color:var(--text);" type="submit" title="Mode papier : vous signez à la main puis vous déposez le scan"><i class="fas fa-paper-plane"></i> Envoyer sans signer (papier)</button></form>
                    <?php endif; ?>
                    <?php if (in_array($c['statut'], ['en_attente', 'envoyee'], true)): ?>
                        <form method="POST" enctype="multipart/form-data"><input type="hidden" name="action" value="signee"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                            <input type="file" name="signe" accept=".pdf,.jpg,.jpeg,.png" required><button class="btn btn-green btn-sm" type="submit"><i class="fas fa-upload"></i> Déposer un scan signé (papier)</button></form>
                    <?php endif; ?>
                    <?php if (!empty($c['sig_part_date'])): ?>
                        <a class="btn btn-primary btn-sm" href="convention_doc.php?id=<?= (int)$c['id'] ?>&pdf=1" target="_blank"><i class="fas fa-file-pdf"></i> PDF final signé</a>
                    <?php endif; ?>
                    <?php if ($c['fichier_signe']): ?>
                        <a class="btn btn-primary btn-sm" href="?telecharger=<?= (int)$c['id'] ?>"><i class="fas fa-download"></i> Document signé</a>
                    <?php endif; ?>
                    <?php if ($c['statut'] === 'signee'): ?>
                        <form method="POST"><input type="hidden" name="action" value="archiver"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><button class="btn btn-green btn-sm" type="submit"><i class="fas fa-box-archive"></i> Archiver</button></form>
                    <?php endif; ?>
                    <?php if (in_array($c['statut'], ['en_attente', 'envoyee'], true)): ?>
                        <a class="btn btn-danger btn-sm" style="margin-left:auto;" href="?supprimer=<?= (int)$c['id'] ?>" onclick="return confirm('Supprimer cette convention ?')"><i class="fas fa-trash"></i></a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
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
