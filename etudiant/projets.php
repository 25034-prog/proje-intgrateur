<?php
session_start();
require_once '../config/database.php';
require_once __DIR__ . '/../config/identite_etudiant.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'etudiant') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
$user_id = $_SESSION['user_id'];

// Récupérer le semestre et l'ID de l'étudiant
$stmt = $db->prepare("SELECT e.niveau, e.id AS etudiant_id FROM etudiants e WHERE e.utilisateur_id = ?");
$stmt->execute([$user_id]);
$etudiant = $stmt->fetch();
if (!$etudiant) {
    header('Location: dashboard.php?error=semestre_manquant');
    exit;
}
$etudiant_id = $etudiant['etudiant_id'];
$semestre_etudiant = $etudiant['niveau'];

// === Récupération de la date de clôture pour ce semestre ===
$cle_date = 'date_cloture_modifications_' . $semestre_etudiant;
$stmt = $db->prepare("SELECT valeur FROM config WHERE cle = ?");
$stmt->execute([$cle_date]);
$row = $stmt->fetch();
$date_cloture = $row['valeur'] ?? date('Y-m-d H:i:s', strtotime('+30 days'));

$modifications_possibles = (new DateTime()) < new DateTime($date_cloture);
$now = new DateTime();
$diff = $now->diff(new DateTime($date_cloture));
$jours_restants = $diff->days;

// Récupérer l'équipe
$stmt = $db->prepare("SELECT me.equipe_id, e.chef_equipe_id, e.nom as equipe_nom, e.statut as equipe_statut, e.projet_id as equipe_projet_id FROM membres_equipe me JOIN equipes e ON me.equipe_id = e.id AND e.archivee = 0 WHERE me.etudiant_id = ? ORDER BY me.id DESC LIMIT 1");
$stmt->execute([$etudiant_id]);
$equipe_info = $stmt->fetch();
$equipe_id = $equipe_info['equipe_id'] ?? 0;
$est_chef = ($equipe_info && $equipe_info['chef_equipe_id'] == $etudiant_id);
$equipe_nom = $equipe_info['equipe_nom'] ?? '';
$equipe_statut = $equipe_info['equipe_statut'] ?? '';
$equipe_projet_id = $equipe_info['equipe_projet_id'] ?? null;

// Récupérer le nombre de membres de l'équipe
$nb_membres = 0;
if ($equipe_id) {
    $stmt = $db->prepare("SELECT COUNT(*) FROM membres_equipe WHERE equipe_id = ?");
    $stmt->execute([$equipe_id]);
    $nb_membres = $stmt->fetchColumn();
}

$message = '';
$error = '';

// ============================================================
// CHANGER DE PROJET (vérification d'unicité + échange)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'changer_projet') {
    if (!$est_chef) {
        $error = "Seul le chef d'équipe peut changer le projet.";
    } elseif (!isset($_POST['nouveau_projet']) || empty($_POST['nouveau_projet'])) {
        $error = "Veuillez sélectionner un projet.";
    } else {
        $nouveau_projet_id = intval($_POST['nouveau_projet']);
        $stmt = $db->prepare("SELECT id, titre FROM projets WHERE id = ? AND statut = 'approuve' AND niveau = ?");
        $stmt->execute([$nouveau_projet_id, $semestre_etudiant]);
        $projet = $stmt->fetch();
        if (!$projet) {
            $error = "Projet invalide ou non approuvé pour votre semestre.";
        } else {
            // Vérifier si le projet est déjà attribué à une autre équipe
            $stmt = $db->prepare("SELECT id, nom FROM equipes WHERE projet_id = ? AND id != ? AND archivee = 0");
            $stmt->execute([$nouveau_projet_id, $equipe_id]);
            $equipe_occupante = $stmt->fetch();

            if ($equipe_occupante) {
                // Projet occupé – proposer un échange
                if ($equipe_projet_id === null) {
                    $error = "Vous ne pouvez pas obtenir un projet occupé car votre équipe n'a pas de projet à échanger.";
                } else {
                    if ($modifications_possibles) {
                        // Vérifier si une demande d'échange existe déjà
                        $stmt = $db->prepare("SELECT id FROM demandes_echange_projets WHERE (equipe_demandeur_id = ? AND equipe_receveur_id = ? OR equipe_demandeur_id = ? AND equipe_receveur_id = ?) AND statut = 'en_attente'");
                        $stmt->execute([$equipe_id, $equipe_occupante['id'], $equipe_occupante['id'], $equipe_id]);
                        if ($stmt->fetch()) {
                            $error = "Une demande d'échange est déjà en attente entre ces deux équipes.";
                        } else {
                            // Créer la demande d'échange
                            $stmt = $db->prepare("INSERT INTO demandes_echange_projets (equipe_demandeur_id, equipe_receveur_id, projet_demandeur_id, projet_receveur_id, statut, date_demande) VALUES (?, ?, ?, ?, 'en_attente', NOW())");
                            $stmt->execute([$equipe_id, $equipe_occupante['id'], $equipe_projet_id, $nouveau_projet_id]);
                            // Notifier le chef de l'autre équipe
                            $stmt = $db->prepare("SELECT chef_equipe_id FROM equipes WHERE id = ?");
                            $stmt->execute([$equipe_occupante['id']]);
                            $chef_receveur_id = $stmt->fetchColumn();
                            if ($chef_receveur_id) {
                                $stmt = $db->prepare("SELECT utilisateur_id FROM etudiants WHERE id = ?");
                                $stmt->execute([$chef_receveur_id]);
                                $user_id_receveur = $stmt->fetchColumn();
                                if ($user_id_receveur) {
                                    $stmt = $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu) VALUES (?, 'projet', ?, ?, 0)");
                                    $stmt->execute([$user_id_receveur, "Demande d'échange de projet", "Le chef de l'équipe \"{$equipe_nom}\" souhaite échanger son projet avec le vôtre."]);
                                }
                            }
                            $message = "✅ Demande d'échange envoyée à l'autre équipe.";
                        }
                    } else {
                        // Après clôture : soumettre à l'administration
                        $stmt = $db->prepare("SELECT id FROM demandes_modification_projet WHERE equipe_id = ? AND statut = 'en_attente'");
                        $stmt->execute([$equipe_id]);
                        if ($stmt->fetch()) {
                            $error = "Une demande de modification est déjà en attente pour votre équipe.";
                        } else {
                            $db->beginTransaction();
                            try {
                                $stmt = $db->prepare("INSERT INTO demandes_modification_projet (equipe_id, ancien_projet_id, nouveau_projet_id, statut, date_demande) VALUES (?, ?, ?, 'en_attente', NOW())");
                                $stmt->execute([$equipe_id, $equipe_projet_id, $nouveau_projet_id]);
                                $stmt->execute([$equipe_occupante['id'], $nouveau_projet_id, $equipe_projet_id]);
                                $db->commit();
                                $message = "✅ Demande d'échange soumise à l'administration.";
                            } catch (Exception $e) {
                                $db->rollBack();
                                $error = "Erreur : " . msg_erreur($e);
                            }
                        }
                    }
                }
            } else {
                // Projet libre – attribution directe
                if ($modifications_possibles) {
                    $stmt = $db->prepare("UPDATE equipes SET projet_id = ? WHERE id = ?");
                    $stmt->execute([$nouveau_projet_id, $equipe_id]);
                    // Historique
                    $stmt = $db->prepare("INSERT INTO historique_changements_projets (equipe_id, ancien_projet_id, nouveau_projet_id, effectue_par, utilisateur_id) VALUES (?, ?, ?, 'chef_equipe', ?)");
                    $stmt->execute([$equipe_id, $equipe_projet_id, $nouveau_projet_id, $_SESSION['user_id']]);
                    // Notifier les membres
                    $stmt = $db->prepare("SELECT u.id FROM membres_equipe me JOIN etudiants e ON me.etudiant_id = e.id JOIN utilisateurs u ON e.utilisateur_id = u.id WHERE me.equipe_id = ?");
                    $stmt->execute([$equipe_id]);
                    $membres = $stmt->fetchAll();
                    foreach ($membres as $m) {
                        $stmt = $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu) VALUES (?, 'projet', 'Projet changé', ?, 0)");
                        $stmt->execute([$m['id'], "Le chef a changé le projet pour \"{$projet['titre']}\"."]);
                    }
                    $message = "✅ Projet changé avec succès !";
                } else {
                    // Après clôture : demande à l'admin
                    $stmt = $db->prepare("SELECT id FROM demandes_modification_projet WHERE equipe_id = ? AND statut = 'en_attente'");
                    $stmt->execute([$equipe_id]);
                    if ($stmt->fetch()) {
                        $error = "Une demande de modification est déjà en attente pour votre équipe.";
                    } else {
                        $stmt = $db->prepare("INSERT INTO demandes_modification_projet (equipe_id, ancien_projet_id, nouveau_projet_id, statut, date_demande) VALUES (?, ?, ?, 'en_attente', NOW())");
                        $stmt->execute([$equipe_id, $equipe_projet_id, $nouveau_projet_id]);
                        $message = "✅ Demande de changement de projet envoyée à l'administration.";
                    }
                }
            }
        }
    }
}

// ============================================================
// SOUMETTRE LES VŒUX (avec vérification du nombre de membres)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'soumettre_voix') {
    if (!$est_chef) {
        $error = "Seul le chef peut soumettre les vœux.";
    } elseif ($equipe_statut === 'en_attente') {
        $error = "Vous devez d'abord soumettre votre équipe (page « Mon équipe ») avant de classer les projets.";
    } elseif ((function () use ($db, $equipe_id) {
        $s = $db->prepare("SELECT COUNT(*) FROM demandes_projet WHERE equipe_id = ?");
        $s->execute([$equipe_id]);
        return $s->fetchColumn() > 0;
    })()) {
        $error = "Vos vœux ont déjà été soumis. Utilisez « Changer le projet » pour toute modification.";
    } else {
        // Vérifier le nombre de membres de l'équipe
        $stmt = $db->prepare("SELECT COUNT(*) FROM membres_equipe WHERE equipe_id = ?");
        $stmt->execute([$equipe_id]);
        $nb_membres_verif = $stmt->fetchColumn();
        if ($nb_membres_verif < 6 || $nb_membres_verif > 8) {
            $error = "Votre équipe doit avoir entre 6 et 8 membres pour soumettre des vœux. Actuellement : $nb_membres_verif membres. (Minimum 6, maximum 8)";
        } else {
            $ordre_projets = isset($_POST['ordre_projets']) ? explode(',', $_POST['ordre_projets']) : [];
            $ordre_projets = array_filter($ordre_projets, 'is_numeric');
            if (empty($ordre_projets)) {
                $error = "Veuillez sélectionner au moins un projet.";
            } else {
                try {
                    $db->beginTransaction();
                    if ($modifications_possibles) {
                        // Supprimer les anciens vœux
                        $stmt = $db->prepare("DELETE FROM demandes_projet WHERE equipe_id = ?");
                        $stmt->execute([$equipe_id]);
                        $priorite = 1;
                        $compteur = 0;
                        foreach ($ordre_projets as $projet_id) {
                            $stmt = $db->prepare("SELECT id FROM projets WHERE id = ? AND statut = 'approuve' AND niveau = ?");
                            $stmt->execute([$projet_id, $semestre_etudiant]);
                            if ($stmt->fetch()) {
                                $stmt = $db->prepare("INSERT INTO demandes_projet (equipe_id, projet_id, priorite, statut, date_demande) VALUES (?, ?, ?, 'en_attente', NOW())");
                                $stmt->execute([$equipe_id, $projet_id, $priorite]);
                                $compteur++;
                                $priorite++;
                            }
                        }
                        $db->commit();
                        if ($compteur > 0) {
                            $message = "✅ $compteur vœux enregistrés.";
                        } else {
                            $error = "Aucun projet valide.";
                        }
                    } else {
                        // Après clôture : créer des demandes de modification
                        $stmt = $db->prepare("SELECT id FROM demandes_modification_projet WHERE equipe_id = ? AND statut = 'en_attente'");
                        $stmt->execute([$equipe_id]);
                        if ($stmt->fetch()) {
                            $error = "Une demande de modification est déjà en attente pour votre équipe.";
                        } else {
                            $compteur = 0;
                            foreach ($ordre_projets as $projet_id) {
                                $stmt = $db->prepare("SELECT id FROM projets WHERE id = ? AND statut = 'approuve' AND niveau = ?");
                                $stmt->execute([$projet_id, $semestre_etudiant]);
                                if ($stmt->fetch()) {
                                    $stmt = $db->prepare("INSERT INTO demandes_modification_projet (equipe_id, ancien_projet_id, nouveau_projet_id, statut, date_demande) VALUES (?, ?, ?, 'en_attente', NOW())");
                                    $stmt->execute([$equipe_id, $equipe_projet_id, $projet_id]);
                                    $compteur++;
                                }
                            }
                            $db->commit();
                            if ($compteur > 0) {
                                $message = "✅ Demande envoyée à l'administration.";
                            } else {
                                $error = "Aucun projet valide.";
                            }
                        }
                    }
                } catch (Exception $e) {
                    $db->rollBack();
                    $error = "Erreur : " . msg_erreur($e);
                }
            }
        }
    }
}

// ============================================================
// ACCEPTER / REFUSER UNE DEMANDE D'ÉCHANGE (pour le chef de l'équipe cible)
// ============================================================
if (isset($_GET['accepter_echange'])) {
    $demande_id = intval($_GET['accepter_echange']);
    $stmt = $db->prepare("SELECT * FROM demandes_echange_projets WHERE id = ? AND statut = 'en_attente'");
    $stmt->execute([$demande_id]);
    $demande = $stmt->fetch();
    if ($demande) {
        $stmt = $db->prepare("SELECT chef_equipe_id FROM equipes WHERE id = ?");
        $stmt->execute([$demande['equipe_receveur_id']]);
        $chef_receveur = $stmt->fetchColumn();
        if ($chef_receveur != $etudiant_id) {
            $error = "Vous n'êtes pas le chef de l'équipe concernée.";
        } else {
            $stmt = $db->prepare("SELECT id, statut FROM projets WHERE id = ?");
            $stmt->execute([$demande['projet_demandeur_id']]);
            $projet_demandeur = $stmt->fetch();
            $stmt = $db->prepare("SELECT id, statut FROM projets WHERE id = ?");
            $stmt->execute([$demande['projet_receveur_id']]);
            $projet_receveur = $stmt->fetch();
            if (!$projet_demandeur || !$projet_receveur || $projet_demandeur['statut'] !== 'approuve' || $projet_receveur['statut'] !== 'approuve') {
                $error = "Un des projets n'est plus disponible.";
            } else {
                $stmt = $db->prepare("SELECT id FROM equipes WHERE id = ?");
                $stmt->execute([$demande['equipe_demandeur_id']]);
                $eq_demandeur = $stmt->fetch();
                $stmt = $db->prepare("SELECT id FROM equipes WHERE id = ?");
                $stmt->execute([$demande['equipe_receveur_id']]);
                $eq_receveur = $stmt->fetch();
                if (!$eq_demandeur || !$eq_receveur) {
                    $error = "Une des équipes n'existe plus.";
                } else {
                    if ($modifications_possibles) {
                        $db->beginTransaction();
                        try {
                            $stmt = $db->prepare("UPDATE equipes SET projet_id = ? WHERE id = ?");
                            $stmt->execute([$demande['projet_receveur_id'], $demande['equipe_demandeur_id']]);
                            $stmt = $db->prepare("UPDATE equipes SET projet_id = ? WHERE id = ?");
                            $stmt->execute([$demande['projet_demandeur_id'], $demande['equipe_receveur_id']]);
                            $stmt = $db->prepare("INSERT INTO historique_changements_projets (equipe_id, ancien_projet_id, nouveau_projet_id, effectue_par, utilisateur_id) VALUES (?, ?, ?, 'echange_equipe', ?)");
                            $stmt->execute([$demande['equipe_demandeur_id'], $demande['projet_demandeur_id'], $demande['projet_receveur_id'], $_SESSION['user_id']]);
                            $stmt = $db->prepare("INSERT INTO historique_changements_projets (equipe_id, ancien_projet_id, nouveau_projet_id, effectue_par, utilisateur_id) VALUES (?, ?, ?, 'echange_equipe', ?)");
                            $stmt->execute([$demande['equipe_receveur_id'], $demande['projet_receveur_id'], $demande['projet_demandeur_id'], $_SESSION['user_id']]);
                            $stmt = $db->prepare("UPDATE demandes_echange_projets SET statut = 'acceptee', date_reponse = NOW() WHERE id = ?");
                            $stmt->execute([$demande_id]);
                            $db->commit();
                            $message = "✅ Échange réalisé avec succès !";
                        } catch (Exception $e) {
                            $db->rollBack();
                            $error = "Erreur : " . msg_erreur($e);
                        }
                    } else {
                        $db->beginTransaction();
                        try {
                            $stmt = $db->prepare("INSERT INTO demandes_modification_projet (equipe_id, ancien_projet_id, nouveau_projet_id, statut, date_demande) VALUES (?, ?, ?, 'en_attente', NOW())");
                            $stmt->execute([$demande['equipe_demandeur_id'], $demande['projet_demandeur_id'], $demande['projet_receveur_id']]);
                            $stmt->execute([$demande['equipe_receveur_id'], $demande['projet_receveur_id'], $demande['projet_demandeur_id']]);
                            $stmt = $db->prepare("UPDATE demandes_echange_projets SET statut = 'acceptee', date_reponse = NOW() WHERE id = ?");
                            $stmt->execute([$demande_id]);
                            $db->commit();
                            $message = "✅ Acceptation enregistrée. L'échange est soumis à l'approbation de l'administration.";
                        } catch (Exception $e) {
                            $db->rollBack();
                            $error = "Erreur : " . msg_erreur($e);
                        }
                    }
                }
            }
        }
    } else {
        $error = "Demande invalide ou déjà traitée.";
    }
}

if (isset($_GET['refuser_echange'])) {
    $demande_id = intval($_GET['refuser_echange']);
    $stmt = $db->prepare("SELECT * FROM demandes_echange_projets WHERE id = ? AND statut = 'en_attente'");
    $stmt->execute([$demande_id]);
    $demande = $stmt->fetch();
    if ($demande) {
        $stmt = $db->prepare("SELECT chef_equipe_id FROM equipes WHERE id = ?");
        $stmt->execute([$demande['equipe_receveur_id']]);
        $chef_receveur = $stmt->fetchColumn();
        if ($chef_receveur != $etudiant_id) {
            $error = "Vous n'êtes pas le chef de l'équipe concernée.";
        } else {
            $stmt = $db->prepare("UPDATE demandes_echange_projets SET statut = 'refusee', date_reponse = NOW() WHERE id = ?");
            $stmt->execute([$demande_id]);
            $message = "❌ Demande d'échange refusée.";
        }
    }
}

// ============================================================
// RÉCUPÉRATION DES PROJETS DISPONIBLES
// ============================================================
require_once __DIR__ . '/../config/numero_projet.php';   // numéro fixe des projets
require_once __DIR__ . '/../config/co_encadrants.php';
np_installer($db);
$projets = [];
$projets_disponibles = 0;
if (in_array($semestre_etudiant, ['S2','S3','S4','S5','S6','S7','S8','S9','S10'])) {
    $sql = "SELECT p.*, " . ce_noms_sql($db) . " AS encadrants,
                   (SELECT COUNT(*) FROM demandes_projet WHERE projet_id = p.id AND statut IN ('en_attente','acceptee')) as nb_demandes
            FROM projets p
            JOIN enseignants e ON p.enseignant_id = e.id
            JOIN utilisateurs u ON e.utilisateur_id = u.id
            WHERE p.niveau = :niveau AND p.statut = 'approuve'
            ORDER BY p.numero ASC, p.id ASC";
    $stmt = $db->prepare($sql);
    $stmt->execute(['niveau' => $semestre_etudiant]);
    $projets = $stmt->fetchAll();
    $projets_disponibles = count($projets);
}

// Récupérer les vœux déjà soumis par l'équipe
$voix_equipe = [];
if ($equipe_id) {
    $stmt = $db->prepare("SELECT d.*, p.titre as projet_titre, p.numero as projet_numero FROM demandes_projet d JOIN projets p ON d.projet_id = p.id WHERE d.equipe_id = ? ORDER BY d.priorite ASC");
    $stmt->execute([$equipe_id]);
    $voix_equipe = $stmt->fetchAll();
    $projets_demandes_ids = array_column($voix_equipe, 'projet_id');
} else {
    $projets_demandes_ids = [];
}

// Récupérer les demandes d'échange reçues pour affichage
$demandes_echange_recues = [];
if ($est_chef && $equipe_id) {
    $stmt = $db->prepare("
        SELECT de.*, 
               eq_dem.nom as equipe_demandeur_nom,
               p_dem.titre as projet_demandeur_titre,
               p_rec.titre as projet_receveur_titre
        FROM demandes_echange_projets de
        JOIN equipes eq_dem ON de.equipe_demandeur_id = eq_dem.id
        JOIN projets p_dem ON de.projet_demandeur_id = p_dem.id
        JOIN projets p_rec ON de.projet_receveur_id = p_rec.id
        WHERE de.equipe_receveur_id = ? AND de.statut = 'en_attente'
    ");
    $stmt->execute([$equipe_id]);
    $demandes_echange_recues = $stmt->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Projets — Étudiant</title>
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
        [data-theme="dark"] { --bg: #0a0f1a; --surface: #111827; --border: #2db34a; --text: #2db34a; --text-sec: #39d353; --text-muted: #1a7a32; }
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
        .menu-badge { margin-left:auto; background:var(--green-main); color:white; font-size:10px; border-radius:12px; padding:1px 7px; }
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
        .badge { display:inline-flex; align-items:center; padding:3px 10px; border-radius:20px; font-size:11px; font-weight:600; }
        .badge-success { background:#d1fae5; color:#065f46; }
        .badge-warning { background:#fef3c7; color:#92400e; }
        .badge-danger { background:#fee2e2; color:#991b1b; }
        .badge-info { background:#dbeafe; color:#1e40af; }
        .badge-chef { background:#fbbf24; color:#78350f; }
        .btn { display:inline-flex; align-items:center; gap:5px; padding:6px 14px; border-radius:var(--radius-sm); border:none; cursor:pointer; font-size:12px; font-weight:600; transition:all .2s; text-decoration:none; }
        .btn-green { background:var(--green-main); color:white; }
        .btn-green:hover { background:var(--green-dark); }
        .btn-primary { background:var(--blue-main); color:white; }
        .btn-primary:hover { background:var(--blue-dark); }
        .btn-danger { background:#ef4444; color:white; }
        .btn-danger:hover { background:#dc2626; }
        .btn-sm { padding:4px 10px; font-size:11px; }
        .btn-outline { border:1.5px solid var(--border); background:transparent; color:var(--text); }
        .btn-outline:hover { background:var(--blue-light); }
        .alert { padding:12px 16px; border-radius:12px; margin-bottom:20px; font-size:13px; }
        .alert-success { background:#d1fae5; color:#065f46; border:1px solid #a7f3d0; }
        .alert-error { background:#fee2e2; color:#991b1b; border:1px solid #fecaca; }
        .alert-warning { background:#fef3c7; color:#92400e; border:1px solid #fde68a; }
        .info-semestre { background:var(--blue-light); padding:10px 16px; border-radius:var(--radius-sm); margin-bottom:20px; border-left:4px solid var(--green-main); }
        .info-semestre strong { color:var(--blue-main); }
        .info-equipe { background:var(--bg); padding:10px 16px; border-radius:var(--radius-sm); margin-bottom:20px; border:1px solid var(--border); }
        .drag-container { display:flex; gap:30px; flex-wrap:wrap; }
        .drag-column { flex:1; min-width:280px; background:var(--bg); border-radius:var(--radius-sm); padding:16px; border:2px dashed var(--border); min-height:200px; transition:border-color 0.3s, background 0.3s; }
        .drag-column.drag-over { border-color:var(--green-main); background:var(--blue-light); }
        .drag-column-title { font-weight:600; margin-bottom:12px; display:flex; justify-content:space-between; align-items:center; color:var(--text-sec); }
        .drag-item { background:var(--surface); border:1px solid var(--border); border-radius:8px; padding:10px 14px; margin-bottom:8px; cursor:grab; transition:all 0.2s; display:flex; justify-content:space-between; align-items:center; box-shadow:0 1px 4px rgba(0,0,0,0.05); }
        .drag-item:hover { border-color:var(--green-main); box-shadow:var(--shadow); }
        .drag-item:active { cursor:grabbing; }
        .drag-item.dragging { opacity:0.5; }
        .drag-item .priorite-badge { background:var(--blue-main); color:white; border-radius:50%; width:28px; height:28px; display:flex; align-items:center; justify-content:center; font-size:13px; font-weight:700; flex-shrink:0; margin-right:10px; }
        .drag-item .item-infos { flex:1; }
        .drag-item .item-infos .titre { font-weight:600; font-size:14px; }
        .drag-item .item-infos .detail { font-size:12px; color:var(--text-muted); }
        .drag-item .item-infos .description { font-size:12px; color:var(--text-sec); margin-top:3px; padding:4px 8px; background:var(--bg); border-radius:4px; display:inline-block; }
        .drag-item .btn-remove { background:none; border:none; color:var(--text-muted); cursor:pointer; font-size:16px; padding:4px; transition:color 0.2s; }
        .drag-item .btn-remove:hover { color:#ef4444; }
        .empty-message { color:var(--text-muted); text-align:center; padding:30px 10px; font-style:italic; }
        .btn-soumettre { margin-top:20px; padding:12px 30px; font-size:16px; }
        .btn-soumettre:disabled { opacity:0.5; cursor:not-allowed; }
        .projet-numero { display:inline-block; background:var(--blue-light); color:var(--blue-main); border-radius:50%; width:24px; height:24px; text-align:center; line-height:24px; font-size:12px; font-weight:700; margin-right:8px; }
        .voix-box { background:var(--bg); border-radius:var(--radius-sm); padding:12px 16px; margin-bottom:16px; border:1px solid var(--border); }
        .voix-box .badge { margin-right:4px; }
        .invitation-card { background:var(--bg); border:1px solid var(--border); border-radius:var(--radius-sm); padding:15px; margin-bottom:12px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; }
        .invitation-card:hover { border-color:var(--green-main); }
        .changer-projet-card { background:var(--blue-light); border-left:4px solid var(--green-main); }
        .bandeau-cloture { color:white; padding:12px 20px; border-radius:var(--radius-sm); margin-bottom:20px; display:flex; align-items:center; gap:12px; flex-wrap:wrap; }
        .bandeau-cloture i { font-size:20px; }
        .bandeau-cloture strong { font-weight:700; }
        @media (max-width:768px) { .sidebar { transform:translateX(-100%); } .sidebar.mobile-open { transform:translateX(0); } .main-content { margin-left:0; } .page-inner { padding:16px; } .drag-container { flex-direction:column; } }
            .table-classement { width:100%; border-collapse:collapse; }
        .table-classement th { text-align:left; padding:10px 12px; font-size:12px; text-transform:uppercase; color:var(--text-muted); border-bottom:2px solid var(--border); }
        .table-classement td { padding:10px 12px; border-bottom:1px solid var(--border); font-size:14px; }
        .table-classement tr:hover td { background:var(--bg); }
        .pref-select { padding:6px 10px; border:1.5px solid var(--border); border-radius:8px; background:var(--surface); color:var(--text); font-family:inherit; }
        .priorite-badge-ro { background:var(--blue-main); color:white; border-radius:50%; width:28px; height:28px; display:inline-flex; align-items:center; justify-content:center; font-weight:700; font-size:13px; }
        .ligne-drag { cursor:grab; } .ligne-drag.dragging { opacity:.4; background:var(--blue-light); }
        .grip { color:var(--text-muted); margin-left:8px; }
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

<!-- SIDEBAR -->
<div class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <div class="sb-brand"><img src="logo.png" alt="Logo SupNum" class="sb-logo">
        <div class="sb-brand-text"><div class="sidebar-logo-title">Sup<span>Num</span> <small class="sb-gpis">GPIS</small></div>
        <div class="sidebar-logo-sub">Institut Supérieur du Numérique</div></div></div>
    </div>
    <div class="profile-section">
        <div style="width:44px;height:44px;border-radius:50%;background:white;display:flex;align-items:center;justify-content:center;font-size:20px;font-weight:700;color:var(--blue-dark);">E</div>
        <div class="sidebar-text">
            <div class="profile-name"><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Étudiant') ?></div>
            <?= ie_ligne($db) ?>
            <div class="profile-role">Étudiant <?= $semestre_etudiant ?></div>
        </div>
    </div>
    <?php require_once __DIR__ . '/../config/etudiant_menu.php'; etudiant_menu('projets.php'); ?>
</div>

<!-- MAIN CONTENT -->
<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Projets disponibles</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars(ie_nom($db)) ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
        <div class="page-title">Projets disponibles</div>

        <!-- Bandeau de clôture (fixé en haut, message personnalisé par semestre) -->
        <div class="bandeau-cloture" style="background: <?= $modifications_possibles ? 'var(--green-main)' : '#ef4444' ?>;">
            <i class="fas <?= $modifications_possibles ? 'fa-unlock' : 'fa-lock' ?>"></i>
            <div>
                <?php if ($modifications_possibles): ?>
                    <strong>Période de modification ouverte</strong> – 
                    Vous pouvez changer votre projet ou vos vœux librement jusqu’au 
                    <strong><?= date('d/m/Y H:i', strtotime($date_cloture)) ?></strong> 
                    (Semestre <?= $semestre_etudiant ?>).
                    <?php if ($jours_restants > 0): ?>
                        (Plus que <strong><?= $jours_restants ?> jour(s)</strong>)
                    <?php else: ?>
                        (Dernier jour !)
                    <?php endif; ?>
                <?php else: ?>
                    <strong>Période de modification clôturée</strong> – 
                    Toute modification (projet ou vœux) doit être soumise à l’approbation de l’administration 
                    (Semestre <?= $semestre_etudiant ?>).
                <?php endif; ?>
            </div>
        </div>

        <!-- Info équipe -->
        <div class="info-equipe">
            <i class="fas fa-users"></i>
            <?php if ($equipe_id): ?>
                <strong>Équipe :</strong> <?= htmlspecialchars($equipe_nom) ?>
                <span class="badge <?= $est_chef ? 'badge-chef' : 'badge-info' ?>">
                    <?= $est_chef ? ' Chef' : 'Membre' ?>
                </span>
                <span class="badge badge-info">Statut : <?= $equipe_statut ?></span>
                <span class="badge badge-info">Membres : <?= $nb_membres ?> (minimum 6 pour soumettre)</span>
            <?php else: ?>
                <span style="color:var(--text-muted);">Vous n'êtes pas encore dans une équipe. Rejoignez-en une pour pouvoir postuler.</span>
            <?php endif; ?>
        </div>

        <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <!-- Demandes d'échange reçues -->
        <?php if (!empty($demandes_echange_recues)): ?>
        <div class="card">
            <div class="card-header">
                <span class="card-title"> Demandes d'échange reçues</span>
                <span class="badge badge-warning"><?= count($demandes_echange_recues) ?></span>
            </div>
            <?php foreach ($demandes_echange_recues as $demande): ?>
            <div class="invitation-card">
                <div>
                    <strong><?= htmlspecialchars($demande['equipe_demandeur_nom']) ?></strong>
                    <span style="font-size:13px;color:var(--text-muted);">souhaite échanger son projet</span>
                    <span class="badge badge-info"><?= htmlspecialchars($demande['projet_demandeur_titre']) ?></span>
                    <span style="font-size:13px;color:var(--text-muted);">avec</span>
                    <span class="badge badge-info"><?= htmlspecialchars($demande['projet_receveur_titre']) ?></span>
                    <div style="font-size:11px;color:var(--text-muted);">Demandé le <?= date('d/m/Y à H:i', strtotime($demande['date_demande'])) ?></div>
                </div>
                <div style="display:flex;gap:8px;">
                    <a href="?accepter_echange=<?= $demande['id'] ?>" class="btn btn-green btn-sm" onclick="return confirm('Accepter cet échange ?')"><i class="fas fa-check"></i> Accepter</a>
                    <a href="?refuser_echange=<?= $demande['id'] ?>" class="btn btn-danger btn-sm" onclick="return confirm('Refuser cet échange ?')"><i class="fas fa-times"></i> Refuser</a>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- Vœux déjà soumis -->
        <?php if (!empty($voix_equipe)): ?>
        <div class="card">
            <div class="card-header">
                <span class="card-title">Vœux soumis</span>
                <span class="badge badge-info"><?= count($voix_equipe) ?></span>
            </div>
            <div class="voix-box">
                <?php foreach ($voix_equipe as $v): ?>
                <div style="display:flex; justify-content:space-between; padding:6px 0; border-bottom:1px solid var(--border);">
                    <span><span class="badge badge-info">Priorité <?= $v['priorite'] ?></span> <?= htmlspecialchars(np_titre($v['projet_numero'], $v['projet_titre'])) ?></span>
                    <span class="badge <?= $v['statut'] === 'acceptee' ? 'badge-success' : ($v['statut'] === 'refusee' ? 'badge-danger' : 'badge-warning') ?>"><?= $v['statut'] ?></span>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Changer le projet (chef uniquement) -->
        <?php if ($est_chef && $equipe_id && (!empty($voix_equipe) || $equipe_projet_id)): 
            $projet_actuel_titre = $equipe_projet_id ? $db->query("SELECT titre FROM projets WHERE id = $equipe_projet_id")->fetchColumn() : 'Aucun';
        ?>
        <div class="card changer-projet-card">
            <div class="card-header">
                <span class="card-title"> Changer le projet de mon équipe</span>
                <span class="badge badge-info">Projet actuel : <strong><?= htmlspecialchars($projet_actuel_titre) ?></strong></span>
            </div>
            <form method="POST" style="display:flex; gap:10px; flex-wrap:wrap; align-items:center;">
                <input type="hidden" name="action" value="changer_projet">
                <select name="nouveau_projet" required style="flex:1; min-width:200px; padding:8px 12px; border:1.5px solid var(--border); border-radius:var(--radius-sm); background:var(--surface); color:var(--text);">
                    <option value="">-- Choisir --</option>
                    <?php foreach ($projets as $p): 
                        $occ = $db->query("SELECT nom FROM equipes WHERE projet_id = " . (int)$p['id'] . " AND id != " . (int)$equipe_id . " AND archivee = 0")->fetch();
                        $statut = $occ ? 'occupé par ' . $occ['nom'] : 'libre';
                        $disabled = ($p['id'] == $equipe_projet_id) ? 'disabled' : '';
                    ?>
                        <option value="<?= $p['id'] ?>" <?= $disabled ?>><?= htmlspecialchars($p['titre']) ?> (<?= $statut ?>)</option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-primary">Changer</button>
            </form>
            <div style="font-size:12px;color:var(--text-muted);margin-top:8px;">
                <i class="fas fa-info-circle"></i> 
                <?php if ($modifications_possibles): ?>
                    Si le projet est libre, il vous sera attribué directement. S'il est occupé, une demande d'échange sera envoyée à l'autre équipe.
                <?php else: ?>
                    Toute modification sera soumise à l'approbation de l'administration.
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Classement des projets : UN SEUL tableau (N° fixe + préférence) -->
        <?php if ($semestre_etudiant === 'S1'): ?>
            <div class="card"><p>Les projets débutent à partir de S2.</p></div>
        <?php else:
            $a_voeux = !empty($voix_equipe);
            $pref_existante = [];
            foreach ($voix_equipe as $v) $pref_existante[(int)$v['projet_id']] = (int)$v['priorite'];
            $nb_ok = ($nb_membres >= 6 && $nb_membres <= 8);
            $equipe_soumise = $equipe_id && $equipe_statut !== 'en_attente';
            $peut_classer = $equipe_id && $est_chef && $equipe_soumise && $nb_ok && !$a_voeux;
        ?>
        <div class="card">
            <div class="card-header">
                <span class="card-title">Projets et classement de vos préférences</span>
                <span class="badge badge-info"><?= count($projets) ?> projet(s)</span>
            </div>

            <?php if (!$equipe_id): ?>
                <div class="alert alert-warning"><i class="fas fa-info-circle"></i> Vous devez rejoindre une équipe pour pouvoir classer les projets.</div>
            <?php elseif (!$est_chef): ?>
                <div class="alert alert-warning"><i class="fas fa-info-circle"></i> Seul le chef d'équipe peut classer les projets et soumettre les vœux.</div>
            <?php elseif (!$equipe_soumise): ?>
                <div class="alert alert-warning"><i class="fas fa-lock"></i> <strong>Vous devez d'abord soumettre votre équipe</strong> pour pouvoir classer les projets. Vous pouvez consulter la liste ci-dessous, mais le classement reste bloqué. <a href="equipe.php" class="btn btn-primary btn-sm" style="margin-left:8px;">Aller à « Mon équipe »</a></div>
            <?php elseif ($a_voeux): ?>
                <div class="alert alert-success"><i class="fas fa-check-circle"></i> Vos vœux ont été soumis. Votre classement est affiché ci-dessous (utilisez « Changer le projet » pour une modification).</div>
            <?php elseif (!$nb_ok): ?>
                <div class="alert alert-warning"><i class="fas fa-exclamation-triangle"></i> Votre équipe doit avoir entre <strong>6 et 8 membres</strong> pour classer les projets (actuellement : <strong><?= $nb_membres ?></strong>). <a href="equipe.php" class="btn btn-primary btn-sm" style="margin-left:8px;">Gérer mon équipe</a></div>
            <?php else: ?>
                <div class="info-semestre"><i class="fas fa-info-circle"></i> <strong>Faites glisser (basculer) les lignes</strong> pour classer les projets : le N° du projet ne change jamais, seule la colonne « Ma préférence » change (1 = votre premier choix). Les projets que vous laissez en bas de liste seront attribués en dernier, au hasard si nécessaire.</div>
            <?php endif; ?>

            <?php
                $affiches = $projets;
                if ($a_voeux) usort($affiches, function ($x, $y) use ($pref_existante) { return ($pref_existante[(int)$x['id']] ?? 999) <=> ($pref_existante[(int)$y['id']] ?? 999); });
            ?>
            <form method="POST" id="formVoix">
                <input type="hidden" name="action" value="soumettre_voix">
                <input type="hidden" name="ordre_projets" id="ordreProjets" value="">
                <div class="table-wrap" style="overflow-x:auto;">
                <table class="table-classement" id="tableClassement">
                    <thead><tr><th style="width:70px;">N°</th><th>Projet</th><th>Encadrant(s)</th><th style="width:150px;text-align:center;">Ma préférence</th></tr></thead>
                    <tbody>
                    <?php foreach ($affiches as $pos => $p): $pid = (int)$p['id']; ?>
                        <tr data-id="<?= $pid ?>" <?= $peut_classer ? 'draggable="true" class="ligne-drag"' : '' ?>>
                            <td><span class="projet-numero"><?= $p['numero'] ? (int)$p['numero'] : '—' ?></span></td>
                            <td><strong><?= htmlspecialchars($p['titre']) ?></strong></td>
                            <td><?= htmlspecialchars($p['encadrants']) ?></td>
                            <td style="text-align:center;"><span class="priorite-badge-ro pref-num"><?= $pos + 1 ?></span><?php if ($peut_classer): ?> <i class="fas fa-grip-vertical grip" title="Glissez pour basculer"></i><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($projets)): ?><tr><td colspan="4" style="text-align:center;color:var(--text-muted);">Aucun projet disponible pour le moment.</td></tr><?php endif; ?>
                    </tbody>
                </table>
                </div>
                <?php if ($peut_classer): ?>
                <div style="text-align:center;margin-top:20px;">
                    <button type="submit" class="btn btn-green btn-soumettre" id="btnSoumettre"><i class="fas fa-paper-plane"></i> Soumettre</button>
                </div>
                <?php endif; ?>
            </form>
        </div>
        <?php endif; ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const tbody = document.querySelector('#tableClassement tbody');
    const ordre = document.getElementById('ordreProjets');
    if (!tbody || !tbody.querySelector('.ligne-drag')) return;
    let drag = null;
    function maj() {
        const rows = Array.from(tbody.querySelectorAll('.ligne-drag'));
        rows.forEach(function(r, i) { r.querySelector('.pref-num').textContent = i + 1; });
        ordre.value = rows.map(r => r.dataset.id).join(',');
    }
    tbody.addEventListener('dragstart', function(e) {
        drag = e.target.closest('.ligne-drag'); if (!drag) return;
        e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', drag.dataset.id);
        setTimeout(function() { drag.classList.add('dragging'); }, 0);
    });
    tbody.addEventListener('dragover', function(e) {
        if (!drag) return; e.preventDefault();
        const cible = e.target.closest('.ligne-drag');
        if (!cible || cible === drag) return;
        const r = cible.getBoundingClientRect();
        tbody.insertBefore(drag, (e.clientY - r.top) > r.height / 2 ? cible.nextSibling : cible);
        maj();
    });
    tbody.addEventListener('drop', function(e) { e.preventDefault(); });
    tbody.addEventListener('dragend', function() { if (drag) drag.classList.remove('dragging'); drag = null; maj(); });
    maj();
});

// Sidebar & Theme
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