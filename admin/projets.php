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

// === Récupérer la date de clôture ===
$stmt = $db->prepare("SELECT valeur FROM config WHERE cle = 'date_cloture_modifications'");
$stmt->execute();
$row = $stmt->fetch();
$date_cloture = $row['valeur'] ?? date('Y-m-d H:i:s', strtotime('+30 days'));
$modifications_possibles = (new DateTime()) < new DateTime($date_cloture);

$onglet_actif = isset($_GET['tab']) && in_array($_GET['tab'], ['enseignant', 'etudiant', 'demandes', 'groupes']) ? $_GET['tab'] : 'enseignant';
require_once __DIR__ . '/../config/niveau_utilisateur.php';   // niveaux L1, L2, L3, M1, M2
[$filtre_niveau, $filtre_semestre] = nu_choix();
$valeurs_filtre = nu_valeurs_choix($filtre_niveau, $filtre_semestre);
$qs_filtre = $filtre_niveau === '' ? '' : '&' . http_build_query(array_filter(['niveau' => $filtre_niveau, 'semestre' => $filtre_semestre]));
$groupe_ouvert = (int)($_GET['groupe'] ?? 0);

// ============================================================
// DEMANDES DE MODIFICATION DE PROJET (après clôture) : accepter / refuser
// ============================================================
$notifier_equipe = function ($equipe_id, $titre, $texte) use ($db) {
    $s = $db->prepare("SELECT u.id FROM membres_equipe me JOIN etudiants e ON me.etudiant_id = e.id JOIN utilisateurs u ON e.utilisateur_id = u.id WHERE me.equipe_id = ?");
    $s->execute([$equipe_id]);
    $ins = $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu) VALUES (?, 'projet', ?, ?, 0)");
    foreach ($s->fetchAll() as $u) { $ins->execute([$u['id'], $titre, $texte]); }
};
$appliquer_changement = function ($equipe_id, $ancien, $nouveau) use ($db, $notifier_equipe) {
    $db->prepare("UPDATE equipes SET projet_id = ? WHERE id = ?")->execute([$nouveau, $equipe_id]);
    $db->prepare("INSERT INTO historique_changements_projets (equipe_id, ancien_projet_id, nouveau_projet_id, effectue_par, utilisateur_id) VALUES (?, ?, ?, 'admin_modification', ?)")
       ->execute([$equipe_id, $ancien ?: null, $nouveau, $_SESSION['user_id']]);
    $notifier_equipe($equipe_id, 'Changement de projet accepté', "L'administration a accepté votre demande de changement de projet.");
};

if (isset($_GET['accepter_modif']) || isset($_GET['refuser_modif'])) {
    $accepter = isset($_GET['accepter_modif']);
    $rid = (int)($accepter ? $_GET['accepter_modif'] : $_GET['refuser_modif']);
    $st = $db->prepare("SELECT * FROM demandes_modification_projet WHERE id = ? AND statut = 'en_attente'");
    $st->execute([$rid]);
    $req = $st->fetch();
    if (!$req) {
        $error = "Demande introuvable ou déjà traitée.";
    } elseif (!$accepter) {
        $db->prepare("UPDATE demandes_modification_projet SET statut = 'refusee', date_reponse = NOW() WHERE id = ?")->execute([$rid]);
        $notifier_equipe($req['equipe_id'], 'Changement de projet refusé', "L'administration a refusé votre demande de changement de projet.");
        $message = "❌ Demande refusée.";
    } else {
        $st = $db->prepare("SELECT projet_id FROM equipes WHERE id = ?");
        $st->execute([$req['equipe_id']]);
        $projet_courant = $st->fetchColumn();
        $st = $db->prepare("SELECT id FROM equipes WHERE projet_id = ? AND id != ? AND archivee = 0");
        $st->execute([$req['nouveau_projet_id'], $req['equipe_id']]);
        $occupant = $st->fetchColumn();
        if (!$occupant) {
            $appliquer_changement($req['equipe_id'], $projet_courant, $req['nouveau_projet_id']);
            $db->prepare("UPDATE demandes_modification_projet SET statut = 'acceptee', date_reponse = NOW() WHERE id = ?")->execute([$rid]);
            $message = "✅ Demande acceptée : le projet a été changé.";
        } else {
            // Projet occupé : échange possible seulement si l'autre équipe a la demande inverse
            $pair = false;
            if ($projet_courant) {
                $st = $db->prepare("SELECT id FROM demandes_modification_projet WHERE equipe_id = ? AND nouveau_projet_id = ? AND statut = 'en_attente' LIMIT 1");
                $st->execute([$occupant, $projet_courant]);
                $pair = $st->fetchColumn();
            }
            if ($pair) {
                $appliquer_changement($req['equipe_id'], $projet_courant, $req['nouveau_projet_id']);
                $appliquer_changement($occupant, $req['nouveau_projet_id'], $projet_courant);
                $db->prepare("UPDATE demandes_modification_projet SET statut = 'acceptee', date_reponse = NOW() WHERE id IN (?, ?)")->execute([$rid, $pair]);
                $message = "✅ Échange accepté : les deux groupes ont échangé leur projet.";
            } else {
                $error = "Ce projet est déjà occupé par un autre groupe qui n'a pas demandé l'échange. Refusez la demande ou libérez d'abord le projet.";
            }
        }
    }
}

$demandes_modif = [];
$demandes_modif_traitees = [];
try {
    $sql_modif = "
        SELECT d.*, eq.nom AS equipe_nom, pa.titre AS ancien_titre, pn.titre AS nouveau_titre,
               (SELECT e2.nom FROM equipes e2 WHERE e2.projet_id = d.nouveau_projet_id AND e2.id != d.equipe_id AND e2.archivee = 0 LIMIT 1) AS occupant_nom
        FROM demandes_modification_projet d
        JOIN equipes eq ON eq.id = d.equipe_id AND eq.archivee = 0
        LEFT JOIN projets pa ON pa.id = d.ancien_projet_id
        LEFT JOIN projets pn ON pn.id = d.nouveau_projet_id
        WHERE d.statut = ?
        ORDER BY d.date_demande DESC";
    $q = $db->prepare($sql_modif . " LIMIT 50");
    $q->execute(['en_attente']);
    $demandes_modif = $q->fetchAll();
    foreach (['acceptee', 'refusee'] as $stt) {
        $q->execute([$stt]);
        $demandes_modif_traitees = array_merge($demandes_modif_traitees, array_slice($q->fetchAll(), 0, 20));
    }
    usort($demandes_modif_traitees, fn($a, $b) => strcmp((string)$b['date_reponse'], (string)$a['date_reponse']));
} catch (Exception $e) {
    $error = $error ?: "Impossible de charger les demandes de modification : " . msg_erreur($e);
}

// ============================================================
// TOUS LES GROUPES (visibles même sans vœux)
// ============================================================
require_once __DIR__ . '/../config/numero_projet.php';   // numéro fixe des projets
$tous_groupes = [];
try {
    np_installer($db);
    $tous_groupes = $db->query("
        SELECT eq.id, eq.nom, eq.statut, eq.projet_id, p.numero AS projet_numero, p.titre AS projet_titre,
               (SELECT COUNT(*) FROM membres_equipe me WHERE me.equipe_id = eq.id) AS nb_membres,
               (SELECT COUNT(*) FROM demandes_projet dp WHERE dp.equipe_id = eq.id) AS nb_voeux
        FROM equipes eq
        LEFT JOIN projets p ON p.id = eq.projet_id
        WHERE eq.statut IN ('soumise','validee','terminee') AND eq.archivee = 0
        ORDER BY eq.id DESC
    ")->fetchAll();
    $st_m = $db->prepare("
        SELECT e.id, e.matricule, e.niveau, e.moyenne_bac, u.nom, u.prenom
        FROM membres_equipe me
        JOIN etudiants e ON e.id = me.etudiant_id
        JOIN utilisateurs u ON u.id = e.utilisateur_id
        WHERE me.equipe_id = ?
        ORDER BY e.moyenne_bac DESC, u.nom");
    foreach ($tous_groupes as &$g) {
        $st_m->execute([$g['id']]);
        $g['membres'] = $st_m->fetchAll();
    }
    unset($g);
} catch (Exception $e) {
    $error = $error ?: "Impossible de charger les groupes : " . msg_erreur($e);
}
$nb_groupes_incomplets = count(array_filter($tous_groupes, fn($g) => $g['nb_membres'] < 6));

// ============================================================
// ACTIONS SUR LES PROJETS ENSEIGNANTS
// ============================================================
if (isset($_GET['approuver'])) {
    $id = $_GET['approuver'];
    $stmt = $db->prepare("UPDATE projets SET statut = 'approuve', date_approbation = NOW() WHERE id = ?");
    $stmt->execute([$id]);
    $message = "✅ Projet approuvé !";
    header('Location: projets.php?tab=' . $onglet_actif . $qs_filtre);
    exit;
}
if (isset($_GET['rejeter'])) {
    $id = $_GET['rejeter'];
    $stmt = $db->prepare("UPDATE projets SET statut = 'rejete' WHERE id = ?");
    $stmt->execute([$id]);
    $message = "❌ Projet rejeté.";
    header('Location: projets.php?tab=' . $onglet_actif . $qs_filtre);
    exit;
}
if (isset($_GET['supprimer'])) {
    $id = $_GET['supprimer'];
    $stmt = $db->prepare("UPDATE equipes SET projet_id = NULL WHERE projet_id = ?");
    $stmt->execute([$id]);
    $stmt = $db->prepare("DELETE FROM projets WHERE id = ?");
    $stmt->execute([$id]);
    require_once __DIR__ . '/../config/co_encadrants.php';
    ce_oublier_projet($db, (int)$id);
    $message = "Projet supprimé et désattribué des équipes.";
    header('Location: projets.php?tab=' . $onglet_actif . $qs_filtre);
    exit;
}

// ============================================================
// ATTRIBUTION AUTOMATIQUE (version fusionnée améliorée)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['attribuer'])) {
    // Détecter les noms de colonnes dans demandes_projet (gestion des accents)
    $cols = $db->query("SHOW COLUMNS FROM demandes_projet")->fetchAll(PDO::FETCH_COLUMN);
    $eq_col = in_array('équipe_id', $cols) ? 'équipe_id' : (in_array('equipe_id', $cols) ? 'equipe_id' : null);
    $etudiant_col = in_array('etudiant_id', $cols) ? 'etudiant_id' : null;
    $priorite_col = in_array('priorité', $cols) ? 'priorité' : (in_array('priorite', $cols) ? 'priorite' : null);

    if ((!$eq_col && !$etudiant_col) || !$priorite_col) {
        $error = "❌ La table demandes_projet ne contient pas les colonnes nécessaires (équipe_id/etudiant_id et priorité/priorite).";
    } else {
        // Tous les membres de chaque groupe sont parcourus : la meilleure moyenne (bac ou semestre) devient
        // celle du groupe, le chef est mis à jour, et les groupes sont classés (égalité : moyenne suivante).
        $groupes = attr_classer_groupes($db);

        if (empty($groupes)) {
            $error = "Aucun groupe valide (≥ 6 membres et chef défini) trouvé.";
        } else {
            // Projets déjà attribués à d'autres groupes (pour éviter les doublons)
            $projets_attribues = $db->query("SELECT projet_id FROM equipes WHERE projet_id IS NOT NULL AND archivee = 0")->fetchAll(PDO::FETCH_COLUMN);
            // Projets disponibles : non rejetés ET non déjà attribués
            $projets_libres = $db->query("
                SELECT id FROM projets 
                WHERE statut != 'rejete' 
                AND id NOT IN (" . (empty($projets_attribues) ? '0' : implode(',', $projets_attribues)) . ")
                ORDER BY id
            ")->fetchAll(PDO::FETCH_COLUMN);

            if (empty($projets_libres)) {
                $error = "Aucun projet libre disponible pour attribution.";
            } else {
                $db->beginTransaction();
                try {
                    foreach ($groupes as $g) {
                        $chef_id = $g['chef_equipe_id'];
                        $equipe_id = $g['equipe_id'];

                        // Récupérer les vœux selon la colonne disponible (priorité à équipe_id)
                        $voeux = [];
                        if ($eq_col) {
                            $stmt = $db->prepare("SELECT projet_id FROM demandes_projet WHERE `$eq_col` = ? ORDER BY `$priorite_col` ASC");
                            $stmt->execute([$equipe_id]);
                            $voeux = $stmt->fetchAll(PDO::FETCH_COLUMN);
                        } elseif ($etudiant_col) {
                            $stmt = $db->prepare("SELECT projet_id FROM demandes_projet WHERE `$etudiant_col` = ? ORDER BY `$priorite_col` ASC");
                            $stmt->execute([$chef_id]);
                            $voeux = $stmt->fetchAll(PDO::FETCH_COLUMN);
                        }

                        if (empty($voeux)) {
                            $attributions[] = [
                                'groupe'          => $g['nom'],
                                'projet_id'       => null,
                                'moyenne_chef'    => $g['moyenne_chef'],
                                'message'         => 'Aucun vœu soumis par le chef',
                                'priorite_utilisee' => null
                            ];
                            continue;
                        }

                        $attribue = false;
                        foreach ($voeux as $projet_id) {
                            if (in_array($projet_id, $projets_libres)) {
                                // Mise à jour des statuts des demandes
                                if ($eq_col) {
                                    $stmt = $db->prepare("UPDATE demandes_projet SET statut = 'acceptee', date_reponse = NOW() WHERE `$eq_col` = ? AND projet_id = ?");
                                    $stmt->execute([$equipe_id, $projet_id]);
                                    $stmt = $db->prepare("UPDATE demandes_projet SET statut = 'refusee' WHERE `$eq_col` = ? AND projet_id != ? AND statut = 'en_attente'");
                                    $stmt->execute([$equipe_id, $projet_id]);
                                } elseif ($etudiant_col) {
                                    $stmt = $db->prepare("UPDATE demandes_projet SET statut = 'acceptee', date_reponse = NOW() WHERE `$etudiant_col` = ? AND projet_id = ?");
                                    $stmt->execute([$chef_id, $projet_id]);
                                    $stmt = $db->prepare("UPDATE demandes_projet SET statut = 'refusee' WHERE `$etudiant_col` = ? AND projet_id != ? AND statut = 'en_attente'");
                                    $stmt->execute([$chef_id, $projet_id]);
                                }

                                // Attribuer le projet à l'équipe
                                $stmt = $db->prepare("UPDATE equipes SET projet_id = ? WHERE id = ?");
                                $stmt->execute([$projet_id, $equipe_id]);

                                // Historique
                                $stmt = $db->prepare("INSERT INTO historique_changements_projets (equipe_id, ancien_projet_id, nouveau_projet_id, effectue_par, utilisateur_id) VALUES (?, NULL, ?, 'attribution_auto', ?)");
                                $stmt->execute([$equipe_id, $projet_id, $_SESSION['user_id']]);

                                // Retirer le projet de la liste des libres
                                $projets_libres = array_diff($projets_libres, [$projet_id]);

                                $attributions[] = [
                                    'groupe'          => $g['nom'],
                                    'projet_id'       => $projet_id,
                                    'moyenne_chef'    => $g['moyenne_chef'],
                                    'priorite_utilisee' => array_search($projet_id, $voeux) + 1
                                ];
                                $attribue = true;
                                break;
                            }
                        }

                        if (!$attribue) {
                            $attributions[] = [
                                'groupe'          => $g['nom'],
                                'projet_id'       => null,
                                'moyenne_chef'    => $g['moyenne_chef'],
                                'message'         => 'Aucun projet disponible parmi les vœux',
                                'priorite_utilisee' => null
                            ];
                        }
                    }

                    $db->commit();
                    $nb_attribues = count(array_filter($attributions, fn($a) => isset($a['projet_id']) && $a['projet_id'] !== null));
                    $message = "✅ Attribution terminée. $nb_attribues groupe(s) ont reçu un projet.";

                } catch (Exception $e) {
                    $db->rollBack();
                    $error = "Erreur SQL : " . msg_erreur($e);
                }
            }
        }
    }
}

// ============================================================
// MODIFIER UNE ATTRIBUTION (version améliorée avec vérification doublon)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'modifier_attribution') {
    $equipe_id = intval($_POST['equipe_id']);
    $nouveau_projet_id = intval($_POST['nouveau_projet_id']);

    // Vérifier que le projet n'est pas rejeté et qu'il n'est pas déjà attribué à une autre équipe
    $stmt = $db->prepare("SELECT id FROM projets WHERE id = ? AND statut != 'rejete'");
    $stmt->execute([$nouveau_projet_id]);
    if (!$stmt->fetch()) {
        $error = "❌ Projet invalide ou rejeté.";
    } else {
        $stmt = $db->prepare("SELECT id FROM equipes WHERE projet_id = ? AND id != ? AND archivee = 0");
        $stmt->execute([$nouveau_projet_id, $equipe_id]);
        if ($stmt->fetch()) {
            $error = "❌ Ce projet est déjà attribué à une autre équipe.";
        } else {
            // Récupérer l'ancien projet
            $stmt = $db->prepare("SELECT projet_id FROM equipes WHERE id = ?");
            $stmt->execute([$equipe_id]);
            $ancien = $stmt->fetch();
            $ancien_projet_id = $ancien['projet_id'] ?? null;

            // Mettre à jour l'équipe
            $stmt = $db->prepare("UPDATE equipes SET projet_id = ? WHERE id = ?");
            $stmt->execute([$nouveau_projet_id, $equipe_id]);

            // Mettre à jour la demande acceptée si elle existe (avec gestion des colonnes)
            $cols = $db->query("SHOW COLUMNS FROM demandes_projet")->fetchAll(PDO::FETCH_COLUMN);
            $eq_col = in_array('équipe_id', $cols) ? 'équipe_id' : (in_array('equipe_id', $cols) ? 'equipe_id' : null);
            $priorite_col = in_array('priorité', $cols) ? 'priorité' : (in_array('priorite', $cols) ? 'priorite' : null);
            if ($eq_col && $priorite_col) {
                $stmt = $db->prepare("SELECT id FROM demandes_projet WHERE `$eq_col` = ? AND statut = 'acceptee' ORDER BY `$priorite_col` ASC LIMIT 1");
                $stmt->execute([$equipe_id]);
                $demande = $stmt->fetch();
                if ($demande) {
                    $stmt = $db->prepare("UPDATE demandes_projet SET projet_id = ? WHERE id = ?");
                    $stmt->execute([$nouveau_projet_id, $demande['id']]);
                }
            }

            // Historique
            $stmt = $db->prepare("INSERT INTO historique_changements_projets (equipe_id, ancien_projet_id, nouveau_projet_id, effectue_par, utilisateur_id) VALUES (?, ?, ?, 'admin_modification', ?)");
            $stmt->execute([$equipe_id, $ancien_projet_id, $nouveau_projet_id, $_SESSION['user_id']]);

            // Notifier les membres
            $stmt = $db->prepare("SELECT u.id FROM membres_equipe me JOIN etudiants e ON me.etudiant_id = e.id JOIN utilisateurs u ON e.utilisateur_id = u.id WHERE me.equipe_id = ?");
            $stmt->execute([$equipe_id]);
            $membres = $stmt->fetchAll();
            foreach ($membres as $m) {
                $stmt = $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu) VALUES (?, 'projet', 'Projet modifié par l\'administration', 'L\'administration a changé le projet de votre équipe.', 0)");
                $stmt->execute([$m['id']]);
            }

            $message = "✅ Attribution modifiée avec succès !";
        }
    }
}

// ============================================================
// RÉCUPÉRATION DES DONNÉES (sans catégorie)
// ============================================================
require_once __DIR__ . '/../config/co_encadrants.php';   // plusieurs encadrants par projet
$sql_projets = "SELECT p.*, " . ce_noms_sql($db) . " AS encadrants
                FROM projets p
                JOIN enseignants e ON p.enseignant_id = e.id
                JOIN utilisateurs u ON e.utilisateur_id = u.id";
if ($valeurs_filtre) $sql_projets .= " WHERE p.niveau IN (" . implode(',', array_fill(0, count($valeurs_filtre), '?')) . ")";
$sql_projets .= " ORDER BY LENGTH(p.niveau), p.niveau, p.numero IS NULL, p.numero, p.id";   // par semestre, dans l'ordre du numéro fixe
$stmt = $db->prepare($sql_projets);
$stmt->execute($valeurs_filtre);
$projets = $stmt->fetchAll();

// Projets disponibles pour le formulaire de modification (non rejetés)
$projets_approuves = $db->query("SELECT id, titre, numero, niveau FROM projets WHERE statut != 'rejete' ORDER BY LENGTH(niveau), niveau, numero IS NULL, numero")->fetchAll();

// Projets choisis par chaque groupe, dans l'ordre du groupe
$voeux_groupes = np_voeux_par_groupe($db);
// Projet actuel de chaque groupe, relu ici car une attribution a pu avoir lieu plus haut dans cette page
$projets_actuels = $db->query("SELECT q.id, p.numero, p.titre FROM equipes q JOIN projets p ON p.id = q.projet_id WHERE q.archivee = 0")->fetchAll(PDO::FETCH_UNIQUE);
foreach ($tous_groupes as &$g) {
    $g['projet_titre'] = $projets_actuels[$g['id']]['titre'] ?? null;
    $g['projet_numero'] = $projets_actuels[$g['id']]['numero'] ?? null;
}
unset($g);
$groupes_affiches = $valeurs_filtre ? array_values(array_filter($tous_groupes, fn($g) => in_array($g['membres'][0]['niveau'] ?? '', $valeurs_filtre, true))) : $tous_groupes;
usort($groupes_affiches, fn($a, $b) => strnatcasecmp($a['nom'], $b['nom']));

$nb_projets_attente = (int)$db->query("SELECT COUNT(*) FROM projets WHERE statut = 'en_attente'")->fetchColumn();
$nb_demandes_attente = count(array_filter($voeux_groupes, fn($v) => in_array('en_attente', array_column($v, 'statut'), true)));

// Groupes avec projet pour la modification
$groupes_modification = $db->query("
    SELECT e.id, e.nom, e.projet_id, p.numero as projet_numero, p.titre as projet_titre
    FROM equipes e
    LEFT JOIN projets p ON e.projet_id = p.id
    WHERE e.projet_id IS NOT NULL AND e.archivee = 0
    ORDER BY e.nom
")->fetchAll();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Projets — Administration</title>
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
    <?php require_once __DIR__ . '/../config/admin_menu.php'; admin_menu('projets.php', []); ?>
</div>

<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Gestion des projets</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Admin') ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
        <div class="page-title">Gestion des projets</div>
        <?php if ($message): ?><div class="alert alert-success"><?= $message ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <div class="tab-container">
            <button class="tab-btn <?= $onglet_actif === 'enseignant' ? 'active' : '' ?>" data-tab="enseignant">Projets Enseignants <span class="badge badge-warning" style="margin-left:5px;"><?= $nb_projets_attente ?></span></button>
            <button class="tab-btn <?= $onglet_actif === 'etudiant' ? 'active' : '' ?>" data-tab="etudiant">Vœux des groupes <span class="badge badge-warning" style="margin-left:5px;"><?= $nb_demandes_attente ?></span></button>
            <button class="tab-btn <?= $onglet_actif === 'demandes' ? 'active' : '' ?>" data-tab="demandes">Demandes de modification <span class="badge badge-warning" style="margin-left:5px;"><?= count($demandes_modif) ?></span></button>
            <button class="tab-btn <?= $onglet_actif === 'groupes' ? 'active' : '' ?>" data-tab="groupes">Tous les groupes <span class="badge badge-info" style="margin-left:5px;"><?= count($tous_groupes) ?></span><?php if ($nb_groupes_incomplets): ?><span class="badge badge-danger" style="margin-left:5px;" title="Groupes incomplets"><?= $nb_groupes_incomplets ?></span><?php endif; ?></button>
        </div>

        <!-- TAB ENSEIGNANT -->
        <?php if ($onglet_actif !== 'demandes') {
            if ($onglet_actif === 'enseignant') $effectifs_barre = $db->query("SELECT niveau, COUNT(*) FROM projets GROUP BY niveau")->fetchAll(PDO::FETCH_KEY_PAIR);
            else $effectifs_barre = array_count_values(array_map(fn($g) => (string)($g['membres'][0]['niveau'] ?? ''), $tous_groupes));
            echo nu_barre('projets.php', $filtre_niveau, $filtre_semestre, $effectifs_barre, array_sum($effectifs_barre), ['tab' => $onglet_actif]);
        } ?>
        <div id="tab-enseignant" class="tab-content <?= $onglet_actif === 'enseignant' ? 'active' : '' ?>">
            <div class="card">
                <div class="card-header">
                    <span class="card-title">Projets proposés par les enseignants</span>
                    <span class="badge badge-info"><?= count($projets) ?> projet(s)</span>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th class="col-num">N°</th>
                                <th>Titre</th>
                                <th>Encadrant(s)</th>
                                <th>Domaine</th>
                                <th>Semestre</th>
                                <th>Statut</th>
                                <th>Date</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php $niveau_precedent = null; foreach ($projets as $p): ?>
                        <?php if ($p['niveau'] !== $niveau_precedent): $niveau_precedent = $p['niveau']; ?>
                        <tr><td colspan="8" style="background:var(--blue-light);font-weight:700;"><?= htmlspecialchars(nu_libelle($p['niveau'])) ?></td></tr>
                        <?php endif; ?>
                        <tr>
                            <td class="col-num"><?= $p['numero'] ? '<strong style="font-size:16px;color:var(--text);">' . (int)$p['numero'] . '</strong>' : '<span title="Le numéro est donné à l\'approbation">—</span>' ?></td>
                            <td><strong><?= htmlspecialchars($p['titre']) ?></strong></td>
                            <td><?= htmlspecialchars($p['encadrants']) ?> <a href="encadrants_projet.php?id=<?= (int)$p['id'] ?>" title="Modifier les encadrants" aria-label="Modifier les encadrants" style="display:block;font-size:12px;color:var(--text-sec);"><i class="fas fa-user-edit"></i> Modifier</a></td>
                            <td><?= htmlspecialchars($p['domaine'] ?? '—') ?></td>
                            <td><span class="badge badge-info"><?= htmlspecialchars(nu_libelle($p['niveau'])) ?></span></td>
                            <td><?php $badge = $p['statut'] === 'approuve' ? 'badge-success' : ($p['statut'] === 'rejete' ? 'badge-danger' : 'badge-warning'); ?><span class="badge <?= $badge ?>"><?= $p['statut'] ?></span></td>
                            <td><?= date('d/m/Y', strtotime($p['date_proposition'])) ?></td>
                            <td>
                                <?php if ($p['statut'] === 'en_attente'): ?>
                                    <a href="?approuver=<?= $p['id'] . '&tab=' . $onglet_actif . $qs_filtre ?>" class="btn btn-green btn-sm"><i class="fas fa-check"></i></a>
                                    <a href="?rejeter=<?= $p['id'] . '&tab=' . $onglet_actif . $qs_filtre ?>" class="btn btn-danger btn-sm"><i class="fas fa-times"></i></a>
                                <?php else: ?>
                                    <a href="?supprimer=<?= $p['id'] . '&tab=' . $onglet_actif . $qs_filtre ?>" class="btn btn-danger btn-sm" onclick="return confirm('Supprimer ce projet ?')"><i class="fas fa-trash"></i></a>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($projets)): ?><tr><td colspan="8" style="text-align:center;padding:30px;color:var(--text-muted);">Aucun projet</td></tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- TAB ÉTUDIANT (fusion des blocs dans l'ordre demandé) -->
        <div id="tab-etudiant" class="tab-content <?= $onglet_actif === 'etudiant' ? 'active' : '' ?>">

            <!-- 1. Bloc Attribution automatique (en haut) -->
            <div class="card">
                <div class="card-header">
                    <span class="card-title"> Attribution automatique des projets</span>
                </div>
                <p>Cette opération attribue les projets aux groupes ayant au moins 6 membres, en fonction de la <strong>meilleure moyenne du groupe</strong> : tous les membres sont parcourus (moyenne de semestre si elle existe, sinon moyenne de bac) et le meilleur devient le chef. Quand plusieurs groupes veulent le même projet, il revient à celui qui a la meilleure moyenne ; en cas d'égalité, on compare la moyenne suivante. Chaque groupe reçoit son premier vœu encore disponible. <strong>L'attribution concerne tous les niveaux</strong>, même si un seul est affiché.</p>
                <form method="POST" style="margin-top:15px;">
                    <button type="submit" name="attribuer" class="btn btn-green"><i class="fas fa-rocket"></i> Lancer l'attribution</button>
                </form>
                <?php if (!empty($attributions)): ?>
                    <div style="margin-top:15px;">
                        <div class="card-title" style="font-size:16px;margin-bottom:10px;">Résultats de l'attribution</div>
                        <table class="table-wrap" style="width:100%;">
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
                                            <span class="badge badge-danger"><?= $a['message'] ?></span>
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
            </div>

            <!-- 2. Vœux des groupes : un clic sur un groupe ouvre ses projets, dans l'ordre choisi par le groupe -->
            <div class="card">
                <div class="card-header">
                    <span class="card-title">Projets choisis par chaque groupe</span>
                    <span class="badge badge-info"><?= count($groupes_affiches) ?> groupe(s)</span>
                </div>
                <?php if ($groupes_affiches): ?>
                <p style="font-size:14px;margin-bottom:14px;">Cliquez sur un groupe pour voir ses projets dans l'ordre qu'il a choisi. Le numéro du projet ne change jamais.</p>
                <?= np_groupes_html($groupes_affiches, $voeux_groupes, $groupe_ouvert) ?>
                <?php else: ?><p style="text-align:center;padding:20px;color:var(--text-muted);">Aucun groupe.</p><?php endif; ?>
            </div>

            <!-- 3. Bloc Modifier les attributions (en bas) -->
            <div class="card">
                <div class="card-header">
                    <span class="card-title"> Modifier les attributions</span>
                    <span class="badge badge-info"><?= count($groupes_modification) ?> groupe(s) avec projet</span>
                </div>
                <?php if (empty($groupes_modification)): ?>
                    <p style="text-align:center;padding:20px;color:var(--text-muted);">Aucun groupe n'a encore de projet attribué.</p>
                <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Groupe</th>
                                <th>Projet actuel</th>
                                <th>Nouveau projet</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($groupes_modification as $g): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($g['nom']) ?></strong></td>
                                <td><?= htmlspecialchars(np_titre($g['projet_numero'], $g['projet_titre'] ?? '—')) ?></td>
                                <td>
                                    <form method="POST" class="modif-form">
                                        <input type="hidden" name="action" value="modifier_attribution">
                                        <input type="hidden" name="equipe_id" value="<?= $g['id'] ?>">
                                        <select name="nouveau_projet_id" required style="flex:1; min-width:150px;">
                                            <option value="">-- Choisir --</option>
                                            <?php foreach ($projets_approuves as $p): ?>
                                                <option value="<?= $p['id'] ?>" <?= ($p['id'] == $g['projet_id']) ? 'disabled' : '' ?>>
                                                    <?= htmlspecialchars(nu_libelle($p['niveau']) . ' — ' . np_titre($p['numero'], $p['titre'])) ?>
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

        </div><!-- fin tab-etudiant -->

        <!-- TAB TOUS LES GROUPES -->
        <div id="tab-groupes" class="tab-content <?= $onglet_actif === 'groupes' ? 'active' : '' ?>">
            <div class="card">
                <div class="card-header"><span class="card-title label-large">Tous les groupes d'étudiants</span></div>
                <?php if (empty($tous_groupes)): ?>
                    <p style="color:var(--text-muted);">Aucun groupe créé pour le moment.</p>
                <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Groupe</th><th>Chef</th><th>Membres</th><th>Statut</th><th>Projet</th><th>Vœux</th></tr></thead>
                        <tbody>
                        <?php foreach ($groupes_affiches as $g):
                            $chef = $g['membres'][0] ?? null;
                            $incomplet = $g['nb_membres'] < 6;
                            $cls = $g['statut'] === 'validee' ? 'badge-success' : ($g['statut'] === 'soumise' ? 'badge-info' : 'badge-warning');
                        ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($g['nom']) ?></strong></td>
                                <td><?= $chef ? htmlspecialchars($chef['prenom'] . ' ' . $chef['nom']) . '<br><small>' . htmlspecialchars($chef['matricule']) . '</small>' : '—' ?></td>
                                <td>
                                    <span class="badge <?= $incomplet ? 'badge-danger' : 'badge-success' ?>"><?= (int)$g['nb_membres'] ?>/8</span>
                                    <?php if ($incomplet): ?><small style="color:#c0392b;">incomplet (min 6)</small><?php endif; ?>
                                    <details style="margin-top:4px;"><summary style="cursor:pointer;font-size:12px;">Voir les membres</summary>
                                        <ul style="margin:6px 0 0 16px;font-size:12px;">
                                        <?php foreach ($g['membres'] as $m): ?>
                                            <li><?= htmlspecialchars($m['prenom'] . ' ' . $m['nom']) ?> — <?= htmlspecialchars($m['matricule']) ?> (<?= htmlspecialchars($m['niveau']) ?>)</li>
                                        <?php endforeach; ?>
                                        </ul>
                                    </details>
                                </td>
                                <td><span class="badge <?= $cls ?>"><?= htmlspecialchars($g['statut'] !== '' ? $g['statut'] : 'soumise') ?></span></td>
                                <td><?= $g['projet_titre'] ? htmlspecialchars(np_titre($g['projet_numero'], $g['projet_titre'])) : '<em style="color:var(--text-muted);">Non affecté</em>' ?></td>
                                <td><a class="btn btn-primary btn-sm" href="?tab=etudiant&groupe=<?= (int)$g['id'] ?>#groupe-<?= (int)$g['id'] ?>">Voir les <?= (int)$g['nb_voeux'] ?> choix</a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- TAB DEMANDES -->
        <div id="tab-demandes" class="tab-content <?= $onglet_actif === 'demandes' ? 'active' : '' ?>">
            <div class="card">
                <div class="card-header"><span class="card-title label-large">Demandes de modification</span></div>
                <p style="font-size:13px;color:var(--text-muted);margin-bottom:12px;"><i class="fas fa-info-circle"></i> Après la date de clôture, tout changement de projet demandé par un chef de groupe doit être accepté ou refusé ici. Pour rouvrir la période libre, modifiez la date de clôture dans la configuration.</p>
                <?php if (empty($demandes_modif)): ?>
                    <p style="color:var(--text-muted);">Aucune demande en attente.</p>
                <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Groupe</th><th>Projet actuel</th><th>Projet demandé</th><th>Date</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php foreach ($demandes_modif as $d): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($d['equipe_nom']) ?></strong></td>
                                <td><?= $d['ancien_titre'] ? htmlspecialchars($d['ancien_titre']) : '<em>Aucun</em>' ?></td>
                                <td><?= htmlspecialchars($d['nouveau_titre'] ?? '—') ?>
                                    <?php if ($d['occupant_nom']): ?><br><small style="color:#c0392b;">occupé par <?= htmlspecialchars($d['occupant_nom']) ?></small><?php endif; ?></td>
                                <td><?= htmlspecialchars((string)$d['date_demande']) ?></td>
                                <td>
                                    <a href="?tab=demandes&accepter_modif=<?= (int)$d['id'] ?>" class="btn btn-green btn-sm" onclick="return confirm('Accepter ce changement de projet ?')"><i class="fas fa-check"></i></a>
                                    <a href="?tab=demandes&refuser_modif=<?= (int)$d['id'] ?>" class="btn btn-danger btn-sm" onclick="return confirm('Refuser cette demande ?')"><i class="fas fa-times"></i></a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
            <?php if (!empty($demandes_modif_traitees)): ?>
            <div class="card">
                <div class="card-header"><span class="card-title">Demandes traitées</span></div>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Groupe</th><th>De</th><th>Vers</th><th>Décision</th><th>Date</th></tr></thead>
                        <tbody>
                        <?php foreach ($demandes_modif_traitees as $d): ?>
                            <tr>
                                <td><?= htmlspecialchars($d['equipe_nom']) ?></td>
                                <td><?= $d['ancien_titre'] ? htmlspecialchars($d['ancien_titre']) : '<em>Aucun</em>' ?></td>
                                <td><?= htmlspecialchars($d['nouveau_titre'] ?? '—') ?></td>
                                <td><span class="badge <?= $d['statut'] === 'acceptee' ? 'badge-success' : 'badge-danger' ?>"><?= $d['statut'] === 'acceptee' ? 'Acceptée' : 'Refusée' ?></span></td>
                                <td><?= htmlspecialchars((string)$d['date_reponse']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php endif; ?>
        </div>

    </div>
</div>

<script>
document.querySelectorAll('.tab-btn').forEach(btn => {
    btn.addEventListener('click', function() {
        const tab = this.dataset.tab;
        const params = new URLSearchParams(window.location.search);
        params.set('tab', tab);
        window.location.href = window.location.pathname + '?' + params.toString();
    });
});
document.getElementById('toggleBtn').addEventListener('click', function() {
    document.getElementById('sidebar').classList.toggle('collapsed');
    document.getElementById('mainContent').classList.toggle('expanded');
});
const themeBtn = document.getElementById('themeBtn');
const savedTheme = localStorage.getItem('supnum_theme');
if (savedTheme === 'dark') { document.documentElement.setAttribute('data-theme', 'dark'); themeBtn.innerHTML = '<i class="fas fa-sun"></i>'; }
themeBtn.addEventListener('click', function() {
    const dark = document.documentElement.getAttribute('data-theme') === 'dark';
    if (dark) { document.documentElement.removeAttribute('data-theme'); localStorage.setItem('supnum_theme', 'light'); themeBtn.innerHTML = '<i class="fas fa-moon"></i>'; }
    else { document.documentElement.setAttribute('data-theme', 'dark'); localStorage.setItem('supnum_theme', 'dark'); themeBtn.innerHTML = '<i class="fas fa-sun"></i>'; }
});
</script>
<script src="../assets/responsive.js"></script>
</body>
</html>