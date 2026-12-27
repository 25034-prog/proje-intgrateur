<?php
session_start();
require_once '../config/database.php';
require_once '../config/niveaux.php';
require_once '../config/niveau_utilisateur.php';   // niveaux L1, L2, L3, M1, M2

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
require_once __DIR__ . '/../config/direction.php'; dir_installer($db);
require_once __DIR__ . '/../config/nettoyage.php'; nettoyage_initial($db);   // traces de comptes déjà supprimés (une seule fois)
niveaux_installer($db);   // avant toute transaction (une création de table valide la transaction en cours)
$message = $_SESSION['import_flash'][0] ?? '';   // résultat du dernier import CSV
$error = $_SESSION['import_flash'][1] ?? '';
unset($_SESSION['import_flash']);
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
[$filtre_niveau, $filtre_semestre] = nu_choix();
$url_retour = 'utilisateurs.php?' . http_build_query(array_filter(['search' => $search, 'niveau' => $filtre_niveau, 'semestre' => $filtre_semestre], fn($v) => $v !== ''));

// ============================================================
// RECHERCHE
// ============================================================
$search_condition = '';
$params = [];
if (!empty($search)) {
    $search_condition = " AND (u.email LIKE ? OR u.nom LIKE ? OR u.prenom LIKE ? OR u.role LIKE ? OR e.matricule LIKE ? OR e.niveau LIKE ? OR en.specialite LIKE ? OR ent.nom_entreprise LIKE ?)";
    $params = ["%$search%", "%$search%", "%$search%", "%$search%", "%$search%", "%$search%", "%$search%", "%$search%"];
}
$tri = 'u.date_creation DESC';
if ($filtre_niveau !== '') {   // un seul niveau : étudiants classés par semestre puis par nom
    $valeurs = nu_valeurs_choix($filtre_niveau, $filtre_semestre);
    $search_condition .= " AND u.role = 'etudiant' AND e.niveau IN (" . implode(',', array_fill(0, count($valeurs), '?')) . ")";
    $params = array_merge($params, $valeurs);
    $tri = 'LENGTH(e.niveau), e.niveau, u.nom, u.prenom';
}

// ============================================================
// IMPORTATION CSV
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'importer') {
    $file = $_FILES['fichier']['tmp_name'];
    $extension = pathinfo($_FILES['fichier']['name'], PATHINFO_EXTENSION);
    
    if (!in_array(strtolower($extension), ['csv', 'txt'])) {
        $error = "Veuillez télécharger un fichier CSV (séparateur virgule)";
    } else {
        try {
            $handle = fopen($file, 'r');
            if (!$handle) throw new Exception("Impossible d'ouvrir le fichier.");

            $header = fgetcsv($handle, 0, ';');
            if ($header === false) throw new Exception("Fichier vide ou invalide.");

            $db->beginTransaction();
            $compteur = 0;
            $maj_niveaux = 0;
            $erreurs = [];

            while (($row = fgetcsv($handle, 0, ';')) !== false) {
                if (count($row) < 4) continue;
                $email = trim($row[0] ?? '');
                $password_clair = trim($row[1] ?? '123456');
                $nom = trim($row[2] ?? '');
                $prenom = trim($row[3] ?? '');
                $role = trim($row[4] ?? 'etudiant');
                $matricule = trim($row[5] ?? '');
                $niveau = trim($row[6] ?? 'S1');
                if (!in_array($niveau, niveaux_liste())) $niveau = 'S1';
                $filiere = strtoupper(trim($row[7] ?? ''));   // 8e colonne, facultative
                if (!in_array($filiere, ['DSI', 'RSS', 'DWM', 'IDS', 'ISCA'], true)) $filiere = 'DSI';

                if (empty($email) || empty($nom) || empty($prenom)) {
                    $erreurs[] = "Ligne ignorée : email, nom et prénom obligatoires.";
                    continue;
                }

                $stmt = $db->prepare("SELECT u.id, u.role, e.id AS etudiant_id, e.niveau FROM utilisateurs u LEFT JOIN etudiants e ON e.utilisateur_id = u.id WHERE u.email = ?");
                $stmt->execute([$email]);
                if ($existant = $stmt->fetch()) {
                    // Même e-mail = même étudiant : on met seulement à jour son niveau (passage au semestre suivant)
                    if ($existant['role'] === 'etudiant' && $existant['etudiant_id'] && $niveau !== $existant['niveau'] && trim($row[6] ?? '') !== '') {
                        niveau_changer($db, (int)$existant['etudiant_id'], $niveau, 'Import Excel');
                        $maj_niveaux++;
                    } elseif ($existant['role'] !== 'etudiant' || trim($row[6] ?? '') === '') {
                        $erreurs[] = "Email $email déjà existant, ignoré.";
                    }
                    continue;
                }

                if ($role === 'etudiant') {
                    if (empty($matricule)) {
                        $erreurs[] = "Ligne ignorée : matricule obligatoire pour les étudiants.";
                        continue;
                    }
                    $stmt = $db->prepare("SELECT id FROM etudiants WHERE matricule = ?");
                    $stmt->execute([$matricule]);
                    if ($stmt->fetch()) {
                        $erreurs[] = "Matricule $matricule déjà existant, ignoré.";
                        continue;
                    }
                }

                $hashed = password_hash($password_clair, PASSWORD_DEFAULT);
                $stmt = $db->prepare("INSERT INTO utilisateurs (email, password, nom, prenom, role, is_active) VALUES (?, ?, ?, ?, ?, 1)");
                $stmt->execute([$email, $hashed, $nom, $prenom, $role]);
                $user_id = $db->lastInsertId();

                if ($role === 'etudiant') {
                    $stmt = $db->prepare("INSERT INTO etudiants (utilisateur_id, matricule, filiere, niveau) VALUES (?, ?, ?, ?)");
                    $stmt->execute([$user_id, $matricule, $filiere, $niveau]);
                } elseif ($role === 'enseignant') {
                    $stmt = $db->prepare("INSERT INTO enseignants (utilisateur_id, specialite, grade, departement) VALUES (?, '', 'Professeur', '')");
                    $stmt->execute([$user_id]);
                } elseif ($role === 'entreprise') {
                    $nom_entreprise = $nom . ' ' . $prenom;
                    $stmt = $db->prepare("INSERT INTO entreprises (utilisateur_id, nom_entreprise, domaine) VALUES (?, ?, 'Informatique')");
                    $stmt->execute([$user_id, $nom_entreprise]);
                }
                $compteur++;
            }
            fclose($handle);
            $db->commit();
            $message = "Importation réussie : $compteur utilisateurs ajoutés" . ($maj_niveaux ? ", $maj_niveaux niveau(x) d'étudiants mis à jour" : '') . ".";
            if (!empty($erreurs)) {
                $message .= " — Lignes ignorées : " . implode(' ; ', array_slice($erreurs, 0, 5));
            }
        } catch (Exception $e) {
            $db->rollBack();
            $error = "Erreur lors de l'importation : " . msg_erreur($e);
        }
    }
    $_SESSION['import_flash'] = [$message, $error];
    header('Location: ' . $url_retour);
    exit;
}

// ============================================================
// AJOUT MANUEL
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'ajouter') {
    $email = trim($_POST['email']);
    $nom = trim($_POST['nom']);
    $prenom = trim($_POST['prenom']);
    $role = in_array($_POST['role'] ?? '', ['administrateur','enseignant','etudiant','entreprise','partenariat','direction'], true) ? $_POST['role'] : 'etudiant';
    $password_clair = trim($_POST['password'] ?? '123456');
    if (empty($password_clair)) $password_clair = '123456';
    $password = password_hash($password_clair, PASSWORD_DEFAULT);
    $matricule = trim($_POST['matricule'] ?? '');
    $niveau = isset($_POST['niveau']) && in_array($_POST['niveau'], niveaux_liste()) ? $_POST['niveau'] : 'S1';

    if ($role === 'etudiant' && empty($matricule)) {
        $error = "Le matricule est obligatoire pour les étudiants.";
    } else {
        try {
            $db->beginTransaction();
            $stmt = $db->prepare("INSERT INTO utilisateurs (email, password, nom, prenom, role, is_active) VALUES (?, ?, ?, ?, ?, 1)");
            $stmt->execute([$email, $password, $nom, $prenom, $role]);
            $user_id = $db->lastInsertId();
            if ($role === 'etudiant') {
                $stmt = $db->prepare("SELECT id FROM etudiants WHERE matricule = ?");
                $stmt->execute([$matricule]);
                if ($stmt->fetch()) throw new Exception("Ce matricule existe déjà.");
                $stmt = $db->prepare("INSERT INTO etudiants (utilisateur_id, matricule, filiere, niveau) VALUES (?, ?, 'DSI', ?)");
                $stmt->execute([$user_id, $matricule, $niveau]);
            } elseif ($role === 'enseignant') {
                $stmt = $db->prepare("INSERT INTO enseignants (utilisateur_id, specialite, grade, departement) VALUES (?, '', 'Professeur', '')");
                $stmt->execute([$user_id]);
            } elseif ($role === 'entreprise') {
                $stmt = $db->prepare("INSERT INTO entreprises (utilisateur_id, nom_entreprise, domaine) VALUES (?, ?, 'Informatique')");
                $stmt->execute([$user_id, $nom . ' ' . $prenom]);
            }
            $db->commit();
            $message = "Utilisateur ajouté avec succès ! Mot de passe : $password_clair";
        } catch (Exception $e) {
            $db->rollBack();
            $error = "Erreur : " . msg_erreur($e);
        }
    }
    header('Location: ' . $url_retour);
    exit;
}

// ============================================================
// SUPPRESSION MULTIPLE (groupée)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'supprimer_selection') {
    if (!empty($_POST['selected_users']) && is_array($_POST['selected_users'])) {
        $ids = array_map('intval', $_POST['selected_users']);
        // Exclure l'administrateur principal (ID 1)
        $ids = array_diff($ids, [1]);
        if (!empty($ids)) {
            try {
                $db->beginTransaction();
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                // Récupérer les rôles pour supprimer les dépendances
                $stmt = $db->prepare("SELECT id, role FROM utilisateurs WHERE id IN ($placeholders)");
                $stmt->execute($ids);
                $users = $stmt->fetchAll();
                foreach ($users as $user) {
                    $id = $user['id'];
                    $role = $user['role'];
                    if ($role === 'etudiant') {
                        $stmt = $db->prepare("DELETE FROM etudiants WHERE utilisateur_id = ?");
                        $stmt->execute([$id]);
                    } elseif ($role === 'enseignant') {
                        $stmt = $db->prepare("DELETE FROM enseignants WHERE utilisateur_id = ?");
                        $stmt->execute([$id]);
                    } elseif ($role === 'entreprise' || $role === 'partenariat') {
                        $stmt = $db->prepare("DELETE FROM entreprises WHERE utilisateur_id = ?");
                        $stmt->execute([$id]);
                    }
                }
                $stmt = $db->prepare("DELETE FROM utilisateurs WHERE id IN ($placeholders)");
                $stmt->execute($ids);
                nettoyer_orphelins($db);   // équipes, notes, stages, demandes… de ces comptes
                $db->commit();
                $message = count($ids) . " utilisateur(s) supprimé(s) avec succès.";
            } catch (Exception $e) {
                $db->rollBack();
                $error = "Erreur lors de la suppression groupée : " . msg_erreur($e);
            }
        } else {
            $error = "Aucun utilisateur valide sélectionné (ou tentative de supprimer l'admin principal).";
        }
    } else {
        $error = "Veuillez sélectionner au moins un utilisateur.";
    }
    header('Location: ' . $url_retour);
    exit;
}

// ============================================================
// SUPPRESSION INDIVIDUELLE (conservée)
// ============================================================
if (isset($_GET['supprimer'])) {
    $id = $_GET['supprimer'];
    if ($id != 1) {
        try {
            $db->beginTransaction();
            $stmt = $db->prepare("SELECT role FROM utilisateurs WHERE id = ?");
            $stmt->execute([$id]);
            $user = $stmt->fetch();
            if ($user) {
                $role = $user['role'];
                if ($role === 'etudiant') {
                    $stmt = $db->prepare("DELETE FROM etudiants WHERE utilisateur_id = ?");
                    $stmt->execute([$id]);
                } elseif ($role === 'enseignant') {
                    $stmt = $db->prepare("DELETE FROM enseignants WHERE utilisateur_id = ?");
                    $stmt->execute([$id]);
                } elseif ($role === 'entreprise' || $role === 'partenariat') {
                    $stmt = $db->prepare("DELETE FROM entreprises WHERE utilisateur_id = ?");
                    $stmt->execute([$id]);
                }
                $stmt = $db->prepare("DELETE FROM utilisateurs WHERE id = ?");
                $stmt->execute([$id]);
                nettoyer_orphelins($db);   // équipes, notes, stages, demandes… de ce compte
                $db->commit();
                $message = "Utilisateur supprimé avec ses données associées.";
            } else {
                $error = "Utilisateur non trouvé.";
            }
        } catch (Exception $e) {
            $db->rollBack();
            $error = "Erreur lors de la suppression : " . msg_erreur($e);
        }
    } else {
        $error = "Impossible de supprimer l'administrateur principal.";
    }
    header('Location: ' . $url_retour);
    exit;
}

// ============================================================
// RÉCUPÉRATION DES UTILISATEURS
// ============================================================
$sql = "
    SELECT u.*, 
           e.matricule, e.filiere, e.niveau,
           en.specialite, en.grade,
           ent.nom_entreprise
    FROM utilisateurs u
    LEFT JOIN etudiants e ON u.id = e.utilisateur_id
    LEFT JOIN enseignants en ON u.id = en.utilisateur_id
    LEFT JOIN entreprises ent ON u.id = ent.utilisateur_id
    WHERE 1=1
    $search_condition
    ORDER BY $tri
";
$stmt = $db->prepare($sql);
if (!empty($params)) {
    $stmt->execute($params);
} else {
    $stmt->execute();
}
$users = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Utilisateurs — Administration</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<style>
/* ========== STYLES ========== */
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
.menu-badge {
  margin-left: auto;
  background: var(--green-main);
  color: white;
  font-size: 10px;
  border-radius: 12px;
  padding: 1px 7px;
}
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
}
.card-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 16px;
  padding-bottom: 12px;
  border-bottom: 2px solid var(--border);
}
.card-title { font-size: 16px; font-weight: 700; color: var(--text); }
.table-wrap { overflow-x: auto; }
table { width: 100%; border-collapse: collapse; font-size: 14px; }
thead th {
  background: var(--blue-main);
  color: white;
  padding: 11px 14px;
  text-align: left;
  font-size: 12px;
  font-weight: 600;
}
td { padding: 11px 14px; border-bottom: 1px solid var(--border); }
tr:hover td { background: var(--blue-light); }
.badge {
  display: inline-flex; align-items: center;
  padding: 3px 10px;
  border-radius: 20px;
  font-size: 11px;
  font-weight: 600;
}
.badge-success { background: #d1fae5; color: #065f46; }
.badge-warning { background: #fef3c7; color: #92400e; }
.badge-danger { background: #fee2e2; color: #991b1b; }
.badge-info { background: #dbeafe; color: #1e40af; }
.badge-purple { background: #e8f8ec; color: var(--green-dark); }
.btn {
  display: inline-flex; align-items: center; gap: 5px;
  padding: 6px 14px; border-radius: var(--radius-sm);
  border: none; cursor: pointer;
  font-size: 12px; font-weight: 600;
  transition: all .2s;
  text-decoration: none;
}
.btn-green { background: var(--green-main); color: white; }
.btn-green:hover { background: var(--green-dark); }
.btn-primary { background: var(--blue-main); color: white; }
.btn-primary:hover { background: var(--blue-dark); }
.btn-danger { background: #ef4444; color: white; }
.btn-danger:hover { background: #dc2626; }
.btn-sm { padding: 4px 10px; font-size: 11px; }
.alert {
  padding: 12px 16px;
  border-radius: 12px;
  margin-bottom: 20px;
  font-size: 13px;
}
.alert-success { background: #d1fae5; color: #065f46; border: 1px solid #a7f3d0; }
.alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
.modal {
  display: none;
  position: fixed;
  inset: 0;
  background: rgba(0,0,0,.55);
  z-index: 2000;
  justify-content: center;
  align-items: center;
}
.modal.show { display: flex; }
.modal-box {
  background: var(--surface);
  border-radius: 18px;
  width: 90%;
  max-width: 520px;
  max-height: 85vh;
  overflow-y: auto;
  border-top: 4px solid var(--green-main);
}
.modal-header {
  padding: 18px 20px;
  border-bottom: 1px solid var(--border);
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.modal-title { font-size: 17px; font-weight: 700; }
.modal-close {
  background: none;
  border: none;
  font-size: 22px;
  cursor: pointer;
  color: var(--text-muted);
}
.modal-body { padding: 20px; }
.form-group { margin-bottom: 14px; }
.form-group label {
  display: block;
  margin-bottom: 5px;
  font-size: 13px;
  font-weight: 600;
  color: var(--text-sec);
}
.form-group input, .form-group select {
  width: 100%;
  padding: 10px 12px;
  border: 1.5px solid var(--border);
  border-radius: var(--radius-sm);
  background: var(--bg);
  color: var(--text);
  font-family: inherit;
}
.form-group input:focus, .form-group select:focus {
  outline: none;
  border-color: var(--green-main);
}
.file-upload {
  border: 2px dashed var(--border);
  padding: 20px;
  text-align: center;
  border-radius: var(--radius-sm);
  background: var(--bg);
  margin-bottom: 15px;
}
.file-upload input[type="file"] { margin: 10px 0; }
.search-bar {
  display: flex;
  gap: 10px;
  margin-bottom: 22px;
  flex-wrap: wrap;
  align-items: center;
  background: var(--surface);
  padding: 12px 18px;
  border-radius: var(--radius);
  border: 1px solid var(--border);
  box-shadow: var(--shadow);
}
.search-bar input {
  flex: 1;
  min-width: 200px;
  padding: 10px 14px;
  border: 2px solid var(--border);
  border-radius: var(--radius-sm);
  background: var(--bg);
  color: var(--text);
  font-family: inherit;
  font-size: 14px;
  transition: border-color 0.3s, box-shadow 0.3s;
}
.search-bar input:focus {
  outline: none;
  border-color: var(--green-main);
  box-shadow: 0 0 0 3px rgba(45,179,74,0.15);
}
.search-bar .btn { padding: 10px 24px; }
.search-bar .btn-outline { border: 2px solid var(--border); }
@media (max-width: 768px) {
  .sidebar { transform: translateX(-100%); }
  .sidebar.mobile-open { transform: translateX(0); }
  .main-content { margin-left: 0; }
  .page-inner { padding: 16px; }
  .search-bar input { min-width: 150px; }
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
<!-- ========== SIDEBAR ========== -->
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
  <?php require_once __DIR__ . '/../config/admin_menu.php'; admin_menu('utilisateurs.php', []); ?>
</div>

<!-- ========== MAIN CONTENT ========== -->
<div class="main-content" id="mainContent">
  <nav class="navbar">
    <div class="navbar-left">
      <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
      <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Gestion des utilisateurs</span></div></div>
    </div>
    <div class="navbar-right">
      <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
      <button class="btn btn-green" onclick="openModal('ajout')"><i class="fas fa-plus"></i> Ajouter</button>
      <button class="btn btn-primary" onclick="openModal('import')"><i class="fas fa-file-import"></i> Importer CSV</button>
      <div class="user-info">
        <span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></span>
      </div>
    </div>
  </nav>

  <div class="page-inner">
    <div class="page-title">Gestion des utilisateurs</div>

    <?php if ($message): ?>
      <div class="alert alert-success"><?= htmlspecialchars($message) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
      <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <div class="search-bar">
      <form method="GET" action="" style="display:flex; gap:10px; flex-wrap:wrap; width:100%;">
        <input type="text" name="search" placeholder="Rechercher par nom, email, rôle, matricule, semestre..." value="<?= htmlspecialchars($search) ?>">
        <?php if ($filtre_niveau !== ''): ?><input type="hidden" name="niveau" value="<?= $filtre_niveau ?>"><input type="hidden" name="semestre" value="<?= $filtre_semestre ?>"><?php endif; ?>
        <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> Rechercher</button>
        <?php if ($search !== '' || $filtre_niveau !== ''): ?>
          <a href="utilisateurs.php" class="btn btn-outline"><i class="fas fa-times"></i> Réinitialiser</a>
        <?php endif; ?>
      </form>
    </div>

    <?= nu_barre('utilisateurs.php', $filtre_niveau, $filtre_semestre,
            $db->query("SELECT e.niveau, COUNT(*) FROM etudiants e JOIN utilisateurs u ON u.id = e.utilisateur_id AND u.role = 'etudiant' GROUP BY e.niveau")->fetchAll(PDO::FETCH_KEY_PAIR),
            (int)$db->query("SELECT COUNT(*) FROM utilisateurs")->fetchColumn(), ['search' => $search]) ?>

    <div class="card">
      <div class="card-header">
        <span class="card-title"> Liste des utilisateurs</span>
        <span class="badge badge-info"><?= count($users) ?> utilisateurs</span>
      </div>
      <div class="table-wrap">
        <form method="POST" action="" id="formSuppressionGroupée">
          <input type="hidden" name="action" value="supprimer_selection">
          <div style="margin-bottom:10px;">
            <button type="submit" class="btn btn-danger" onclick="return confirm('Supprimer les utilisateurs sélectionnés ?')">
              <i class="fas fa-trash"></i> Supprimer la sélection
            </button>
            <button type="button" class="btn btn-sm" style="background:var(--blue-light); color:var(--text);" onclick="toggleAllCheckboxes()">
              <i class="fas fa-check-double"></i> Tout sélectionner / désélectionner
            </button>
          </div>
          <table>
            <thead>
              <tr>
                <th style="width:40px;"><input type="checkbox" id="selectAll" onclick="toggleAllCheckboxes()"></th>
                <th>Email</th>
                <th>Nom</th>
                <th>Prénom</th>
                <th>Rôle</th>
                <th>Niveau</th>
                <th>Détails</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($users as $u): ?>
              <tr>
                <td>
                  <?php if ($u['id'] != 1): ?>
                    <input type="checkbox" name="selected_users[]" value="<?= $u['id'] ?>" class="user-checkbox">
                  <?php else: ?>
                    <span class="badge badge-danger">Admin</span>
                  <?php endif; ?>
                </td>
                <td><strong><?= htmlspecialchars($u['email']) ?></strong></td>
                <td><?= htmlspecialchars($u['nom']) ?></td>
                <td><?= htmlspecialchars($u['prenom']) ?></td>
                <td>
                  <?php
                  $badge = 'badge-info';
                  if ($u['role'] === 'administrateur') { $badge = 'badge-danger'; }
                  elseif ($u['role'] === 'enseignant') { $badge = 'badge-success'; }
                  elseif ($u['role'] === 'etudiant') { $badge = 'badge-warning'; }
                  elseif ($u['role'] === 'entreprise') { $badge = 'badge-purple'; }
                  elseif ($u['role'] === 'partenariat') { $badge = 'badge-purple'; }
                  elseif ($u['role'] === 'direction') { $badge = 'badge-info'; }
                  ?>
                  <span class="badge <?= $badge ?>"><?= $u['role'] ?></span>
                </td>
                <td style="white-space:nowrap;"><?= $u['role'] === 'etudiant' ? '<strong>' . htmlspecialchars(nu_libelle($u['niveau'])) . '</strong>' : '—' ?></td>
                <td>
                  <?php if ($u['role'] === 'etudiant'): ?>
                    Étudiant
                    <br><small><?= htmlspecialchars($u['matricule'] ?? '') ?> · <?= htmlspecialchars($u['filiere'] ?? '') ?></small>
                  <?php elseif ($u['role'] === 'enseignant'): ?>
                    Enseignant
                  <?php elseif ($u['role'] === 'entreprise'): ?>
                    Entreprise
                  <?php elseif ($u['role'] === 'partenariat'): ?>
                    Partenariat
                  <?php elseif ($u['role'] === 'direction'): ?>
                    Direction (consultation)
                  <?php else: ?>
                    Administrateur
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ($u['id'] != 1): ?>
                    <a href="<?= htmlspecialchars($url_retour . '&supprimer=' . $u['id']) ?>" class="btn btn-danger btn-sm" onclick="return confirm('Supprimer cet utilisateur ?')"><i class="fas fa-trash"></i></a>
                  <?php else: ?>
                    <span class="badge badge-danger">Admin principal</span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
              <?php if (empty($users)): ?>
              <tr><td colspan="8" style="text-align:center;padding:30px;color:var(--text-muted);">
                <?= $search !== '' || $filtre_niveau !== '' ? 'Aucun résultat pour cette recherche.' : 'Aucun utilisateur' ?>
              </td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </form>
      </div>
    </div>
  </div>
</div>

<!-- ========== MODAL AJOUT ========== -->
<div class="modal" id="modalAjout">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="modal-title"><i class="fas fa-user-plus"></i> Ajouter un utilisateur</h3>
      <button class="modal-close" onclick="closeModal('modalAjout')">&times;</button>
    </div>
    <div class="modal-body">
      <form method="POST" action="">
        <input type="hidden" name="action" value="ajouter">
        <div class="form-group">
          <label>Email *</label>
          <input type="email" name="email" placeholder="exemple@supnum.mr" required>
        </div>
        <div class="form-group">
          <label>Nom *</label>
          <input type="text" name="nom" placeholder="Nom" required>
        </div>
        <div class="form-group">
          <label>Prénom *</label>
          <input type="text" name="prenom" placeholder="Prénom" required>
        </div>
        <div class="form-group">
          <label>Rôle *</label>
          <select name="role" required>
            <option value="etudiant">Étudiant</option>
            <option value="enseignant">Enseignant</option>
            <option value="entreprise">Entreprise</option>
            <option value="partenariat">Partenariat</option>
            <option value="direction">Direction (consultation seule)</option>
            <option value="administrateur">Administrateur</option>
          </select>
        </div>
        <div id="groupeEtudiant" style="display:none;">
          <div class="form-group">
            <label>Matricule *</label>
            <input type="text" name="matricule" placeholder="Entrez le matricule" required>
          </div>
          <div class="form-group">
            <label>Niveau et semestre *</label>
            <select name="niveau" required><?= nu_options() ?></select>
          </div>
        </div>
        <div class="form-group">
          <label>Mot de passe (défaut: 123456)</label>
          <input type="text" name="password" placeholder="Laissez vide pour 123456">
        </div>
        <button type="submit" class="btn btn-green" style="width:100%;"><i class="fas fa-save"></i> Ajouter</button>
      </form>
    </div>
  </div>
</div>

<!-- ========== MODAL IMPORT CSV ========== -->
<div class="modal" id="modalImport">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="modal-title"><i class="fas fa-file-import"></i> Importer des utilisateurs (CSV)</h3>
      <button class="modal-close" onclick="closeModal('modalImport')">&times;</button>
    </div>
    <div class="modal-body">
      <p>Fichier CSV (séparateur <strong>;</strong>) avec les colonnes suivantes (dans l'ordre) :</p>
      <ul style="margin:10px 0 20px 20px;color:var(--text-sec);">
        <li><strong>email</strong> (obligatoire)</li>
        <li><strong>mot_de_passe</strong> (défaut: 123456)</li>
        <li><strong>nom</strong> (obligatoire)</li>
        <li><strong>prenom</strong> (obligatoire)</li>
        <li><strong>role</strong> (défaut: etudiant)</li>
        <li><strong>matricule</strong> (obligatoire pour étudiant)</li>
        <li><strong>semestre</strong> (optionnel, S1..S10, défaut S1 ; master : S7 à S10)</li>
        <li><strong>filiere</strong> (optionnel : DSI, RSS, DWM, IDS ou ISCA, défaut DSI)</li>
      </ul>
      <form method="POST" enctype="multipart/form-data">
        <input type="hidden" name="action" value="importer">
        <div class="file-upload">
          <i class="fas fa-file-csv" style="font-size:36px;color:var(--green-main);"></i>
          <p><input type="file" name="fichier" accept=".csv" required></p>
        </div>
        <button type="submit" class="btn btn-green" style="width:100%;"><i class="fas fa-upload"></i> Importer</button>
      </form>
    </div>
  </div>
</div>

<script>
// ========== FONCTIONS POUR LES MODALES ==========
function openModal(type) {
  if (type === 'ajout') {
    document.getElementById('modalAjout').classList.add('show');
    const roleSelect = document.querySelector('select[name="role"]');
    const groupe = document.getElementById('groupeEtudiant');
    if (roleSelect && groupe) {
      const isEtudiant = (roleSelect.value === 'etudiant');
      groupe.style.display = isEtudiant ? 'block' : 'none';
      const matriculeInput = groupe.querySelector('input[name="matricule"]');
      if (matriculeInput) { matriculeInput.required = isEtudiant; }
    }
  } else if (type === 'import') {
    document.getElementById('modalImport').classList.add('show');
  }
}
function closeModal(id) {
  document.getElementById(id).classList.remove('show');
}
document.addEventListener('click', function(e) {
  if (e.target.classList.contains('modal')) {
    e.target.classList.remove('show');
  }
});

// ========== GESTION DU RÔLE ÉTUDIANT (affichage dynamique) ==========
document.addEventListener('DOMContentLoaded', function() {
  const roleSelect = document.querySelector('select[name="role"]');
  const groupe = document.getElementById('groupeEtudiant');
  if (roleSelect && groupe) {
    roleSelect.addEventListener('change', function() {
      const isEtudiant = (this.value === 'etudiant');
      groupe.style.display = isEtudiant ? 'block' : 'none';
      const matriculeInput = groupe.querySelector('input[name="matricule"]');
      if (matriculeInput) { matriculeInput.required = isEtudiant; }
    });
    const isEtudiant = (roleSelect.value === 'etudiant');
    groupe.style.display = isEtudiant ? 'block' : 'none';
    const matriculeInput = groupe.querySelector('input[name="matricule"]');
    if (matriculeInput) { matriculeInput.required = isEtudiant; }
  }
});

// ========== TOUT SÉLECTIONNER / DÉSÉLECTIONNER ==========
function toggleAllCheckboxes() {
  const selectAll = document.getElementById('selectAll');
  const checkboxes = document.querySelectorAll('.user-checkbox');
  const isChecked = selectAll.checked;
  checkboxes.forEach(cb => cb.checked = isChecked);
}

// ========== SIDEBAR TOGGLE ==========
document.getElementById('toggleBtn').addEventListener('click', function() {
  document.getElementById('sidebar').classList.toggle('collapsed');
  document.getElementById('mainContent').classList.toggle('expanded');
});

// ========== THÈME ==========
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