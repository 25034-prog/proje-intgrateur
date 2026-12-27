<?php
// ============================================================
// admin/import_projets_groupes.php — Importer des projets et des groupes depuis un fichier CSV (séparateur ;)
//   Projets : titre ; description ; domaine ; semestre (S2..S10) ; email_enseignant (plusieurs encadrants : e-mails séparés par une virgule, le principal en premier)
//   Groupes : groupe ; matricule      (une ligne par étudiant, le premier du groupe est le chef)
// Les étudiants et enseignants doivent déjà exister (page « Utilisateurs » → « Importer CSV »).
// Un projet ou un groupe refusé n'est jamais enregistré à moitié : toutes ses lignes sont vérifiées avant.
// ============================================================
session_start();
require_once '../config/database.php';
require_once '../config/niveaux.php';
require_once '../config/numero_projet.php';
require_once '../config/co_encadrants.php';
if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') { header('Location: ../login.php'); exit; }
$db = getDB();
const IPG_MIN = 6;   // taille d'un groupe : mêmes limites que pour les étudiants
const IPG_MAX = 8;
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
if (empty($_SESSION['ipg_jeton'])) $_SESSION['ipg_jeton'] = bin2hex(random_bytes(16));

/** Lignes du fichier envoyé, sans l'en-tête : [n° de ligne => colonnes]. Accepte l'UTF-8 et l'ANSI (Excel). */
function ipg_lire(int $nb_colonnes): array {
    $f = $_FILES['fichier'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) throw new Exception("Choisissez un fichier CSV.");
    if (!in_array(strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)), ['csv', 'txt'], true)) throw new Exception("Le fichier doit être au format CSV (séparateur ;).");
    $hd = fopen($f['tmp_name'], 'r');
    $lignes = [];
    for ($n = 1; ($r = fgetcsv($hd, 0, ';', '"', '')) !== false; $n++) {
        if ($n === 1 || $r === [null] || trim(implode('', $r)) === '') continue;
        $lignes[$n] = array_map(fn($v) => trim(mb_check_encoding((string)$v, 'UTF-8') ? (string)$v : mb_convert_encoding($v, 'UTF-8', 'Windows-1252')), array_pad($r, $nb_colonnes, ''));
    }
    fclose($hd);
    if (!$lignes) throw new Exception("Le fichier ne contient aucune ligne après l'en-tête.");
    return $lignes;
}

function ipg_projets(PDO $db): array {
    np_installer($db);
    $ok = 0; $refus = [];
    $ens = $db->prepare("SELECT en.id FROM enseignants en JOIN utilisateurs u ON u.id = en.utilisateur_id WHERE u.email = ?");
    $deja = $db->prepare("SELECT 1 FROM projets WHERE titre = ? AND niveau = ? AND enseignant_id = ?");
    $ajout = $db->prepare("INSERT INTO projets (enseignant_id, titre, description, domaine, niveau, statut, date_approbation) VALUES (?, ?, ?, ?, ?, 'approuve', NOW())");
    foreach (ipg_lire(5) as $n => [$titre, $desc, $domaine, $sem, $email]) {
        $sem = strtoupper($sem);
        if ($titre === '' || $desc === '') { $refus[] = "Ligne $n : titre et description obligatoires."; continue; }
        if (mb_strlen($titre) > 255 || mb_strlen($domaine) > 100) { $refus[] = "Ligne $n : titre ou domaine trop long."; continue; }
        if ($sem === 'S1' || !in_array($sem, niveaux_liste(), true)) { $refus[] = "Ligne $n : semestre « $sem » invalide (S2 à S10)."; continue; }
        $eids = []; $inconnu = $email === '' ? '' : null;
        foreach (preg_split('/\s*,\s*/', $email, -1, PREG_SPLIT_NO_EMPTY) as $m) {
            $ens->execute([$m]); $x = $ens->fetchColumn();
            if (!$x) { $inconnu = $m; break; }
            $eids[] = (int)$x;
        }
        if ($inconnu !== null || !$eids) { $refus[] = "Ligne $n : aucun enseignant avec l'e-mail « " . ($inconnu ?? $email) . " »."; continue; }
        $eid = $eids[0];
        $deja->execute([$titre, $sem, $eid]);
        if ($deja->fetchColumn()) { $refus[] = "Ligne $n : « $titre » existe déjà."; continue; }
        $ajout->execute([$eid, $titre, $desc, $domaine ?: null, $sem]);
        if (count($eids) > 1) ce_enregistrer($db, (int)$db->lastInsertId(), $eids);
        $ok++;
    }
    np_installer($db);   // donne leur numéro fixe aux nouveaux projets, dans l'ordre du fichier
    return ["$ok projet(s) importé(s) et approuvé(s).", $refus];
}

function ipg_groupes(PDO $db): array {
    $groupes = [];
    foreach (ipg_lire(2) as $n => [$nom, $mat]) $groupes[$nom][] = [$n, $mat];
    if (!$db->query("SELECT GET_LOCK('supnum_nom_equipe', 5)")->fetchColumn()) throw new Exception("Une autre création de groupe est en cours. Réessayez.");
    $ok = 0; $refus = [];
    try {
        $pris = array_fill_keys($db->query("SELECT nom FROM equipes WHERE archivee = 0")->fetchAll(PDO::FETCH_COLUMN), true);
        $etu = $db->prepare("SELECT e.id, e.niveau, (SELECT q.nom FROM membres_equipe m JOIN equipes q ON q.id = m.equipe_id AND q.archivee = 0 WHERE m.etudiant_id = e.id LIMIT 1) AS equipe
                             FROM etudiants e WHERE e.matricule = ?");
        $creer = $db->prepare("INSERT INTO equipes (nom, chef_equipe_id, statut) VALUES (?, ?, 'soumise')");
        $membre = $db->prepare("INSERT INTO membres_equipe (equipe_id, etudiant_id) VALUES (?, ?)");
        foreach ($groupes as $nom => $lignes) {
            $nom = (string)$nom; $ids = []; $niveaux = []; $pb = '';
            if ($nom === '' || mb_strlen($nom) > 100) $pb = "nom de groupe vide ou trop long";
            elseif (count($lignes) < IPG_MIN || count($lignes) > IPG_MAX) $pb = count($lignes) . " étudiant(s), il en faut " . IPG_MIN . " à " . IPG_MAX;
            else foreach ($lignes as [$n, $mat]) {
                $etu->execute([$mat]); $e = $etu->fetch(PDO::FETCH_ASSOC);
                if (!$e) $pb = "matricule « $mat » introuvable (ligne $n)";
                elseif ($e['equipe'] !== null) $pb = "l'étudiant $mat est déjà dans le groupe {$e['equipe']}";
                elseif (isset($ids[$e['id']])) $pb = "matricule $mat en double (ligne $n)";
                if ($pb) break;
                $ids[$e['id']] = true; $niveaux[$e['niveau']] = true;
            }
            if (!$pb && count($niveaux) > 1) $pb = "les étudiants ne sont pas tous du même semestre (" . implode(', ', array_keys($niveaux)) . ")";
            if ($pb) { $refus[] = "Groupe « $nom » : $pb."; continue; }
            $final = $nom;
            if (isset($pris[$final])) {   // nom déjà pris par un groupe actif : premier Gn libre
                for ($k = 1; isset($pris["G$k"]) || isset($groupes["G$k"]); $k++);
                $final = "G$k";
                $refus[] = "Groupe « $nom » : ce nom existe déjà, groupe créé sous le nom « $final ».";
            }
            $chef = array_key_first($ids);
            $creer->execute([$final, $chef]);
            $gid = (int)$db->lastInsertId();
            foreach (array_keys($ids) as $id) $membre->execute([$gid, $id]);
            $pris[$final] = true; $ok++;
        }
    } finally {
        $db->query("SELECT RELEASE_LOCK('supnum_nom_equipe')")->fetchColumn();
    }
    return ["$ok groupe(s) créé(s).", $refus];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $r = ['', []];
    try {
        if (!hash_equals($_SESSION['ipg_jeton'], (string)($_POST['jeton'] ?? ''))) throw new Exception("Session expirée ou fichier trop volumineux. Rechargez la page et réessayez.");
        $r = ($_POST['action'] ?? '') === 'groupes' ? ipg_groupes($db) : ipg_projets($db);
    } catch (Throwable $e) { $r = ['', [msg_erreur($e)]]; }
    $_SESSION['ipg_flash'] = $r;
    header('Location: import_projets_groupes.php'); exit;
}
[$message, $remarques] = $_SESSION['ipg_flash'] ?? ['', []];
unset($_SESSION['ipg_flash']);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Importer projets et groupes — Administration</title>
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
        .badge-info { background:#dbeafe; color:#1e40af; }
        .btn { display:inline-flex; align-items:center; gap:5px; padding:6px 14px; border-radius:var(--radius-sm); border:none; cursor:pointer; font-size:12px; font-weight:600; transition:all .2s; text-decoration:none; }
        .btn-primary { background:var(--blue-main); color:white; }
        .btn-primary:hover { background:var(--blue-dark); }
        .col-num { text-align:center; width:50px; font-weight:600; color:var(--text-muted); }
        @media (max-width:768px) { .sidebar { transform:translateX(-100%); } .sidebar.mobile-open { transform:translateX(0); } .main-content { margin-left:0; } .page-inner { padding:16px; } .modif-form { flex-direction:column; align-items:stretch; } }
        /* Propre à cette page */
        .ipg-grille { display:grid; grid-template-columns:repeat(auto-fit,minmax(300px,1fr)); gap:18px; }
        .ipg-ok, .ipg-pb { padding:12px 16px; border-radius:12px; margin-bottom:16px; font-size:14px; }
        .ipg-ok { background:#d1fae5; color:#065f46; }
        .ipg-pb { background:#fef3c7; color:#92400e; max-height:260px; overflow:auto; }
        .ipg-pb li { margin-left:18px; }
        .ipg-aide { font-size:14px; line-height:1.6; margin-bottom:12px; }
        .ipg-code { display:block; padding:10px 12px; margin-bottom:14px; border-radius:8px; background:var(--bg); border:1px solid var(--border); font-size:13px; overflow-x:auto; white-space:pre; }
        .ipg-form { display:flex; gap:10px; flex-wrap:wrap; align-items:center; }
        .ipg-form input[type=file] { max-width:100%; }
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
            <div class="profile-name"><?= $h($_SESSION['user_nom'] ?? 'Admin') ?></div>
            <div class="profile-role">Administrateur</div>
        </div>
    </div>
    <?php require_once __DIR__ . '/../config/admin_menu.php'; admin_menu('import_projets_groupes.php', []); ?>
</div>
<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Importer projets et groupes</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info"><span><?= $h($_SESSION['user_nom'] ?? 'Admin') ?></span></div>
        </div>
    </nav>
    <div class="page-inner">
        <div class="page-title">Importer des projets et des groupes</div>
        <?php if ($message): ?><div class="ipg-ok"><?= $h($message) ?></div><?php endif; ?>
        <?php if ($remarques): ?><div class="ipg-pb"><ul><?php foreach ($remarques as $x) echo '<li>' . $h($x) . '</li>'; ?></ul></div><?php endif; ?>
        <div class="ipg-grille">
        <?php foreach ([
            ['projets', '1. Projets', "Les projets sont approuvés directement et reçoivent leur numéro fixe. L'enseignant doit déjà avoir un compte. Plusieurs encadrants : séparez leurs e-mails par une virgule, le principal en premier.",
             "titre;description;domaine;semestre;email_enseignant\nGestion des absences;Suivi des présences;Web;S4;prof@exemple.mr"],
            ['groupes', '2. Groupes', "Une ligne par étudiant, le premier est le chef. Un groupe a " . IPG_MIN . " à " . IPG_MAX . " étudiants du même semestre, qui ont déjà un compte.",
             "groupe;matricule\nG1;25001\nG1;25002"],
        ] as [$action, $titre, $aide, $exemple]): ?>
            <div class="card">
                <div class="card-header"><span class="card-title"><?= $h($titre) ?></span></div>
                <p class="ipg-aide"><?= $h($aide) ?> Première ligne : les titres des colonnes. Semestres du master : S7 à S10.</p>
                <code class="ipg-code"><?= $h($exemple) ?></code>
                <form method="POST" enctype="multipart/form-data" class="ipg-form">
                    <input type="hidden" name="jeton" value="<?= $h($_SESSION['ipg_jeton']) ?>">
                    <input type="hidden" name="action" value="<?= $action ?>">
                    <input type="file" name="fichier" accept=".csv,.txt" required aria-label="Fichier CSV des <?= $action ?>">
                    <button type="submit" class="btn btn-primary"><i class="fas fa-upload"></i> Importer les <?= $action ?></button>
                </form>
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
