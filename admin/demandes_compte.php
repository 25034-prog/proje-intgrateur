<?php
session_start();
require_once '../config/database.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
require_once '../config/demandes_compte.php';
dc_installer($db);
$admin_id = (int)$_SESSION['user_id'];
$message = $_SESSION['dc_flash_ok'] ?? '';
$error   = $_SESSION['dc_flash_err'] ?? '';
unset($_SESSION['dc_flash_ok'], $_SESSION['dc_flash_err']);

/** Envoie un e-mail si PHPMailer est configuré (même fonction que pour le jury). */
function dc_mail(string $dest, string $sujet, string $corps): bool {
    try {
        require_once __DIR__ . '/../config/jury.php';
        return function_exists('jury_envoyer_email') && jury_envoyer_email($dest, $sujet, $corps);
    } catch (Throwable $e) { return false; }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int)($_POST['demande_id'] ?? 0);
    $h  = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $url_login = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')
               . rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'])), '/\\') . '/login.php';
    try {
        if (($_POST['action'] ?? '') === 'accepter') {
            $d = dc_accepter($db, $id, $admin_id);
            $ok = dc_mail($d['email'], 'Votre compte SupNum est activé',
                '<p>Bonjour ' . $h($d['prenom'] . ' ' . $d['nom']) . ',</p>'
              . '<p>Votre demande de compte <b>' . $h(dc_roles()[$d['role']]) . '</b> a été <b>acceptée</b>.</p>'
              . '<p>Connectez-vous avec votre e-mail (<b>' . $h($d['email']) . '</b>) et le mot de passe choisi lors de la demande :<br>'
              . '<a href="' . $h($url_login) . '">' . $h($url_login) . '</a></p><p>— L\'équipe SupNum</p>');
            $_SESSION['dc_flash_ok'] = "Compte créé pour " . $d['prenom'] . ' ' . $d['nom'] . '.' . ($ok ? ' E-mail de confirmation envoyé.' : " (E-mail non envoyé : prévenez la personne manuellement.)");
        } elseif (($_POST['action'] ?? '') === 'refuser') {
            $motif = trim($_POST['motif'] ?? '');
            $d = dc_refuser($db, $id, $admin_id, $motif);
            if (!$d) throw new Exception("Demande introuvable ou déjà traitée.");
            dc_mail($d['email'], 'Votre demande de compte SupNum',
                '<p>Bonjour ' . $h($d['prenom'] . ' ' . $d['nom']) . ',</p>'
              . '<p>Votre demande de compte n\'a pas été retenue.' . ($motif ? '<br>Motif : ' . $h($motif) : '') . '</p>'
              . '<p>Pour toute question, contactez l\'administration SupNum.</p>');
            $_SESSION['dc_flash_ok'] = "Demande de " . $d['prenom'] . ' ' . $d['nom'] . " refusée.";
        }
    } catch (Exception $e) {
        $_SESSION['dc_flash_err'] = msg_erreur($e);
    }
    header('Location: demandes_compte.php' . (isset($_GET['onglet']) ? '?onglet=' . urlencode($_GET['onglet']) : ''));
    exit;
}

$onglet = in_array($_GET['onglet'] ?? '', ['en_attente', 'traitees'], true) ? $_GET['onglet'] : 'en_attente';
$attente = $db->query("SELECT * FROM demandes_compte WHERE statut = 'en_attente' ORDER BY date_demande ASC")->fetchAll(PDO::FETCH_ASSOC);
$traitees = $db->query("SELECT * FROM demandes_compte WHERE statut <> 'en_attente' ORDER BY date_traitement DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
$roles = dc_roles();
$badgeRole = ['enseignant' => 'badge-success', 'entreprise' => 'badge-purple', 'partenariat' => 'badge-info'];
$fmt = fn($d) => $d ? date('d/m/Y H:i', strtotime($d)) : '—';
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Demandes de compte — Administration</title>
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

.dc-msg { font-size:12px; color:var(--text-muted); margin-top:4px; max-width:340px; white-space:pre-line; }
.dc-actions { display:flex; gap:6px; flex-wrap:wrap; align-items:center; }
.dc-actions input[type=text] { padding:5px 8px; border:1.5px solid var(--border); border-radius:var(--radius-sm); background:var(--bg); color:var(--text); font-size:12px; width:150px; font-family:inherit; }
.tab-btn { text-decoration:none; }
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
            <div class="profile-name"><?= $e($_SESSION['user_nom'] ?? 'Admin') ?></div>
            <div class="profile-role">Administrateur</div>
        </div>
    </div>
    <?php require_once __DIR__ . '/../config/admin_menu.php'; admin_menu('demandes_compte.php', []); ?>
</div>

<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Demandes de compte</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info"><span><?= $e($_SESSION['user_nom'] ?? 'Admin') ?></span></div>
        </div>
    </nav>

    <div class="page-inner">
        <div class="page-title">Demandes de compte</div>
        <?php if ($message): ?><div class="alert alert-success"><?= $e($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= $e($error) ?></div><?php endif; ?>

        <div class="tab-container">
            <a class="tab-btn <?= $onglet === 'en_attente' ? 'active' : '' ?>" href="?onglet=en_attente">En attente (<?= count($attente) ?>)</a>
            <a class="tab-btn <?= $onglet === 'traitees' ? 'active' : '' ?>" href="?onglet=traitees">Historique (<?= count($traitees) ?>)</a>
        </div>

        <div class="card">
        <?php if ($onglet === 'en_attente'): ?>
            <?php if (!$attente): ?>
                <div style="text-align:center;color:var(--text-muted);padding:20px;">Aucune demande en attente.</div>
            <?php else: ?>
            <div class="table-wrap"><table>
                <thead><tr><th>Date</th><th>Demandeur</th><th>Rôle</th><th>Organisation</th><th>Contact</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach ($attente as $d): ?>
                <tr>
                    <td><?= $fmt($d['date_demande']) ?></td>
                    <td><strong><?= $e($d['prenom'] . ' ' . $d['nom']) ?></strong>
                        <?php if ($d['fonction']): ?><br><small><?= $e($d['fonction']) ?></small><?php endif; ?>
                        <?php if ($d['message']): ?><div class="dc-msg">« <?= $e($d['message']) ?> »</div><?php endif; ?></td>
                    <td><span class="badge <?= $badgeRole[$d['role']] ?? 'badge-info' ?>"><?= $e($roles[$d['role']] ?? $d['role']) ?></span></td>
                    <td><?= $e($d['organisation'] ?: '—') ?></td>
                    <td><?= $e($d['email']) ?><?php if ($d['telephone']): ?><br><small><?= $e($d['telephone']) ?></small><?php endif; ?></td>
                    <td>
                        <div class="dc-actions">
                            <form method="POST" action="?onglet=en_attente">
                                <input type="hidden" name="demande_id" value="<?= (int)$d['id'] ?>">
                                <button class="btn btn-green btn-sm" name="action" value="accepter"><i class="fas fa-check"></i> Accepter</button>
                            </form>
                            <form method="POST" action="?onglet=en_attente" onsubmit="return confirm('Refuser cette demande ?');">
                                <input type="hidden" name="demande_id" value="<?= (int)$d['id'] ?>">
                                <input type="text" name="motif" placeholder="Motif (facultatif)">
                                <button class="btn btn-danger btn-sm" name="action" value="refuser"><i class="fas fa-times"></i> Refuser</button>
                            </form>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        <?php else: ?>
            <?php if (!$traitees): ?>
                <div style="text-align:center;color:var(--text-muted);padding:20px;">Aucune demande traitée.</div>
            <?php else: ?>
            <div class="table-wrap"><table>
                <thead><tr><th>Demandeur</th><th>Rôle</th><th>Organisation</th><th>Demandé le</th><th>Décision</th><th>Traité le</th></tr></thead>
                <tbody>
                <?php foreach ($traitees as $d): ?>
                <tr>
                    <td><strong><?= $e($d['prenom'] . ' ' . $d['nom']) ?></strong><br><small><?= $e($d['email']) ?></small></td>
                    <td><span class="badge <?= $badgeRole[$d['role']] ?? 'badge-info' ?>"><?= $e($roles[$d['role']] ?? $d['role']) ?></span></td>
                    <td><?= $e($d['organisation'] ?: '—') ?></td>
                    <td><?= $fmt($d['date_demande']) ?></td>
                    <td><?php if ($d['statut'] === 'acceptee'): ?><span class="badge badge-success">Acceptée</span>
                        <?php else: ?><span class="badge badge-danger">Refusée</span><?php if ($d['motif_refus']): ?><div class="dc-msg"><?= $e($d['motif_refus']) ?></div><?php endif; ?><?php endif; ?></td>
                    <td><?= $fmt($d['date_traitement']) ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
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
