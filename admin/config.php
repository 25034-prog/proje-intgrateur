<?php
session_start();
require_once '../config/database.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
$message = '';
$error = '';

require_once __DIR__ . '/../config/niveaux.php';
$semestres = niveaux_liste();
$dates = [];
foreach ($semestres as $sem) {
    $stmt = $db->prepare("SELECT valeur FROM config WHERE cle = ?");
    $stmt->execute(['date_cloture_modifications_' . $sem]);
    $row = $stmt->fetch();
    $dates[$sem] = $row['valeur'] ?? date('Y-m-d H:i:s', strtotime('+30 days'));
}

// Période de collecte des déclarations de stage (S4 / S6)
require_once __DIR__ . '/../config/collecte_stage.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['enregistrer_collecte'])) {
    $erreurs = [];
    foreach (array_keys(cs_types()) as $t) {   // on vérifie tout avant d'enregistrer quoi que ce soit
        $e = cs_verifier($_POST['collecte_debut_' . $t] ?? '', $_POST['collecte_fin_' . $t] ?? '', $t);
        if ($e) $erreurs[] = $e;
    }
    if (!$erreurs) foreach (array_keys(cs_types()) as $t) cs_enregistrer($db, $t, $_POST['collecte_debut_' . $t] ?? '', $_POST['collecte_fin_' . $t] ?? '');
    if ($erreurs) $error = implode(' ', $erreurs); else $message = "Périodes de déclaration des stages enregistrées.";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['enregistrer'])) {
    try {
        $db->beginTransaction();
        foreach ($semestres as $sem) {
            $date = trim($_POST['date_' . $sem] ?? '');
            if (!empty($date)) {
                $dt = DateTime::createFromFormat('Y-m-d\TH:i', $date);
                if (!$dt) {
                    throw new Exception("Format de date invalide pour le semestre $sem.");
                }
                $date_sql = $dt->format('Y-m-d H:i:s');
               $stmt = $db->prepare("INSERT INTO config (cle, valeur) VALUES (?, ?)
                         ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)
                ");
$stmt->execute(['date_cloture_modifications_' . $sem, $date_sql]);
            }
        }
        $db->commit();
        $message = "Dates de clôture mises à jour avec succès.";
        foreach ($semestres as $sem) {
            $stmt = $db->prepare("SELECT valeur FROM config WHERE cle = ?");
            $stmt->execute(['date_cloture_modifications_' . $sem]);
            $row = $stmt->fetch();
            $dates[$sem] = $row['valeur'] ?? date('Y-m-d H:i:s', strtotime('+30 days'));
        }
    } catch (Exception $e) {
        $db->rollBack();
        $error = "Erreur : " . msg_erreur($e);
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Paramètres — Administration</title>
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
        .navbar {
            position: sticky; top: 0; z-index: 999;
            background: var(--blue-dark);
            border-bottom: 3px solid var(--green-main);
            padding: 0 24px; height: 60px;
            display: flex; align-items: center; justify-content: space-between;
        }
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

        .form-group { margin-bottom: 14px; }
        .form-group label { display: block; margin-bottom: 5px; font-size: 14px; font-weight: 600; color: var(--text-sec); }
        .form-group input[type="datetime-local"] {
            width: 100%;
            padding: 10px 12px;
            border: 2px solid var(--border);
            border-radius: var(--radius-sm);
            background: var(--bg);
            color: var(--text);
            font-family: inherit;
            font-size: 14px;
            transition: border-color 0.3s, box-shadow 0.3s;
        }
        .form-group input:focus {
            outline: none;
            border-color: var(--green-main);
            box-shadow: 0 0 0 3px rgba(45,179,74,0.15);
        }

        .btn { display: inline-flex; align-items: center; gap: 5px; padding: 6px 14px; border-radius: var(--radius-sm); border: none; cursor: pointer; font-size: 12px; font-weight: 600; transition: all .2s; text-decoration: none; }
        .btn-green { background: var(--green-main); color: white; }
        .btn-green:hover { background: var(--green-dark); }

        .alert { padding: 12px 16px; border-radius: 12px; margin-bottom: 20px; font-size: 13px; }
        .alert-success { background: #d1fae5; color: #065f46; border: 1px solid #a7f3d0; }
        .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }

        .semestre-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 20px; }
        .semestre-item { background: var(--bg); padding: 15px; border-radius: var(--radius-sm); border: 1px solid var(--border); }
        .semestre-item .semestre-label { font-size: 16px; font-weight: 700; color: var(--text); margin-bottom: 10px; display: flex; align-items: center; gap: 8px; }
        .semestre-item .semestre-label i { color: var(--blue-main); }

        @media (max-width: 768px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.mobile-open { transform: translateX(0); }
            .main-content { margin-left: 0; }
            .page-inner { padding: 16px; }
            .semestre-grid { grid-template-columns: 1fr; }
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
    <?php require_once __DIR__ . '/../config/admin_menu.php'; admin_menu('config.php', []); ?>
</div>

<!-- ===== MAIN CONTENT ===== -->
<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Paramètres</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
        <div class="page-title"><i class="fas fa-cog"></i> Paramètres</div>

        <?php if ($message): ?><div class="alert alert-success"><?= $message ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <div class="card">
            <div class="card-header">
                <span class="card-title"><i class="fas fa-calendar-alt"></i> Dates de clôture des modifications par semestre</span>
            </div>
            <form method="POST">
                <div class="semestre-grid">
                    <?php foreach ($semestres as $sem): ?>
                    <div class="semestre-item">
                        <div class="semestre-label">
                            <i class="fas fa-graduation-cap"></i> Semestre <?= $sem ?>
                        </div>
                        <div class="form-group">
                            <label for="date_<?= $sem ?>">Date de clôture</label>
                            <input type="datetime-local" id="date_<?= $sem ?>" name="date_<?= $sem ?>" value="<?= date('Y-m-d\TH:i', strtotime($dates[$sem])) ?>">
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <div style="margin-top:20px;">
                    <button type="submit" name="enregistrer" class="btn btn-green"><i class="fas fa-save"></i> Enregistrer les dates</button>
                </div>
            </form>
        </div>

        <div class="card" style="margin-top:20px;">
            <div class="card-header">
                <span class="card-title"><i class="fas fa-briefcase"></i> Période de déclaration des stages</span>
            </div>
            <p style="font-size:13px;color:var(--text-muted);margin-bottom:14px;">Les étudiants ne peuvent déclarer leur stage (recherche, stage trouvé) que pendant cette période. Le rattrapage S4 suit la période S4. Laissez une date vide pour ne pas fixer de limite.</p>
            <form method="POST">
                <div class="semestre-grid">
                    <?php foreach (cs_types() as $t => $lib): $p = cs_periode($db, $t); $et = cs_etat($db, $t); ?>
                    <div class="semestre-item">
                        <div class="semestre-label"><i class="fas fa-briefcase"></i> <?= $lib ?>
                            <?= $et === 'ouverte' ? '<span style="margin-left:auto;font-size:11px;padding:2px 8px;border-radius:20px;background:#dcfce7;color:#166534;">Ouverte</span>' : ($et === 'pas_encore' ? '<span style="margin-left:auto;font-size:11px;padding:2px 8px;border-radius:20px;background:#fef3c7;color:#92400e;">Pas encore ouverte</span>' : '<span style="margin-left:auto;font-size:11px;padding:2px 8px;border-radius:20px;background:#fee2e2;color:#991b1b;">Close</span>') ?></div>
                        <div class="form-group">
                            <label for="collecte_debut_<?= $t ?>">Ouverture</label>
                            <input type="datetime-local" id="collecte_debut_<?= $t ?>" name="collecte_debut_<?= $t ?>" value="<?= $p['debut'] ? date('Y-m-d\TH:i', strtotime($p['debut'])) : '' ?>">
                        </div>
                        <div class="form-group">
                            <label for="collecte_fin_<?= $t ?>">Clôture</label>
                            <input type="datetime-local" id="collecte_fin_<?= $t ?>" name="collecte_fin_<?= $t ?>" value="<?= $p['fin'] ? date('Y-m-d\TH:i', strtotime($p['fin'])) : '' ?>">
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <div style="margin-top:20px;">
                    <button type="submit" name="enregistrer_collecte" class="btn btn-green"><i class="fas fa-save"></i> Enregistrer les périodes</button>
                </div>
            </form>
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