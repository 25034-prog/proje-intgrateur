<?php
session_start();
require_once '../config/database.php';
require_once '../config/convention_stage.php';
require_once '../config/signature_perso.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'entreprise') { header('Location: ../login.php'); exit; }

$db = getDB();
cs_installer($db);
$user_id = (int)$_SESSION['user_id'];
$message = $_GET['msg'] ?? '';
$error = '';
$statuts = cs_statuts();
$fmt = fn($d) => date('d/m/Y', strtotime($d));

$stmt = $db->prepare("SELECT id, nom_entreprise FROM entreprises WHERE utilisateur_id = ?");
$stmt->execute([$user_id]);
$entreprise = $stmt->fetch();
$entreprise_nom = $entreprise['nom_entreprise'] ?? '';
if (empty($entreprise['id'])) { die("❌ Vous n'êtes pas enregistré en tant qu'entreprise."); }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'signer') {
    $c0 = cs_get($db, (int)($_POST['id'] ?? 0));
    if (!$c0 || (int)$c0['ent_uid'] !== $user_id) $error = "Convention introuvable.";
    else {
        $error = cs_signer_ent($db, $c0, $_POST['nom_signataire'] ?? '', !empty($_POST['accepte']), $_FILES);
        if ($error === '') { header('Location: conventions_stage.php?msg=' . urlencode("✅ Merci ! Vous avez signé la convention de stage.")); exit; }
    }
}
$q = $db->prepare("SELECT cs.id FROM conventions_stage cs JOIN stages_admin sa ON sa.id = cs.stage_admin_id JOIN entreprises en ON en.id = sa.entreprise_id
                   WHERE en.utilisateur_id = ? ORDER BY (cs.statut = 'en_attente' AND cs.sig_ent_date IS NULL) DESC, cs.id DESC");
$q->execute([$user_id]);
$conventions = [];
foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $__id) $conventions[] = cs_get($db, (int)$__id);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Conventions de stage — Entreprise</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* ===== STYLES (identiques aux autres pages entreprise) ===== */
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

        .form-group { margin-bottom: 14px; }
        .form-group label {
            display: block;
            margin-bottom: 5px;
            font-size: 13px;
            font-weight: 600;
            color: var(--text-sec);
        }
        .form-group input, .form-group select, .form-group textarea {
            width: 100%;
            padding: 10px 12px;
            border: 2px solid var(--border);
            border-radius: var(--radius-sm);
            background: var(--bg);
            color: var(--text);
            font-family: inherit;
            transition: border-color 0.3s, box-shadow 0.3s;
        }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus {
            outline: none;
            border-color: var(--green-main);
            box-shadow: 0 0 0 3px rgba(45,179,74,0.15);
        }

        .btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 9px 18px;
            border-radius: var(--radius-sm);
            border: none;
            cursor: pointer;
            font-size: 13px;
            font-weight: 600;
            transition: all .2s;
            text-decoration: none;
        }
        .btn-green { background: var(--green-main); color: white; }
        .btn-green:hover { background: var(--green-dark); }
        .btn-primary { background: var(--blue-main); color: white; }
        .btn-primary:hover { background: var(--blue-dark); }
        .btn-outline { background: transparent; border: 1.5px solid var(--border); color: var(--text); }
        .btn-outline:hover { background: var(--blue-light); }

        .alert { padding: 12px 16px; border-radius: 12px; margin-bottom: 20px; font-size: 13px; }
        .alert-success { background: #d1fae5; color: #065f46; border: 1px solid #a7f3d0; }
        .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
        .alert-info { background: #dbeafe; color: #1e40af; border: 1px solid #bfdbfe; }

        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.mobile-open { transform: translateX(0); }
            .main-content { margin-left: 0; }
            .page-inner { padding: 16px; }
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
        <a href="stages.php" class="menu-item"><i class="fas fa-briefcase"></i><span>Stages disponibles</span></a>
        <a href="conventions_stage.php" class="menu-item active"><i class="fas fa-file-contract"></i><span>Conventions de stage</span></a>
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
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Conventions de stage</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars($entreprise_nom) ?></span>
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

        <div class="page-title">Conventions de stage</div>
        <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
        <div class="cv-aide"><strong>Comment ça marche ?</strong> Pour chaque étudiant qui effectue son stage chez vous, SUPNUM prépare une convention. Lisez-la, puis signez-la ici : une fois signée par SUPNUM et par vous, elle est remise à l'étudiant, qui l'imprime et la signe.</div>
        <div class="card">
            <div class="card-header"><span class="card-title">Mes conventions de stage</span></div>
            <?php if (empty($conventions)): ?><p style="color:var(--text-muted);">Aucune convention de stage pour le moment.</p><?php endif; ?>
            <?php foreach ($conventions as $c): [$lib, $cls] = $statuts[$c['statut']]; ?>
            <div class="cv-card">
                <div class="cv-head">
                    <div><strong><?= cs_ref((int)$c['id']) ?></strong> — <?= htmlspecialchars($c['etu_prenom'] . ' ' . $c['etu_nom']) ?> (<?= htmlspecialchars($c['matricule']) ?>)<br>
                        <span class="cv-meta">Stage <?= htmlspecialchars($c['type_stage']) ?> · <?= $c['date_debut'] ? $fmt($c['date_debut']) : '?' ?> → <?= $c['date_fin'] ? $fmt($c['date_fin']) : '?' ?></span></div>
                    <span class="badge <?= $cls ?>"><?= $lib ?></span>
                </div>
                <div class="cv-sg">
                    <span class="cv-chip <?= $c['sig_admin_date'] ? 'ok' : 'wait' ?>"><?= $c['sig_admin_date'] ? '✔ SUPNUM a signé' : '⏳ SUPNUM : à signer' ?></span>
                    <span class="cv-chip <?= $c['sig_ent_date'] ? 'ok' : 'wait' ?>"><?= $c['sig_ent_date'] ? '✔ Vous avez signé le ' . date('d/m/Y H:i', strtotime($c['sig_ent_date'])) : '⏳ Votre signature' ?></span>
                </div>
                <div class="cv-actions">
                    <a class="btn btn-primary btn-sm" href="convention_stage_doc.php?id=<?= (int)$c['id'] ?>" target="_blank"><i class="fas fa-print"></i> Ouvrir la convention</a>
                    <?php if ($c['sig_ent_date']): ?><a class="btn btn-primary btn-sm" href="convention_stage_doc.php?id=<?= (int)$c['id'] ?>&pdf=1" target="_blank"><i class="fas fa-file-pdf"></i> PDF</a><?php endif; ?>
                    <?php if ($c['statut'] === 'en_attente' && !$c['sig_ent_date']): ?>
                    <div class="cv-sign"><h4><i class="fas fa-signature"></i> Signer électroniquement</h4>
                        <form method="POST" enctype="multipart/form-data"><input type="hidden" name="action" value="signer"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                            <label class="chk"><input type="checkbox" name="accepte" value="1" required> J'ai lu la convention de stage et j'en accepte les termes au nom de l'entreprise.</label>
                            <input type="text" name="nom_signataire" required minlength="3" placeholder="Tapez votre nom complet" value="<?= htmlspecialchars(sp_nom_get($user_id) ?: ($c['ent_responsable'] ?? '')) ?>">
                            <?= sp_bloc_form($user_id, 'entreprise') ?>
                            <button class="btn btn-green btn-sm" type="submit"><i class="fas fa-pen-nib"></i> Signer la convention</button></form>
                    </div>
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