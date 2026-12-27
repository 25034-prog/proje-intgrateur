<?php
session_start();
require_once '../config/database.php';
require_once '../config/attribution.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
$message = '';
$error = '';
$attributions = [];

// === MODIFICATION MANUELLE D'UN PROJET ATTRIBUÉ ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'modifier_attribution') {
    $equipe_id = intval($_POST['equipe_id']);
    $nouveau_projet_id = intval($_POST['nouveau_projet_id']);

    $stmt = $db->prepare("SELECT id FROM projets WHERE id = ? AND statut = 'approuve'");
    $stmt->execute([$nouveau_projet_id]);
    if ($stmt->fetch()) {
        $stmt = $db->prepare("SELECT id FROM equipes WHERE projet_id = ? AND id != ? AND archivee = 0");
        $stmt->execute([$nouveau_projet_id, $equipe_id]);
        if ($stmt->fetch()) {
            $error = "❌ Ce projet est déjà attribué à une autre équipe.";
        } else {
            $stmt = $db->prepare("SELECT projet_id FROM equipes WHERE id = ?");
            $stmt->execute([$equipe_id]);
            $ancien = $stmt->fetch();
            $ancien_projet_id = $ancien['projet_id'] ?? null;

            $stmt = $db->prepare("UPDATE equipes SET projet_id = ? WHERE id = ?");
            $stmt->execute([$nouveau_projet_id, $equipe_id]);

            // Mettre à jour la demande acceptée (si elle existe)
            $cols = $db->query("SHOW COLUMNS FROM demandes_projet")->fetchAll(PDO::FETCH_COLUMN);
            $eq_col = in_array('équipe_id', $cols) ? 'équipe_id' : (in_array('equipe_id', $cols) ? 'equipe_id' : null);
            $priorite_col = in_array('priorité', $cols) ? 'priorité' : (in_array('priorite', $cols) ? 'priorite' : null);
            $statut_col = 'statut';

            if ($eq_col && $priorite_col) {
                $stmt = $db->prepare("SELECT id FROM demandes_projet WHERE `$eq_col` = ? AND `$statut_col` = 'acceptée' ORDER BY `$priorite_col` ASC LIMIT 1");
                $stmt->execute([$equipe_id]);
                $demande = $stmt->fetch();
                if ($demande) {
                    $stmt = $db->prepare("UPDATE demandes_projet SET projet_id = ? WHERE id = ?");
                    $stmt->execute([$nouveau_projet_id, $demande['id']]);
                }
            }

            $stmt = $db->prepare("INSERT INTO historique_changements_projets (equipe_id, ancien_projet_id, nouveau_projet_id, effectue_par, utilisateur_id) VALUES (?, ?, ?, 'admin_modification', ?)");
            $stmt->execute([$equipe_id, $ancien_projet_id, $nouveau_projet_id, $_SESSION['user_id']]);

            $message = "✅ Projet du groupe modifié avec succès !";
        }
    } else {
        $error = "Projet invalide ou non approuvé.";
    }
}

// === ATTRIBUTION AUTOMATIQUE ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['attribuer'])) {
    // Détecter les noms de colonnes dans la table demandes_projet
    $cols = $db->query("SHOW COLUMNS FROM demandes_projet")->fetchAll(PDO::FETCH_COLUMN);
    
    // Priorité à la colonne 'équipe_id' (avec accent) si elle existe, sinon 'equipe_id'
    $eq_col = in_array('équipe_id', $cols) ? 'équipe_id' : (in_array('equipe_id', $cols) ? 'equipe_id' : null);
    $etudiant_col = in_array('etudiant_id', $cols) ? 'etudiant_id' : null;
    $priorite_col = in_array('priorité', $cols) ? 'priorité' : (in_array('priorite', $cols) ? 'priorite' : null);

    if ((!$eq_col && !$etudiant_col) || !$priorite_col) {
        $error = "❌ La table demandes_projet ne contient pas les colonnes nécessaires (équipe_id/etudiant_id et priorité/priorite).";
    } else {
        // Tous les membres de chaque groupe sont parcourus : meilleure moyenne (bac ou semestre) = moyenne du groupe.
        // Classement : meilleure moyenne d'abord ; égalité -> on compare la moyenne suivante.
        $groupes = attr_classer_groupes($db);

        if (empty($groupes)) {
            $error = "Aucun groupe valide (≥ 6 membres) trouvé.";
        } else {
            // Projets libres (approuvés et non attribués)
            $projets_attribues = $db->query("SELECT projet_id FROM equipes WHERE projet_id IS NOT NULL AND archivee = 0")->fetchAll(PDO::FETCH_COLUMN);
            $projets_libres = $db->query("SELECT id FROM projets WHERE statut = 'approuve' AND id NOT IN (" . (empty($projets_attribues) ? '0' : implode(',', $projets_attribues)) . ") ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);

            if (empty($projets_libres)) {
                $error = "Aucun projet libre disponible pour attribution.";
            } else {
                $db->beginTransaction();

                try {
                    foreach ($groupes as $g) {
                        $chef_id = $g['chef_equipe_id'];
                        $equipe_id = $g['equipe_id'];

                        // Récupérer les vœux en utilisant la colonne appropriée (priorité à équipe_id)
                        $voeux = [];
                        if ($eq_col) {
                            // Utiliser la colonne équipe_id (avec ou sans accent)
                            $stmt = $db->prepare("SELECT projet_id FROM demandes_projet WHERE `$eq_col` = ? ORDER BY `$priorite_col` ASC");
                            $stmt->execute([$equipe_id]);
                            $voeux = $stmt->fetchAll(PDO::FETCH_COLUMN);
                        } elseif ($etudiant_col) {
                            // Utiliser la colonne etudiant_id
                            $stmt = $db->prepare("SELECT projet_id FROM demandes_projet WHERE `$etudiant_col` = ? ORDER BY `$priorite_col` ASC");
                            $stmt->execute([$chef_id]);
                            $voeux = $stmt->fetchAll(PDO::FETCH_COLUMN);
                        }

                        // Si aucun vœu, on passe
                        if (empty($voeux)) {
                            $attributions[] = [
                                'groupe' => $g['nom'],
                                'projet_id' => null,
                                'moyenne_chef' => $g['moyenne_chef'],
                                'message' => 'Aucun vœu enregistré pour ce groupe.'
                            ];
                            continue;
                        }

                        // Algorithme d'attribution (premier vœu disponible)
                        $attribue = false;
                        foreach ($voeux as $projet_id) {
                            if (in_array($projet_id, $projets_libres)) {
                                // Attribution et mise à jour des statuts
                                if ($eq_col) {
                                    // Mise à jour avec équipe_id
                                    $stmt = $db->prepare("UPDATE demandes_projet SET statut = 'acceptée', date_reponse = NOW() WHERE `$eq_col` = ? AND projet_id = ?");
                                    $stmt->execute([$equipe_id, $projet_id]);
                                    $stmt = $db->prepare("UPDATE demandes_projet SET statut = 'refusée' WHERE `$eq_col` = ? AND projet_id != ?");
                                    $stmt->execute([$equipe_id, $projet_id]);
                                } elseif ($etudiant_col) {
                                    $stmt = $db->prepare("UPDATE demandes_projet SET statut = 'acceptée', date_reponse = NOW() WHERE `$etudiant_col` = ? AND projet_id = ?");
                                    $stmt->execute([$chef_id, $projet_id]);
                                    $stmt = $db->prepare("UPDATE demandes_projet SET statut = 'refusée' WHERE `$etudiant_col` = ? AND projet_id != ?");
                                    $stmt->execute([$chef_id, $projet_id]);
                                }

                                $stmt = $db->prepare("UPDATE equipes SET projet_id = ? WHERE id = ?");
                                $stmt->execute([$projet_id, $equipe_id]);

                                // Retirer le projet de la liste des libres
                                $projets_libres = array_diff($projets_libres, [$projet_id]);

                                $attributions[] = [
                                    'groupe' => $g['nom'],
                                    'projet_id' => $projet_id,
                                    'moyenne_chef' => $g['moyenne_chef'],
                                    'priorite_utilisee' => array_search($projet_id, $voeux) + 1
                                ];
                                $attribue = true;
                                break;
                            }
                        }

                        if (!$attribue) {
                            $attributions[] = [
                                'groupe' => $g['nom'],
                                'projet_id' => null,
                                'moyenne_chef' => $g['moyenne_chef'],
                                'message' => 'Tous les vœux sont déjà pris.'
                            ];
                        }
                    }

                    $db->commit();
                    $nbAttribues = count(array_filter($attributions, fn($a) => isset($a['projet_id']) && $a['projet_id'] !== null));
                    $message = "✅ Attribution terminée. $nbAttribues groupes ont reçu un projet.";

                } catch (Exception $e) {
                    $db->rollBack();
                    $error = "Erreur : " . msg_erreur($e);
                }
            }
        }
    }
}

// === RÉCUPÉRATION DES GROUPES AVEC LEUR PROJET ===
$groupes_avec_projet = $db->query("
    SELECT e.id, e.nom, e.projet_id, p.titre as projet_titre
    FROM equipes e
    LEFT JOIN projets p ON e.projet_id = p.id
    WHERE e.projet_id IS NOT NULL AND e.archivee = 0
    ORDER BY e.nom
")->fetchAll();

$projets_approuves = $db->query("SELECT id, titre FROM projets WHERE statut = 'approuve' ORDER BY titre")->fetchAll();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Attribution des projets</title>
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
        .btn-danger { background:#ef4444; color:white; }
        .btn-danger:hover { background:#dc2626; }
        .btn-warning { background:#f59e0b; color:white; }
        .btn-warning:hover { background:#d97706; }
        .btn-sm { padding:4px 10px; font-size:11px; }
        .alert { padding:12px 16px; border-radius:12px; margin-bottom:20px; font-size:13px; }
        .alert-success { background:#d1fae5; color:#065f46; border:1px solid #a7f3d0; }
        .alert-error { background:#fee2e2; color:#991b1b; border:1px solid #fecaca; }
        .table-attrib { width:100%; border-collapse:collapse; }
        .table-attrib th { background:var(--blue-main); color:white; padding:10px; text-align:left; }
        .table-attrib td { padding:10px; border-bottom:1px solid var(--border); vertical-align:middle; }
        .badge { display:inline-block; padding:3px 10px; border-radius:20px; font-size:11px; font-weight:600; }
        .badge-success { background:#d1fae5; color:#065f46; }
        .badge-danger { background:#fee2e2; color:#991b1b; }
        .badge-warning { background:#fef3c7; color:#92400e; }
        .badge-info { background:#dbeafe; color:#1e40af; }
        .mt-20 { margin-top:20px; }
        .form-modif { display:flex; gap:10px; flex-wrap:wrap; align-items:center; }
        .form-modif select { padding:4px 8px; border:1.5px solid var(--border); border-radius:var(--radius-sm); background:var(--bg); color:var(--text); }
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
        <?php require_once __DIR__ . '/../config/admin_menu.php'; admin_menu('attribuer_projets.php', []); ?>
    </div>

    <div class="main-content" id="mainContent">
        <nav class="navbar">
            <div class="navbar-left">
                <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
                <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Attribution des projets</span></div></div>
            </div>
            <div class="navbar-right">
                <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
                <div class="user-info">
                    <span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></span>
                </div>
            </div>
        </nav>

        <div class="page-inner">
            <div class="page-title">Attribution automatique des projets</div>
            <?php if ($message): ?>
                <div class="alert alert-success"><?= htmlspecialchars($message) ?></div>
            <?php endif; ?>
            <?php if ($error): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <div class="card">
                <p>Cette opération attribue les projets aux groupes ayant au moins 6 membres, en fonction de la <strong>meilleure moyenne du groupe</strong> : tous les membres sont parcourus (moyenne de semestre si elle existe, sinon moyenne de bac) et le meilleur devient le chef. Quand plusieurs groupes veulent le même projet, il revient à celui qui a la meilleure moyenne ; en cas d'égalité, on compare la moyenne suivante. Chaque groupe reçoit son premier vœu encore disponible.</p>
                <p>Un projet ne peut être attribué qu'à un seul groupe. Si un projet est déjà pris, le groupe passe à son vœu suivant.</p>
                <form method="POST">
                    <button type="submit" name="attribuer" class="btn btn-green"><i class="fas fa-rocket"></i> Lancer l'attribution</button>
                </form>
            </div>

            <?php if (!empty($attributions)): ?>
                <div class="card">
                    <div class="card-header"><span class="card-title">Résultats de l'attribution</span></div>
                    <table class="table-attrib">
                        <thead>
                            <tr><th>Groupe</th><th>Meilleure moyenne du groupe</th><th>Projet attribué</th><th>Priorité utilisée</th><th>Statut</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($attributions as $a): ?>
                                <tr>
                                    <td><?= htmlspecialchars($a['groupe']) ?></td>
                                    <td><?= number_format($a['moyenne_chef'], 2) ?></td>
                                    <td>
                                        <?php if (isset($a['projet_id']) && $a['projet_id']): 
                                            $stmt = $db->prepare("SELECT titre FROM projets WHERE id = ?");
                                            $stmt->execute([$a['projet_id']]);
                                            $proj = $stmt->fetch();
                                            echo htmlspecialchars($proj['titre'] ?? 'Projet #'.$a['projet_id']);
                                        else: ?>
                                            <span class="badge badge-warning">Aucun</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= $a['priorite_utilisee'] ?? '—' ?></td>
                                    <td>
                                        <?php if (isset($a['message'])): ?>
                                            <span class="badge badge-danger"><?= htmlspecialchars($a['message']) ?></span>
                                        <?php else: ?>
                                            <span class="badge badge-success">Attribué</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <!-- Modification manuelle des attributions -->
            <?php if (!empty($groupes_avec_projet)): ?>
                <div class="card">
                    <div class="card-header"><span class="card-title"><i class="fas fa-edit"></i> Modifier les attributions</span></div>
                    <table class="table-attrib">
                        <thead>
                            <tr><th>Groupe</th><th>Projet actuel</th><th>Modifier</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($groupes_avec_projet as $g): ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($g['nom']) ?></strong></td>
                                    <td><?= htmlspecialchars($g['projet_titre'] ?? 'Aucun') ?></td>
                                    <td>
                                        <form method="POST" class="form-modif">
                                            <input type="hidden" name="action" value="modifier_attribution">
                                            <input type="hidden" name="equipe_id" value="<?= $g['id'] ?>">
                                            <select name="nouveau_projet_id">
                                                <?php foreach ($projets_approuves as $p): ?>
                                                    <option value="<?= $p['id'] ?>" <?= ($p['id'] == $g['projet_id']) ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars($p['titre']) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-save"></i> Changer</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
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