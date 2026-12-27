<?php
session_start();
require_once '../config/database.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') {
    header('Location: ../login.php');
    exit;
}

$message = '';
$error = '';
$db = getDB();
require_once '../config/moyenne_reference.php';
mr_installer($db);
require_once '../config/niveau_utilisateur.php';

// Lecture d'une moyenne : vide => null ; accepte la virgule ; doit être entre 0 et 20
function lire_moyenne($v) {
    $v = trim((string)$v);
    if ($v === '') return null;
    $v = str_replace(',', '.', $v);
    return is_numeric($v) ? (float)$v : false;
}

// === AJOUT MANUEL D'UNE MOYENNE ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'ajouter_manuel') {
    $matricule = trim($_POST['matricule'] ?? '');
    $moyenne = lire_moyenne($_POST['moyenne'] ?? '');
    $moyenne2 = lire_moyenne($_POST['moyenne2'] ?? '');

    if (!preg_match('/^\d{5}$/', $matricule)) {
        $error = "Le matricule doit contenir exactement 5 chiffres (ex : 25069).";
    } elseif ($moyenne === null || $moyenne === false || $moyenne < 0 || $moyenne > 20 || $moyenne2 === false || $moyenne2 < 0 || $moyenne2 > 20) {
        $error = "Saisissez une moyenne valide (nombre entre 0 et 20).";
    } else {
        $stmt = $db->prepare("SELECT id, niveau FROM etudiants WHERE matricule = ?");
        $stmt->execute([$matricule]);
        $etudiant = $stmt->fetch();
        if ($etudiant) {
            $err = mr_enregistrer($db, $etudiant, $moyenne, $moyenne2);
            if ($err === '') $message = "✅ Moyenne mise à jour pour le matricule $matricule.";
            else $error = "Matricule $matricule : $err.";
        } else {
            $error = "❌ Aucun étudiant trouvé avec le matricule $matricule.";
        }
    }
}

// === IMPORTATION CSV (remplace l'importation Excel) ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['fichier'])) {
    $file = $_FILES['fichier']['tmp_name'];
    $extension = pathinfo($_FILES['fichier']['name'], PATHINFO_EXTENSION);
    
    if (!in_array(strtolower($extension), ['csv', 'txt'])) {
        $error = "Veuillez télécharger un fichier CSV (séparateur ;)";
    } else {
        try {
            $handle = fopen($file, 'r');
            if (!$handle) throw new Exception("Impossible d'ouvrir le fichier.");

            // Lire l'en-tête (on l'ignore)
            $header = fgetcsv($handle, 0, ';');
            if ($header === false) throw new Exception("Fichier vide ou invalide.");

            $db->beginTransaction();
            $compteur = 0;
            $erreurs = [];

            while (($row = fgetcsv($handle, 0, ';')) !== false) {
                if (count($row) < 2) continue;
                $matricule = trim($row[0] ?? '');
                $moyenne = lire_moyenne($row[1] ?? '');
                $moyenne2 = lire_moyenne($row[2] ?? '');

                if (!preg_match('/^\d{5}$/', $matricule)) {
                    $erreurs[] = "Ligne ignorée : matricule « $matricule » invalide (5 chiffres attendus).";
                    continue;
                }
                if ($moyenne === null || $moyenne === false || $moyenne < 0 || $moyenne > 20 || $moyenne2 === false || $moyenne2 < 0 || $moyenne2 > 20) {
                    $erreurs[] = "Matricule $matricule : moyenne invalide, ignoré.";
                    continue;
                }

                $stmt = $db->prepare("SELECT id, niveau FROM etudiants WHERE matricule = ?");
                $stmt->execute([$matricule]);
                $etudiant = $stmt->fetch();
                if ($etudiant) {
                    $err = mr_enregistrer($db, $etudiant, $moyenne, $moyenne2);
                    if ($err === '') $compteur++;
                    else $erreurs[] = "Matricule $matricule : $err, ignoré.";
                } else {
                    $erreurs[] = "Matricule $matricule non trouvé, ignoré.";
                }
            }
            fclose($handle);
            $db->commit();

            $message = "Importation réussie : $compteur étudiants mis à jour avec leur moyenne.";
            if (!empty($erreurs)) {
                $message .= " — Erreurs : " . implode(' ; ', array_slice($erreurs, 0, 5));
            }

        } catch (Exception $e) {
            $db->rollBack();
            $error = "Erreur lors de l'importation : " . msg_erreur($e);
        }
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Importation des moyennes</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* ===== STYLES (inchangés) ===== */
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
        .page-title { font-size:22px; font-weight:700; color:var(--text); margin-bottom:22px; }
        .card { background:var(--surface); border:1px solid var(--border); border-radius:var(--radius); padding:20px; margin-bottom:18px; }
        .card-header { display:flex; justify-content:space-between; align-items:center; margin-bottom:16px; padding-bottom:12px; border-bottom:2px solid var(--border); }
        .card-title { font-size:16px; font-weight:700; color:var(--text); }
        .btn { display:inline-flex; align-items:center; gap:6px; padding:9px 18px; border-radius:var(--radius-sm); border:none; cursor:pointer; font-size:13px; font-weight:600; transition:all .2s; text-decoration:none; }
        .btn-green { background:var(--green-main); color:white; }
        .btn-green:hover { background:var(--green-dark); }
        .btn-primary { background:var(--blue-main); color:white; }
        .btn-primary:hover { background:var(--blue-dark); }
        .alert { padding:12px 16px; border-radius:12px; margin-bottom:20px; font-size:13px; }
        .alert-success { background:#d1fae5; color:#065f46; border:1px solid #a7f3d0; }
        .alert-error { background:#fee2e2; color:#991b1b; border:1px solid #fecaca; }
        .file-upload { border:2px dashed var(--border); padding:30px; text-align:center; border-radius:var(--radius-sm); background:var(--bg); }
        .file-upload input[type="file"] { margin:10px 0; }
        .form-manuel { display:flex; gap:15px; flex-wrap:wrap; align-items:flex-end; margin-top:15px; }
        .form-manuel .form-group { flex:1; min-width:150px; }
        .form-manuel label { display:block; font-size:13px; font-weight:600; color:var(--text-sec); margin-bottom:5px; }
        .form-manuel input { width:100%; padding:8px 12px; border:1.5px solid var(--border); border-radius:var(--radius-sm); background:var(--bg); color:var(--text); font-size:14px; }
        .form-manuel input:focus { outline:none; border-color:var(--green-main); }
        @media (max-width:768px) { .sidebar { transform:translateX(-100%); } .sidebar.mobile-open { transform:translateX(0); } .main-content { margin-left:0; } .page-inner { padding:16px; } }
    </style>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="../assets/responsive.css">
    <link rel="stylesheet" href="../assets/theme.css">
<link rel="manifest" href="../manifest.json">
<meta name="theme-color" content="#0d2461">
<link rel="icon" type="image/png" href="../assets/icons/favicon-32.png">
<link rel="apple-touch-icon" href="../assets/icons/apple-touch-icon.png">
<script src="../assets/pwa.js" defer></script>
</head>
<body>
    <!-- SIDEBAR (inchangée) -->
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
        <?php require_once __DIR__ . '/../config/admin_menu.php'; admin_menu('import_moyennes.php', []); ?>
    </div>

    <div class="main-content" id="mainContent">
        <nav class="navbar">
            <div class="navbar-left">
                <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
                <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Importer moyennes</span></div></div>
            </div>
            <div class="navbar-right">
                <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
                <div class="user-info">
                    <span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></span>
                </div>
            </div>
        </nav>

        <div class="page-inner">
            <div class="page-title">Importation des moyennes</div>
            <?php if ($message): ?>
                <div class="alert alert-success"><?= htmlspecialchars($message) ?></div>
            <?php endif; ?>
            <?php if ($error): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <!-- Ajout manuel -->
            <div class="card">
                <div class="card-header"><span class="card-title"><i class="fas fa-plus-circle"></i> Ajouter / modifier manuellement</span></div>
                <form method="POST" class="form-manuel">
                    <input type="hidden" name="action" value="ajouter_manuel">
                    <div class="form-group">
                        <label>Matricule</label>
                        <input type="text" name="matricule" placeholder="Ex: 25069" maxlength="5" minlength="5" pattern="[0-9]{5}" inputmode="numeric" title="5 chiffres" required>
                    </div>
                    <div class="form-group">
                        <label>Moyenne</label>
                        <input type="number" name="moyenne" step="0.01" min="0" max="20" placeholder="Ex: 14.5" required>
                    </div>
                    <div class="form-group">
                        <label>Deuxième moyenne (S4, S5, master S4)</label>
                        <input type="number" name="moyenne2" step="0.01" min="0" max="20" placeholder="Ex: 13">
                    </div>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Enregistrer</button>
                </form>
                <p style="font-size:12px;color:var(--text-muted);margin-top:10px;">Moyennes à saisir selon le semestre actuel : <?= htmlspecialchars(implode(' · ', array_map(fn($s) => nu_libelle($s) . ' : ' . mr_libelle($s), array_diff(array_keys(mr_regles()), ['M2'])))) ?>. Quand il y en a deux, la plateforme enregistre (première + deuxième) / 2. Pas de moyenne en S1 et S6 : pas de projet dans ces semestres.</p>
            </div>

            <!-- Importation CSV -->
            <div class="card">
                <div class="card-header"><span class="card-title"><i class="fas fa-file-csv"></i> Importer depuis un fichier CSV</span></div>
                <p>Téléchargez un fichier CSV (séparateur <strong>;</strong>) avec ces colonnes dans l'ordre (la première ligne est l'en-tête) :</p>
                <ul style="margin:10px 0 20px 20px;color:var(--text-sec);">
                    <li><strong>Matricule</strong> — 5 chiffres (ex : 25069)</li>
                    <li><strong>Moyenne</strong> (ex : 14.5)</li>
                    <li><strong>Deuxième moyenne</strong> — seulement pour S4, S5 et le S4 de master (ex : 13)</li>
                </ul>
                <div class="file-upload">
                    <form method="POST" enctype="multipart/form-data">
                        <i class="fas fa-file-csv" style="font-size:48px;color:var(--green-main);"></i>
                        <p><input type="file" name="fichier" accept=".csv" required></p>
                        <button type="submit" class="btn btn-green"><i class="fas fa-upload"></i> Importer</button>
                    </form>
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