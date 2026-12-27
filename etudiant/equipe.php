<?php
session_start();
require_once '../config/database.php';
require_once __DIR__ . '/../config/identite_etudiant.php';

// ============================================================
// CHARGEMENT DE PHPMailer (si installé via Composer)
// ============================================================
require_once '../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'etudiant') {
    header('Location: ../login.php');
    exit;
}

$db = getDB();
$user_id = $_SESSION['user_id'];
$message = '';
$error = '';
$warning = '';

// ============================================================
// CONFIGURATION SMTP - À MODIFIER AVOS IDENTIFIANTS
// ============================================================
require_once __DIR__ . '/../config/smtp.php';   // identifiants dans config/smtp.php

// ============================================================
// FONCTION D'ENVOI D'EMAIL AVEC PHPMailer
// ============================================================
function envoyerEmail($destinataire, $sujet, $message) {
    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = SMTP_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = SMTP_USER;
        $mail->Password   = SMTP_PASS;
        $mail->SMTPSecure = SMTP_SECURE;
        $mail->Port       = SMTP_PORT;

        $mail->setFrom(SMTP_USER, 'SupNum GPIS');
        $mail->addAddress($destinataire);
        $mail->isHTML(true);
        $mail->CharSet = 'UTF-8';
        $mail->Subject = $sujet;
        $mail->Body    = $message;

        $mail->send();
        return true;
    } catch (Exception $e) {
        error_log("Erreur PHPMailer : " . $mail->ErrorInfo);
        return false;
    }
}

// ============================================================
// RÉCUPÉRATION DE L'ÉTUDIANT CONNECTÉ
// ============================================================
$stmt = $db->prepare("SELECT id, matricule FROM etudiants WHERE utilisateur_id = ?");
$stmt->execute([$user_id]);
$etudiant = $stmt->fetch();
$etudiant_id = $etudiant['id'] ?? 0;
$matricule_connecte = $etudiant['matricule'] ?? '';

// ============================================================
// DATE DE CLÔTURE DES MODIFICATIONS (par semestre) :
// après soumission, les membres ne peuvent être échangés qu'avant cette date.
// ============================================================
$stmt = $db->prepare("SELECT niveau FROM etudiants WHERE id = ?");
$stmt->execute([$etudiant_id]);
$niveau_etu = $stmt->fetchColumn() ?: '';
$stmt = $db->prepare("SELECT valeur FROM config WHERE cle = ?");
$stmt->execute(['date_cloture_modifications_' . $niveau_etu]);
$date_cloture_eq = $stmt->fetchColumn() ?: date('Y-m-d H:i:s', strtotime('+30 days'));
$periode_modif_ouverte = (new DateTime()) < new DateTime($date_cloture_eq);
/** Une équipe déjà soumise ne peut plus changer de membres après la clôture. */
function equipeVerrouillee($db, $equipe_id, $periode_ouverte) {
    if ($periode_ouverte || !$equipe_id) return false;
    $s = $db->prepare("SELECT statut FROM equipes WHERE id = ?");
    $s->execute([$equipe_id]);
    $st = $s->fetchColumn();
    return $st !== false && $st !== 'en_attente';
}

// ============================================================
// FONCTIONS UTILITAIRES
// ============================================================
/** Le chef est le CRÉATEUR du groupe : il ne change jamais selon les moyennes.
 *  Cette fonction ne répare que le cas où le chef est absent (ou n'est plus membre) : on prend alors le plus ancien membre. */
function mettreAJourChef($db, $equipe_id) {
    $stmt = $db->prepare("SELECT chef_equipe_id FROM equipes WHERE id = ?");
    $stmt->execute([$equipe_id]);
    $chef = $stmt->fetchColumn();
    if ($chef) {
        $stmt = $db->prepare("SELECT COUNT(*) FROM membres_equipe WHERE equipe_id = ? AND etudiant_id = ?");
        $stmt->execute([$equipe_id, $chef]);
        if ($stmt->fetchColumn()) return;
    }
    $stmt = $db->prepare("SELECT etudiant_id FROM membres_equipe WHERE equipe_id = ? ORDER BY date_ajout ASC, id ASC LIMIT 1");
    $stmt->execute([$equipe_id]);
    if ($nouveau = $stmt->fetchColumn()) {
        $db->prepare("UPDATE equipes SET chef_equipe_id = ? WHERE id = ?")->execute([$nouveau, $equipe_id]);
    }
}

function creerDemandeIntegration($db, $equipe_id, $expediteur_id, $destinataire_id) {
    $stmt = $db->prepare("INSERT INTO demandes_integration_equipe (equipe_id, expediteur_id, destinataire_id, statut, date_demande) VALUES (?, ?, ?, 'en_attente', NOW())");
    return $stmt->execute([$equipe_id, $expediteur_id, $destinataire_id]);
}

// ============================================================
// CRÉATION D'ÉQUIPE
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'creer') {
    $nom = '';
    if ($etudiant_id == 0) {
        $error = "Vous n'êtes pas reconnu comme étudiant. Veuillez vous reconnecter.";
    } else {
        $stmt = $db->prepare("SELECT COUNT(*) FROM membres_equipe me JOIN equipes ea ON ea.id = me.equipe_id AND ea.archivee = 0 WHERE me.etudiant_id = ?");
        $stmt->execute([$etudiant_id]);
        if ($stmt->fetchColumn() > 0) {
            $error = "Vous êtes déjà membre d'une équipe. Vous ne pouvez pas en créer une autre.";
        } else {
            try {
                // Nom automatique : plus petit numéro Gn libre (G1, G2, G3…) — un numéro libéré est réutilisé
                $db->query("SELECT GET_LOCK('supnum_nom_equipe', 5)");
                $pris = [];
                foreach ($db->query("SELECT nom FROM equipes WHERE archivee = 0")->fetchAll(PDO::FETCH_COLUMN) as $n) {
                    if (preg_match('/^G(\d+)$/', trim($n), $mm)) $pris[(int)$mm[1]] = true;
                }
                $k = 1; while (isset($pris[$k])) $k++;
                $nom = 'G' . $k;
                $stmt = $db->query("SHOW COLUMNS FROM equipes");
                $colonnes = $stmt->fetchAll(PDO::FETCH_COLUMN);
                $fields = ['nom', 'chef_equipe_id'];
                $placeholders = ['?', 'NULL'];
                $values = [$nom];
                if (in_array('statut', $colonnes)) {
                    $fields[] = 'statut';
                    $placeholders[] = '?';
                    $values[] = 'en_attente';
                }
                if (in_array('projet_id', $colonnes)) {
                    $fields[] = 'projet_id';
                    $placeholders[] = 'NULL';
                }
                if (in_array('date_creation', $colonnes)) {
                    $fields[] = 'date_creation';
                    $placeholders[] = 'NOW()';
                }
                $sql = "INSERT INTO equipes (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $placeholders) . ")";
                $stmt = $db->prepare($sql);
                $stmt->execute($values);
                $nouvel_id = $db->lastInsertId();
                $db->beginTransaction();
                $stmt = $db->prepare("INSERT INTO membres_equipe (equipe_id, etudiant_id) VALUES (?, ?)");
                $stmt->execute([$nouvel_id, $etudiant_id]);
                $db->prepare("UPDATE equipes SET chef_equipe_id = ? WHERE id = ?")->execute([$etudiant_id, $nouvel_id]);   // le créateur est le chef
                $db->commit();
                $db->query("SELECT RELEASE_LOCK('supnum_nom_equipe')");
                $_SESSION['flash_message'] = "Équipe créée avec succès : vous êtes le groupe " . $nom . " !";
                header('Location: equipe.php');
                exit;
            } catch (Exception $e) {
                if ($db->inTransaction()) $db->rollBack();
                try { $db->query("SELECT RELEASE_LOCK('supnum_nom_equipe')"); } catch (Exception $e2) {}
                $error = "Erreur lors de la création : " . msg_erreur($e);
            }
        }
    }
}

// Afficher message flash
if (isset($_SESSION['flash_message'])) {
    $message = $_SESSION['flash_message'];
    unset($_SESSION['flash_message']);
}

// ============================================================
// RÉCUPÉRATION DE L'ÉQUIPE DE L'ÉTUDIANT
// ============================================================
$stmt = $db->prepare("SELECT me.equipe_id FROM membres_equipe me JOIN equipes ea ON ea.id = me.equipe_id AND ea.archivee = 0 WHERE me.etudiant_id = ? ORDER BY me.id DESC LIMIT 1");
$stmt->execute([$etudiant_id]);
$membre = $stmt->fetch();
$equipe_id = $membre['equipe_id'] ?? 0;

$est_chef = false;
$equipe = null;
$membres = [];
$nb_membres = 0;

if ($equipe_id > 0) {
    $stmt = $db->prepare("SELECT * FROM equipes WHERE id = ?");
    $stmt->execute([$equipe_id]);
    $equipe = $stmt->fetch();
    if (!$equipe) {
        $stmt = $db->prepare("DELETE FROM membres_equipe WHERE etudiant_id = ? AND equipe_id = ?");
        $stmt->execute([$etudiant_id, $equipe_id]);
        $equipe_id = 0;
        $error = "Une incohérence a été détectée (votre équipe n'existe plus). Nous avons nettoyé votre profil. Vous pouvez maintenant créer une nouvelle équipe.";
    } else {
        if ($equipe && $equipe['chef_equipe_id'] == $etudiant_id) {
            $est_chef = true;
        }
        $stmt = $db->prepare("
            SELECT u.nom, u.prenom, u.email, et.matricule, et.moyenne_bac,
                   COALESCE(et.moyenne_bac, 0) AS moyenne_ref,
                   et.id as etudiant_id
            FROM membres_equipe me
            JOIN etudiants et ON me.etudiant_id = et.id
            JOIN utilisateurs u ON et.utilisateur_id = u.id
            WHERE me.equipe_id = ?
            ORDER BY moyenne_ref DESC
        ");
        $stmt->execute([$equipe_id]);
        $membres = $stmt->fetchAll();
        $nb_membres = count($membres);
    }
}

// ============================================================
// ÉQUIPE SOUMISE MAIS DEVENUE INCOMPLÈTE (un membre est parti) :
// on repasse en « en_attente » pour pouvoir inviter un remplaçant
// et resoumettre l'équipe.
// ============================================================
if (!empty($equipe) && $equipe['statut'] === 'soumise' && $nb_membres < 6) {
    $db->prepare("UPDATE equipes SET statut = 'en_attente' WHERE id = ?")->execute([$equipe_id]);
    $equipe['statut'] = 'en_attente';
}

$equipe_verrouillee = !empty($equipe) && $equipe['statut'] !== 'en_attente' && !$periode_modif_ouverte;

// Inviter possible tant que l'équipe n'est pas pleine, même après soumission
// (une équipe validée ne peut inviter que si elle est repassée sous 6 membres).
$peut_inviter = $est_chef && !empty($equipe) && $nb_membres < 8 && !$equipe_verrouillee
    && ($equipe['statut'] !== 'validee' || $nb_membres < 6);

// ============================================================
// DEMANDER L'INTÉGRATION (CHEF) – AVEC MATRICULE DU CHEF DANS L'EMAIL
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'demander_integration') {
    if (!$est_chef) {
        $error = "Seul le chef d'équipe peut inviter.";
    } elseif ($nb_membres >= 8) {
        $error = "L'équipe est pleine (maximum 8 membres).";
    } elseif ($equipe_verrouillee) {
        $error = "La date de clôture des modifications est dépassée : les membres de l'équipe ne peuvent plus être changés.";
    } elseif ($equipe['statut'] === 'validee' && $nb_membres >= 6) {
        $error = "L'équipe est déjà validée et complète. Vous ne pouvez plus inviter.";
    } else {
        $email_invite = trim($_POST['email_invite'] ?? '');
        if (empty($email_invite)) {
            $error = "Veuillez entrer un email.";
        } elseif (!filter_var($email_invite, FILTER_VALIDATE_EMAIL)) {
            $error = "Veuillez entrer un email valide.";
        } else {
            $stmt = $db->prepare("
                SELECT u.id as utilisateur_id, et.id as etudiant_id, et.matricule, u.nom, u.prenom, u.email
                FROM utilisateurs u
                JOIN etudiants et ON u.id = et.utilisateur_id
                WHERE u.email = ? AND u.role = 'etudiant'
            ");
            $stmt->execute([$email_invite]);
            $invite = $stmt->fetch();
            if (!$invite) {
                $error = "Aucun étudiant trouvé avec cet email.";
            } else {
                $invite_etudiant_id = $invite['etudiant_id'];
                $invite_utilisateur_id = $invite['utilisateur_id'];
                $invite_nom_complet = $invite['prenom'] . ' ' . $invite['nom'] . ' (' . $invite['matricule'] . ')';
                
                $stmt = $db->prepare("SELECT id FROM demandes_integration_equipe WHERE equipe_id = ? AND destinataire_id = ? AND statut = 'en_attente'");
                $stmt->execute([$equipe_id, $invite_etudiant_id]);
                if ($stmt->fetch()) {
                    $error = "Une demande d'intégration est déjà en attente pour cet étudiant.";
                } else {
                    $stmt = $db->prepare("SELECT COUNT(*) FROM membres_equipe me JOIN equipes ea ON ea.id = me.equipe_id AND ea.archivee = 0 WHERE me.etudiant_id = ?");
                    $stmt->execute([$invite_etudiant_id]);
                    $deja_dans_equipe = $stmt->fetchColumn() > 0;
                    
                    if (creerDemandeIntegration($db, $equipe_id, $etudiant_id, $invite_etudiant_id)) {
                        // Notification interne
                        $stmt = $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu) VALUES (?, 'integration', 'Demande d\'intégration à une équipe', ?, 0)");
                        $msg_notif = "Le chef de l'équipe '" . htmlspecialchars($equipe['nom']) . "', " . htmlspecialchars(ie_complet($db)) . ", vous a invité à rejoindre l'équipe.";
                        if ($deja_dans_equipe) {
                            $msg_notif .= " (Vous êtes actuellement dans une autre équipe ; si vous acceptez, vous quitterez automatiquement celle-ci.)";
                        }
                        $stmt->execute([$invite_utilisateur_id, $msg_notif]);
                        
                        // Envoi d'email avec PHPMailer
                        $sujet = "Invitation à rejoindre l'équipe " . $equipe['nom'];
                        $corps = "
                            <html>
                            <head><meta charset='UTF-8'></head>
                            <body style='font-family: Arial, sans-serif;'>
                                <h2>Invitation à rejoindre une équipe</h2>
                                <p>Bonjour " . htmlspecialchars($invite['prenom'] . ' ' . $invite['nom']) . ",</p>
                                <p>Le chef d'équipe <strong>" . htmlspecialchars(trim(($_SESSION['user_prenom'] ?? '') . ' ' . ($_SESSION['user_nom'] ?? ''))) . "</strong> (matricule : <strong>{$matricule_connecte}</strong>) vous a invité à rejoindre l'équipe <strong>" . htmlspecialchars($equipe['nom']) . "</strong> sur la plateforme SupNum.</p>
                                <p>Pour répondre à cette invitation, connectez-vous à votre espace étudiant et rendez-vous dans la section <strong>Mon équipe</strong>.</p>
                                <p>Vous y trouverez la demande en attente.</p>
                                <br>
                                <p>Cordialement,<br>L'équipe SupNum</p>
                            </body>
                            </html>
                        ";
                        $email_envoye = envoyerEmail($invite['email'], $sujet, $corps);
                        
                        if ($deja_dans_equipe) {
                            $warning = " L'étudiant est déjà dans une équipe. Il devra quitter son ancienne équipe pour rejoindre la vôtre. En attente de sa réponse. ";
                            $warning .= ($email_envoye ? "Un email lui a été envoyé." : "L'envoi de l'email a échoué. Vérifiez les logs.");
                        } else {
                            $message = "✅ Demande d'intégration envoyée à $invite_nom_complet. " . ($email_envoye ? "Un email lui a été envoyé." : "L'envoi de l'email a échoué. Vérifiez les logs.");
                        }
                    } else {
                        $error = "Erreur lors de l'envoi de la demande d'intégration.";
                    }
                }
            }
        }
    }
}

// ============================================================
// ACCEPTER UNE DEMANDE D'INTÉGRATION
// ============================================================
if (isset($_GET['accepter_demande'])) {
    $demande_id = intval($_GET['accepter_demande']);
    $stmt = $db->prepare("SELECT * FROM demandes_integration_equipe WHERE id = ? AND destinataire_id = ? AND statut = 'en_attente'");
    $stmt->execute([$demande_id, $etudiant_id]);
    $demande = $stmt->fetch();
    if ($demande) {
        $stmt = $db->prepare("SELECT COUNT(*) FROM membres_equipe WHERE equipe_id = ?");
        $stmt->execute([$demande['equipe_id']]);
        $ancienne_verr = false;
        $sa = $db->prepare("SELECT me.equipe_id FROM membres_equipe me JOIN equipes ea ON ea.id = me.equipe_id AND ea.archivee = 0 WHERE me.etudiant_id = ? ORDER BY me.id DESC LIMIT 1");
        $sa->execute([$etudiant_id]);
        $anc = $sa->fetchColumn();
        if ($anc) $ancienne_verr = equipeVerrouillee($db, $anc, $periode_modif_ouverte);
        if ($stmt->fetchColumn() >= 8) {
            $error = "L'équipe est pleine (maximum 8 membres).";
        } elseif (equipeVerrouillee($db, $demande['equipe_id'], $periode_modif_ouverte) || $ancienne_verr) {
            $error = "La date de clôture des modifications est dépassée : cet échange de membre n'est plus possible.";
        } else {
            $stmt = $db->prepare("SELECT me.equipe_id FROM membres_equipe me JOIN equipes ea ON ea.id = me.equipe_id AND ea.archivee = 0 WHERE me.etudiant_id = ? ORDER BY me.id DESC LIMIT 1");
            $stmt->execute([$etudiant_id]);
            $ancienne = $stmt->fetch();
            $ancienne_equipe_id = $ancienne ? $ancienne['equipe_id'] : null;
            if ($ancienne_equipe_id) {
                $stmt = $db->prepare("DELETE FROM membres_equipe WHERE etudiant_id = ? AND equipe_id = ?");
                $stmt->execute([$etudiant_id, $ancienne_equipe_id]);
                mettreAJourChef($db, $ancienne_equipe_id);
            }
            $stmt = $db->prepare("INSERT INTO membres_equipe (equipe_id, etudiant_id) VALUES (?, ?)");
            $stmt->execute([$demande['equipe_id'], $etudiant_id]);
            mettreAJourChef($db, $demande['equipe_id']);
            $stmt = $db->prepare("UPDATE demandes_integration_equipe SET statut = 'acceptee', date_reponse = NOW() WHERE id = ?");
            $stmt->execute([$demande_id]);
            // Notifier le chef
            $stmt = $db->prepare("SELECT expediteur_id FROM demandes_integration_equipe WHERE id = ?");
            $stmt->execute([$demande_id]);
            $expediteur = $stmt->fetch();
            if ($expediteur) {
                $stmt = $db->prepare("SELECT utilisateur_id FROM etudiants WHERE id = ?");
                $stmt->execute([$expediteur['expediteur_id']]);
                $chef_utilisateur = $stmt->fetch();
                if ($chef_utilisateur) {
                    $stmt = $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu) VALUES (?, 'integration', 'Demande acceptée', ?, 0)");
                    $stmt->execute([$chef_utilisateur['utilisateur_id'], "Votre demande d'intégration a été acceptée par " . ie_complet($db) . '.']);
                }
            }
            $_SESSION['flash_message'] = "✅ Vous avez rejoint l'équipe avec succès !";
            header('Location: equipe.php');
            exit;
        }
    } else {
        $error = "Demande d'intégration invalide ou déjà traitée.";
    }
}

// ============================================================
// REFUSER UNE DEMANDE D'INTÉGRATION
// ============================================================
if (isset($_GET['refuser_demande'])) {
    $demande_id = intval($_GET['refuser_demande']);
    $stmt = $db->prepare("SELECT * FROM demandes_integration_equipe WHERE id = ? AND destinataire_id = ? AND statut = 'en_attente'");
    $stmt->execute([$demande_id, $etudiant_id]);
    $demande = $stmt->fetch();
    if ($demande) {
        $stmt = $db->prepare("UPDATE demandes_integration_equipe SET statut = 'refusee', date_reponse = NOW() WHERE id = ?");
        $stmt->execute([$demande_id]);
        $_SESSION['flash_message'] = "❌ Demande d'intégration refusée.";
        header('Location: equipe.php');
        exit;
    }
}

// ============================================================
// QUITTER L'ÉQUIPE
// ============================================================
if (isset($_GET['quitter'])) {
    if ($equipe_verrouillee) {
        $error = "La date de clôture des modifications est dépassée : vous ne pouvez plus quitter une équipe déjà soumise.";
    } elseif (!$est_chef) {
        $stmt = $db->prepare("DELETE FROM membres_equipe WHERE equipe_id = ? AND etudiant_id = ?");
        $stmt->execute([$equipe_id, $etudiant_id]);
        mettreAJourChef($db, $equipe_id);
        // Équipe soumise devenue incomplète : on rouvre l'invitation
        $stmt = $db->prepare("SELECT COUNT(*) FROM membres_equipe WHERE equipe_id = ?");
        $stmt->execute([$equipe_id]);
        if ($stmt->fetchColumn() < 6) {
            $db->prepare("UPDATE equipes SET statut = 'en_attente' WHERE id = ? AND statut = 'soumise'")->execute([$equipe_id]);
        }
        $_SESSION['flash_message'] = "✅ Vous avez quitté l'équipe.";
        header('Location: equipe.php');
        exit;
    } else {
        $error = "Le chef d'équipe ne peut pas quitter, il doit supprimer l'équipe.";
    }
}

// ============================================================
// RETIRER UN MEMBRE (CHEF) — pour l'échanger contre un autre étudiant
// Possible avant la soumission, et après la soumission jusqu'à la clôture.
// Si l'équipe passe sous 6 membres, elle repasse « en attente » (l'administrateur ne la voit plus)
// jusqu'à ce que le chef invite un remplaçant et la resoumette.
// ============================================================
if (isset($_GET['retirer'])) {
    $cible = intval($_GET['retirer']);
    if (!$est_chef || empty($equipe)) {
        $error = "Seul le chef peut retirer un membre.";
    } elseif ($equipe_verrouillee) {
        $error = "La date de clôture des modifications est dépassée : les membres ne peuvent plus être échangés.";
    } elseif ($cible === (int)$etudiant_id) {
        $error = "Le chef ne peut pas se retirer lui-même.";
    } else {
        $stmt = $db->prepare("SELECT COUNT(*) FROM membres_equipe WHERE equipe_id = ? AND etudiant_id = ?");
        $stmt->execute([$equipe_id, $cible]);
        if (!$stmt->fetchColumn()) {
            $error = "Cet étudiant ne fait pas partie de votre équipe.";
        } else {
            $db->prepare("DELETE FROM membres_equipe WHERE equipe_id = ? AND etudiant_id = ?")->execute([$equipe_id, $cible]);
            $stmt = $db->prepare("SELECT COUNT(*) FROM membres_equipe WHERE equipe_id = ?");
            $stmt->execute([$equipe_id]);
            if ($stmt->fetchColumn() < 6) {
                $db->prepare("UPDATE equipes SET statut = 'en_attente' WHERE id = ? AND statut IN ('soumise','validee')")->execute([$equipe_id]);
            }
            $stmt = $db->prepare("SELECT utilisateur_id FROM etudiants WHERE id = ?");
            $stmt->execute([$cible]);
            if ($uid_c = $stmt->fetchColumn()) {
                $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu) VALUES (?, 'equipe', 'Retiré de l\'équipe', ?, 0)")
                   ->execute([$uid_c, "Le chef de l'équipe " . $equipe['nom'] . ', ' . ie_complet($db) . ", vous a retiré de l'équipe. Vous pouvez en créer une autre ou accepter une invitation."]);
            }
            $_SESSION['flash_message'] = "✅ Membre retiré. Vous pouvez maintenant inviter un remplaçant.";
            header('Location: equipe.php');
            exit;
        }
    }
}

// ============================================================
// SUPPRIMER L'ÉQUIPE (CHEF UNIQUEMENT)
// ============================================================
if (isset($_GET['supprimer']) && $est_chef) {
    $stmt = $db->prepare("DELETE FROM equipes WHERE id = ? AND chef_equipe_id = ?");
    $stmt->execute([$equipe_id, $etudiant_id]);
    $_SESSION['flash_message'] = "Équipe supprimée.";
    header('Location: equipe.php');
    exit;
}

// ============================================================
// SOUMETTRE L'ÉQUIPE (CHEF UNIQUEMENT)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'soumettre') {
    if (!$est_chef) {
        $error = "Seul le chef peut soumettre l'équipe.";
    } elseif ($nb_membres < 6) {
        $error = "L'équipe doit avoir au moins 6 membres pour être soumise.";
    } elseif ($nb_membres > 8) {
        $error = "L'équipe ne peut pas dépasser 8 membres.";
    } else {
        if ($equipe['statut'] !== 'en_attente') {
            $error = "L'équipe a déjà été soumise.";
        } else {
            $stmt = $db->prepare("UPDATE equipes SET statut = 'soumise' WHERE id = ?");
            $stmt->execute([$equipe_id]);
            $_SESSION['flash_message'] = "✅ Équipe soumise avec succès !";
            header('Location: equipe.php');
            exit;
        }
    }
}

// ============================================================
// ÉCHANGE D'UN ÉTUDIANT ENTRE DEUX GROUPES (G1 <-> G2)
//  - avant la clôture : l'autre chef accepte/refuse, l'échange est immédiat
//  - après la clôture : l'autre chef accepte, puis l'administrateur approuve
// ============================================================
require_once '../config/echange_membres.php';
em_installer($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'demander_echange_membre') {
    $mon = intval($_POST['mon_membre'] ?? 0);
    $eq_c = intval($_POST['equipe_cible'] ?? 0);
    $mb_c = intval($_POST['membre_cible'] ?? 0);
    $chk = $db->prepare("SELECT COUNT(*) FROM membres_equipe WHERE equipe_id = ? AND etudiant_id = ?");
    if (!$est_chef || empty($equipe)) {
        $error = "Seul le chef d'équipe peut demander un échange de membre.";
    } elseif (!$eq_c || $eq_c === (int)$equipe_id) {
        $error = "Choisissez un autre groupe.";
    } else {
        $chk->execute([$equipe_id, $mon]); $ok1 = $chk->fetchColumn();
        $chk->execute([$eq_c, $mb_c]);     $ok2 = $chk->fetchColumn();
        $niv = $db->prepare("SELECT niveau FROM etudiants WHERE id = ?");
        $niv->execute([$mon]); $n1 = $niv->fetchColumn();
        $niv->execute([$mb_c]); $n2 = $niv->fetchColumn();
        $dup = $db->prepare("SELECT COUNT(*) FROM demandes_echange_membres WHERE statut IN ('en_attente','attente_admin') AND (etudiant_demandeur_id IN (?,?) OR etudiant_receveur_id IN (?,?))");
        $dup->execute([$mon, $mb_c, $mon, $mb_c]);
        $chc = $db->prepare("SELECT chef_equipe_id FROM equipes WHERE id = ?"); $chc->execute([$eq_c]); $chef_cible = (int)$chc->fetchColumn();
        if ($mon === (int)$etudiant_id || $mb_c === $chef_cible) {
            $error = "Le chef (créateur du groupe) ne peut pas être échangé.";
        } elseif (!$ok1 || !$ok2) {
            $error = "Sélection invalide : chaque étudiant doit appartenir à son groupe.";
        } elseif ($n1 !== $n2) {
            $error = "Les deux étudiants doivent être du même semestre.";
        } elseif ($dup->fetchColumn() > 0) {
            $error = "Une demande d'échange est déjà en cours pour l'un de ces étudiants.";
        } else {
            $db->prepare("INSERT INTO demandes_echange_membres (equipe_demandeur_id, equipe_receveur_id, etudiant_demandeur_id, etudiant_receveur_id, statut) VALUES (?, ?, ?, ?, 'en_attente')")
               ->execute([$equipe_id, $eq_c, $mon, $mb_c]);
            em_notifier($db, em_user_chef($db, $eq_c), "Demande d'échange de membre",
                "Le groupe " . $equipe['nom'] . " propose d'échanger " . em_nom_etudiant($db, $mon) . " contre " . em_nom_etudiant($db, $mb_c) . " (de votre groupe). Répondez depuis « Mon équipe ».");
            $_SESSION['flash_message'] = "✅ Demande envoyée au chef du groupe " . em_nom_equipe($db, $eq_c) . ".";
            header('Location: equipe.php'); exit;
        }
    }
}

foreach (['accepter_echange', 'refuser_echange', 'annuler_echange'] as $act) {
    if (!isset($_GET[$act])) continue;
    $did = intval($_GET[$act]);
    $q = $db->prepare("SELECT * FROM demandes_echange_membres WHERE id = ? AND statut = 'en_attente'");
    $q->execute([$did]);
    $d = $q->fetch();
    if (!$d) { $error = "Demande d'échange introuvable ou déjà traitée."; break; }
    $mon_eq = (int)$equipe_id;
    $est_chef_receveur = $est_chef && $mon_eq === (int)$d['equipe_receveur_id'];
    $est_chef_demandeur = $est_chef && $mon_eq === (int)$d['equipe_demandeur_id'];
    if ($act === 'annuler_echange') {
        if (!$est_chef_demandeur) { $error = "Seul le chef demandeur peut annuler."; break; }
        $db->prepare("UPDATE demandes_echange_membres SET statut = 'annulee', date_reponse = NOW() WHERE id = ?")->execute([$did]);
        $_SESSION['flash_message'] = "Demande annulée.";
    } elseif (!$est_chef_receveur) {
        $error = "Seul le chef du groupe concerné peut répondre à cette demande."; break;
    } elseif ($act === 'refuser_echange') {
        $db->prepare("UPDATE demandes_echange_membres SET statut = 'refusee', date_reponse = NOW() WHERE id = ?")->execute([$did]);
        em_notifier($db, em_user_chef($db, $d['equipe_demandeur_id']), "Échange de membre refusé",
            "Le groupe " . em_nom_equipe($db, $d['equipe_receveur_id']) . " a refusé l'échange de " . em_nom_etudiant($db, $d['etudiant_demandeur_id']) . " contre " . em_nom_etudiant($db, $d['etudiant_receveur_id']) . ".");
        $_SESSION['flash_message'] = "Demande refusée.";
    } else { // accepter
        if ($periode_modif_ouverte) {
            [$ok, $raison] = em_executer($db, $d);
            if (!$ok) { $error = $raison; break; }
            $db->prepare("UPDATE demandes_echange_membres SET statut = 'acceptee', date_reponse = NOW() WHERE id = ?")->execute([$did]);
            em_notifier_fin($db, $d, 'accepté par les deux chefs');
            $_SESSION['flash_message'] = "✅ Échange effectué.";
        } else {
            $db->prepare("UPDATE demandes_echange_membres SET statut = 'attente_admin', date_reponse = NOW() WHERE id = ?")->execute([$did]);
            em_notifier_admins($db, "Échange de membres à valider",
                "Les groupes " . em_nom_equipe($db, $d['equipe_demandeur_id']) . " et " . em_nom_equipe($db, $d['equipe_receveur_id']) . " demandent d'échanger " . em_nom_etudiant($db, $d['etudiant_demandeur_id']) . " et " . em_nom_etudiant($db, $d['etudiant_receveur_id']) . " (après la clôture).");
            em_notifier($db, em_user_chef($db, $d['equipe_demandeur_id']), "Échange accepté — validation requise",
                "L'autre groupe a accepté. La date de clôture étant dépassée, l'administrateur doit maintenant approuver l'échange.");
            $_SESSION['flash_message'] = "Accepté. La clôture étant dépassée, l'administrateur doit approuver l'échange.";
        }
    }
    header('Location: equipe.php'); exit;
}

// Données pour l'affichage (chef uniquement)
$echanges_recus = []; $echanges_hist = []; $autres_equipes = [];
if ($est_chef && !empty($equipe)) {
    $q = $db->prepare("SELECT * FROM demandes_echange_membres WHERE equipe_receveur_id = ? AND statut = 'en_attente' ORDER BY id DESC");
    $q->execute([$equipe_id]); $echanges_recus = $q->fetchAll();
    $q = $db->prepare("SELECT * FROM demandes_echange_membres WHERE equipe_demandeur_id = ? OR (equipe_receveur_id = ? AND statut <> 'en_attente') ORDER BY id DESC LIMIT 10");
    $q->execute([$equipe_id, $equipe_id]); $echanges_hist = $q->fetchAll();
    $q = $db->prepare("SELECT e.id AS eid, e.nom AS enom, et.id AS mid, u.prenom, u.nom, et.matricule
        FROM equipes e JOIN membres_equipe me ON me.equipe_id = e.id JOIN etudiants et ON et.id = me.etudiant_id JOIN utilisateurs u ON u.id = et.utilisateur_id
        WHERE e.id <> ? AND e.archivee = 0 AND et.id <> COALESCE(e.chef_equipe_id, 0) AND et.niveau = (SELECT niveau FROM etudiants WHERE id = ?) ORDER BY e.nom, u.nom");
    $q->execute([$equipe_id, $etudiant_id]);
    foreach ($q->fetchAll() as $r) {
        $autres_equipes[$r['eid']]['nom'] = $r['enom'];
        $autres_equipes[$r['eid']]['membres'][] = ['id' => (int)$r['mid'], 'nom' => $r['prenom'] . ' ' . $r['nom'] . ' (' . $r['matricule'] . ')'];
    }
}

// ============================================================
// RÉCUPÉRATION DES INVITATIONS ET DEMANDES
// ============================================================
$demandes_recues = [];
if ($etudiant_id) {
    $stmt = $db->prepare("
        SELECT d.*, e.nom as equipe_nom, u.nom as expediteur_nom, u.prenom as expediteur_prenom, et.matricule as expediteur_matricule,
               (SELECT COUNT(*) FROM membres_equipe me JOIN equipes ea ON ea.id = me.equipe_id AND ea.archivee = 0 WHERE me.etudiant_id = ?) AS est_dans_equipe
        FROM demandes_integration_equipe d
        JOIN equipes e ON d.equipe_id = e.id AND e.archivee = 0
        JOIN etudiants et ON d.expediteur_id = et.id
        JOIN utilisateurs u ON et.utilisateur_id = u.id
        WHERE d.destinataire_id = ? AND d.statut = 'en_attente'
        ORDER BY d.date_demande DESC
    ");
    $stmt->execute([$etudiant_id, $etudiant_id]);
    $demandes_recues = $stmt->fetchAll();
}

$demandes_envoyees = [];
if ($est_chef) {
    $stmt = $db->prepare("
        SELECT d.*, u.nom as destinataire_nom, u.prenom as destinataire_prenom, et.matricule as destinataire_matricule, u.email as destinataire_email,
               (SELECT COUNT(*) FROM membres_equipe me JOIN equipes ea ON ea.id = me.equipe_id AND ea.archivee = 0 WHERE me.etudiant_id = d.destinataire_id) AS est_dans_equipe
        FROM demandes_integration_equipe d
        JOIN etudiants et ON d.destinataire_id = et.id
        JOIN utilisateurs u ON et.utilisateur_id = u.id
        WHERE d.equipe_id = ? AND d.expediteur_id = ?
        ORDER BY d.date_demande DESC
    ");
    $stmt->execute([$equipe_id, $etudiant_id]);
    $demandes_envoyees = $stmt->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mon équipe — Étudiant</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        /* ===== STYLES ===== */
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
        .page-title { font-size:22px; font-weight:700; color:var(--text); margin-bottom:22px; }
        .card { background:var(--surface); border:1px solid var(--border); border-radius:var(--radius); padding:20px; margin-bottom:18px; }
        .card-header { display:flex; justify-content:space-between; align-items:center; margin-bottom:16px; padding-bottom:12px; border-bottom:2px solid var(--border); }
        .card-title { font-size:16px; font-weight:700; color:var(--text); }
        .badge { display:inline-flex; align-items:center; padding:3px 10px; border-radius:20px; font-size:11px; font-weight:600; }
        .badge-success { background:#d1fae5; color:#065f46; }
        .badge-warning { background:#fef3c7; color:#92400e; }
        .badge-danger { background:#fee2e2; color:#991b1b; }
        .badge-info { background:#dbeafe; color:#1e40af; }
        .badge-chef { background:#fbbf24; color:#78350f; }
        .btn { display:inline-flex; align-items:center; gap:5px; padding:6px 14px; border-radius:var(--radius-sm); border:none; cursor:pointer; font-size:12px; font-weight:600; transition:all .2s; text-decoration:none; }
        .btn-green { background:var(--green-main); color:white; }
        .btn-green:hover { background:var(--green-dark); }
        .btn-danger { background:#ef4444; color:white; }
        .btn-danger:hover { background:#dc2626; }
        .btn-sm { padding:4px 10px; font-size:11px; }
        .alert { padding:12px 16px; border-radius:12px; margin-bottom:20px; font-size:13px; }
        .alert-success { background:#d1fae5; color:#065f46; border:1px solid #a7f3d0; }
        .alert-error { background:#fee2e2; color:#991b1b; border:1px solid #fecaca; }
        .alert-warning { background:#fef3c7; color:#92400e; border:1px solid #fde68a; }
        .form-group { margin-bottom:14px; }
        .form-group label { display:block; margin-bottom:5px; font-size:13px; font-weight:600; color:var(--text-sec); }
        .form-group input { width:100%; padding:10px 12px; border:1.5px solid var(--border); border-radius:var(--radius-sm); background:var(--bg); color:var(--text); font-family:inherit; }
        .form-group input:focus { outline:none; border-color:var(--green-main); }
        .membre-row { display:flex; align-items:center; justify-content:space-between; padding:10px 14px; border:1px solid var(--border); border-radius:10px; margin-bottom:8px; background:var(--bg); }
        .membre-name { font-weight:600; }
        .membre-moyenne { font-size:13px; color:var(--text-muted); }
        .empty-state { text-align:center; padding:40px; color:var(--text-muted); }
        .empty-state i { font-size:48px; margin-bottom:16px; opacity:0.3; }
        .invitation-card { background:var(--bg); border:1px solid var(--border); border-radius:var(--radius-sm); padding:15px; margin-bottom:12px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; }
        .invitation-card:hover { border-color:var(--green-main); }
        .btn-creer { padding: 2px 10px; font-size: 11px; line-height: 1.2; }
        .warning-badge { background:#fef3c7; color:#92400e; border:1px solid #fde68a; border-radius:4px; padding:2px 8px; font-size:11px; }
        @media (max-width:768px) { .sidebar { transform:translateX(-100%); } .sidebar.mobile-open { transform:translateX(0); } .main-content { margin-left:0; } .page-inner { padding:16px; } }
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
        <div style="width:44px;height:44px;border-radius:50%;background:white;display:flex;align-items:center;justify-content:center;font-size:20px;font-weight:700;color:var(--blue-dark);">E</div>
        <div class="sidebar-text">
            <div class="profile-name"><?= htmlspecialchars($_SESSION['user_nom'] ?? 'Étudiant') ?></div>
            <?= ie_ligne($db) ?>
            <div class="profile-role">Étudiant</div>
        </div>
    </div>
    <?php require_once __DIR__ . '/../config/etudiant_menu.php'; etudiant_menu('equipe.php'); ?>
</div>

<div class="main-content" id="mainContent">
    <nav class="navbar">
        <div class="navbar-left">
            <button class="toggle-btn" id="toggleBtn"><i class="fas fa-bars"></i></button>
            <div class="nb-brand"><img src="logo.png" alt="Logo SupNum" class="nb-logo"><div class="breadcrumb">SupNum GPIS / <span>Mon équipe</span></div></div>
        </div>
        <div class="navbar-right">
            <button class="toggle-btn" id="themeBtn"><i class="fas fa-moon"></i></button>
            <div class="user-info">
                <span><?= htmlspecialchars(ie_nom($db)) ?></span>
            </div>
        </div>
    </nav>

    <div class="page-inner">
        <div class="page-title">Mon équipe</div>

        <?php if ($message): ?>
            <div class="alert alert-success"><?= $message ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <?php if ($warning): ?>
            <div class="alert alert-warning"><?= $warning ?></div>
        <?php endif; ?>

        <!-- ============================================================ -->
        <!-- DEMANDES D'INTÉGRATION REÇUES (SEULEMENT EN ATTENTE)          -->
        <!-- ============================================================ -->
        <?php if (!empty($demandes_recues)): ?>
        <div class="card">
            <div class="card-header">
                <span class="card-title"><i class="fas fa-envelope"></i> Demandes d'intégration reçues</span>
                <span class="badge badge-warning"><?= count($demandes_recues) ?></span>
            </div>
            <?php foreach ($demandes_recues as $demande): 
                $est_dans_equipe = $demande['est_dans_equipe'] ?? false;
            ?>
            <div class="invitation-card">
                <div>
                    <strong><?= htmlspecialchars($demande['expediteur_prenom'] . ' ' . $demande['expediteur_nom']) ?></strong> <span style="font-size:12px;color:var(--text-muted);"><?= htmlspecialchars($demande['expediteur_matricule']) ?></span>
                    <span style="font-size:13px;color:var(--text-muted);">vous invite à rejoindre</span>
                    <span class="badge badge-info"><?= htmlspecialchars($demande['equipe_nom']) ?></span>
                    <div style="font-size:11px;color:var(--text-muted);">Reçu le <?= date('d/m/Y à H:i', strtotime($demande['date_demande'])) ?></div>
                    <!-- Le bandeau 'Déjà dans une équipe' s'affiche UNIQUEMENT si la demande est en attente -->
                    <?php if ($est_dans_equipe): ?>
                        <div class="warning-badge" style="display:inline-block; margin-top:5px;">
                            <i class="fas fa-exclamation-triangle"></i> Vous êtes actuellement dans une autre équipe. En acceptant, vous quitterez celle-ci.
                        </div>
                    <?php endif; ?>
                </div>
                <div style="display:flex;gap:8px;">
                    <a href="?accepter_demande=<?= $demande['id'] ?>" class="btn btn-green btn-sm" onclick="return confirm('<?= $est_dans_equipe ? 'Vous quitterez votre équipe actuelle pour rejoindre cette équipe. Continuer ?' : 'Accepter cette invitation ?' ?>')">
                        <i class="fas fa-check"></i> Accepter
                    </a>
                    <a href="?refuser_demande=<?= $demande['id'] ?>" class="btn btn-danger btn-sm"><i class="fas fa-times"></i> Refuser</a>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if ($equipe): ?>
        <!-- AFFICHAGE ÉQUIPE -->
        <div class="card">
            <div class="card-header">
                <span class="card-title"><i class="fas fa-users"></i> <?= htmlspecialchars($equipe['nom']) ?></span>
                <div>
                    <span class="badge <?= $equipe['statut'] === 'validee' ? 'badge-success' : ($equipe['statut'] === 'soumise' ? 'badge-info' : 'badge-warning') ?>"><?= $equipe['statut'] ?></span>
                    <?php if ($est_chef): ?><span class="badge badge-chef"><i class="fas fa-crown"></i> Chef</span><?php endif; ?>
                    <span class="badge badge-info"><?= $nb_membres ?> / 8 membres</span>
                </div>
            </div>
            
            <div style="margin-bottom:15px;padding:10px;background:var(--blue-light);border-radius:8px;">
                <strong>Projet :</strong> <?= htmlspecialchars($equipe['projet_id'] ? 'Associé à un projet' : 'Aucun projet') ?>
                <br><small>Limite : 6 à 8 étudiants par équipe pour la soumission</small>
            </div>
            
            <?php if ($equipe['statut'] !== 'en_attente'): ?>
                <div class="alert <?= $equipe_verrouillee ? 'alert-error' : 'alert-warning' ?>" style="margin-bottom:12px;">
                    <i class="fas <?= $equipe_verrouillee ? 'fa-lock' : 'fa-exchange-alt' ?>"></i>
                    <?php if ($equipe_verrouillee): ?>
                        Clôture dépassée (<?= date('d/m/Y H:i', strtotime($date_cloture_eq)) ?>) : les membres ne peuvent plus être échangés. Un étudiant sans groupe est placé par l'administrateur.
                    <?php else: ?>
                        Équipe soumise : vous pouvez encore échanger des membres (retirer puis inviter un remplaçant) jusqu'au <strong><?= date('d/m/Y H:i', strtotime($date_cloture_eq)) ?></strong>. Sous 6 membres, l'équipe repasse « en attente » et doit être resoumise.
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <div class="card-title" style="font-size:14px;margin-bottom:12px;">Membres (<?= $nb_membres ?>)</div>
            <?php foreach ($membres as $m): ?>
            <div class="membre-row">
                <div>
                    <span class="membre-name"><?= htmlspecialchars($m['prenom'] . ' ' . $m['nom']) ?></span>
                    <span style="font-size:12px;color:var(--text-muted);"><?= htmlspecialchars($m['matricule']) ?></span>
                    <span class="membre-moyenne">
                        Moyenne : 
                        <?php if ($m['moyenne_ref'] !== null && $m['moyenne_ref'] > 0): ?>
                            <?= number_format($m['moyenne_ref'], 2) ?>
                        <?php else: ?>
                            <span style="color:var(--text-muted);">Non définie</span>
                        <?php endif; ?>
                    </span>
                    <?php
                        $est_ce_membre_chef = ($m['etudiant_id'] == $equipe['chef_equipe_id']);
                        $est_ce_membre_moi = ($m['email'] === $_SESSION['user_email']);
                        if ($est_ce_membre_chef && $est_ce_membre_moi) {
                            echo '<span class="badge badge-chef"><i class="fas fa-crown"></i> Vous (Chef)</span>';
                        } elseif ($est_ce_membre_chef) {
                            echo '<span class="badge badge-chef"><i class="fas fa-crown"></i> Chef</span>';
                        } elseif ($est_ce_membre_moi) {
                            echo '<span class="badge badge-info"><i class="fas fa-user"></i> Vous</span>';
                        }
                    ?>
                </div>
                <div>
                    <?php if ($m['email'] === $_SESSION['user_email'] && $est_chef): ?>
                        <span style="font-size:12px;color:var(--text-muted);">Chef d'équipe</span>
                    <?php elseif ($est_chef && !$equipe_verrouillee): ?>
                        <a href="?retirer=<?= (int)$m['etudiant_id'] ?>" class="btn btn-danger btn-sm" onclick="return confirm('Retirer ce membre de l\'équipe ? Vous pourrez inviter un remplaçant.')"><i class="fas fa-user-minus"></i> Retirer / échanger</a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
            
            <!-- ACTIONS CHEF -->
            <?php if ($peut_inviter): ?>
            <div style="margin-top:20px;padding-top:20px;border-top:1px solid var(--border);">
                <h4 style="margin-bottom:15px;font-size:15px;"><i class="fas fa-user-plus"></i> Inviter des étudiants</h4>
                
                <div style="padding:15px;background:var(--bg);border-radius:var(--radius-sm);border:1px dashed var(--border);">
                    <h5 style="margin-bottom:8px;font-size:13px;"><i class="fas fa-envelope"></i> Inviter par email</h5>
                    <form method="POST" style="display:flex;gap:10px;flex-wrap:wrap;">
                        <input type="hidden" name="action" value="demander_integration">
                        <div style="flex:1;min-width:200px;">
                            <input type="email" name="email_invite" placeholder="Email de l'étudiant" required style="width:100%;padding:8px 12px;border:1.5px solid var(--border);border-radius:var(--radius-sm);background:var(--surface);color:var(--text);">
                        </div>
                        <button type="submit" class="btn btn-green btn-sm"><i class="fas fa-paper-plane"></i> Inviter</button>
                    </form>
                    <div style="font-size:12px;color:var(--text-muted);margin-top:8px;">
                        <i class="fas fa-info-circle"></i> L'étudiant recevra une notification et un email.
                    </div>
                </div>
                
                <?php if (!empty($demandes_envoyees)): ?>
                <div style="margin-top:15px;">
                    <h5 style="font-size:13px;margin-bottom:10px;"><i class="fas fa-clock"></i> Invitations envoyées</h5>
                    <?php foreach ($demandes_envoyees as $demande): ?>
                    <div class="invitation-card" style="background:var(--surface);">
                        <div>
                            <strong><?= htmlspecialchars($demande['destinataire_prenom'] . ' ' . $demande['destinataire_nom']) ?></strong> <span style="font-size:12px;color:var(--text-muted);"><?= htmlspecialchars($demande['destinataire_matricule']) ?></span>
                            <span style="font-size:12px;color:var(--text-muted);">(<?= htmlspecialchars($demande['destinataire_email']) ?>)</span>
                            <span style="font-size:12px;color:var(--text-muted);"> - Envoyé le <?= date('d/m/Y à H:i', strtotime($demande['date_demande'])) ?></span>
                           
                        </div>
                        <div>
                            <?php if ($demande['statut'] === 'en_attente'): ?>
                                <span class="badge badge-warning"><i class="fas fa-hourglass-half"></i> En attente</span>
                            <?php elseif ($demande['statut'] === 'acceptee'): ?>
                                <span class="badge badge-success"><i class="fas fa-check-circle"></i> Acceptée</span>
                            <?php elseif ($demande['statut'] === 'refusee'): ?>
                                <span class="badge badge-danger"><i class="fas fa-times-circle"></i> Refusée</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            
            <!-- SOUMISSION (masquée une fois l'équipe soumise ou validée) -->
            <?php if (in_array($equipe['statut'], ['soumise', 'validee', ''], true)): ?>
            <?php elseif ($est_chef): ?>
            <div style="margin-top:20px; padding-top:15px; border-top:1px solid var(--border);">
                <h4 style="font-size:15px;"><i class="fas fa-paper-plane"></i> Soumettre l'équipe</h4>
                <?php if ($equipe['statut'] === 'soumise' || $equipe['statut'] === 'validee'): ?>
                    <div class="alert alert-success">
                        <i class="fas fa-check-circle"></i> Équipe déjà soumise (statut : <strong><?= $equipe['statut'] ?></strong>)
                    </div>
                <?php elseif ($nb_membres < 6): ?>
                    <div class="alert alert-warning">
                        <i class="fas fa-exclamation-triangle"></i> Votre équipe ne compte que <strong><?= $nb_membres ?></strong> membre(s). Il faut au moins <strong>6</strong> membres pour pouvoir soumettre.
                    </div>
                <?php elseif ($nb_membres > 8): ?>
                    <div class="alert alert-error">
                        <i class="fas fa-exclamation-circle"></i> L'équipe dépasse 8 membres.
                    </div>
                <?php else: ?>
                    <div class="alert alert-success">
                        <i class="fas fa-check"></i> Votre équipe compte <strong><?= $nb_membres ?></strong> membres, elle est prête à être soumise.
                    </div>
                    <form method="POST" onsubmit="return confirm('Confirmer la soumission de votre équipe ?');">
                        <input type="hidden" name="action" value="soumettre">
                        <button type="submit" class="btn btn-green">
                            <i class="fas fa-paper-plane"></i> Soumettre l'équipe
                        </button>
                    </form>
                <?php endif; ?>
            </div>
            <?php else: ?>
            <div style="margin-top:20px; padding-top:15px; border-top:1px solid var(--border);">
                <p style="font-size:13px; color:var(--text-muted);">
                    <i class="fas fa-info-circle"></i> Seul le chef d'équipe peut soumettre l'équipe pour validation.
                </p>
            </div>
            <?php endif; ?>
            
            <?php if ($est_chef && !empty($equipe)): ?>
            <!-- ÉCHANGER UN ÉTUDIANT AVEC UN AUTRE GROUPE -->
            <div style="margin-top:20px;padding-top:15px;border-top:1px solid var(--border);" id="echangeMembres">
                <div class="card-title" style="font-size:14px;margin-bottom:8px;"><i class="fas fa-people-arrows"></i> Échanger un étudiant avec un autre groupe</div>
                <div style="font-size:12px;color:var(--text-muted);margin-bottom:10px;">
                    <?php if ($periode_modif_ouverte): ?>
                        Jusqu'au <strong><?= date('d/m/Y H:i', strtotime($date_cloture_eq)) ?></strong> : l'échange se fait directement entre les deux groupes (le chef de l'autre groupe accepte ou refuse).
                    <?php else: ?>
                        La date de clôture est dépassée : après l'accord de l'autre groupe, l'<strong>administrateur</strong> doit approuver l'échange.
                    <?php endif; ?>
                </div>

                <?php foreach ($echanges_recus as $d): ?>
                    <div class="alert alert-warning" style="display:flex;gap:10px;align-items:center;justify-content:space-between;flex-wrap:wrap;">
                        <span><i class="fas fa-exchange-alt"></i> Le groupe <strong><?= htmlspecialchars(em_nom_equipe($db, $d['equipe_demandeur_id'])) ?></strong> propose : <strong><?= htmlspecialchars(em_nom_etudiant($db, $d['etudiant_demandeur_id'])) ?></strong> rejoint votre groupe, et <strong><?= htmlspecialchars(em_nom_etudiant($db, $d['etudiant_receveur_id'])) ?></strong> rejoint le leur.</span>
                        <span>
                            <a href="?accepter_echange=<?= (int)$d['id'] ?>" class="btn btn-green btn-sm"><i class="fas fa-check"></i> Accepter</a>
                            <a href="?refuser_echange=<?= (int)$d['id'] ?>" class="btn btn-danger btn-sm"><i class="fas fa-times"></i> Refuser</a>
                        </span>
                    </div>
                <?php endforeach; ?>

                <?php if (empty($autres_equipes)): ?>
                    <p style="font-size:13px;color:var(--text-muted);">Aucun autre groupe de votre semestre disponible pour un échange.</p>
                <?php else: ?>
                <form method="POST" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                    <input type="hidden" name="action" value="demander_echange_membre">
                    <select name="mon_membre" required style="padding:8px;border:1.5px solid var(--border);border-radius:8px;background:var(--surface);color:var(--text);">
                        <option value="">Mon étudiant à échanger…</option>
                        <?php foreach ($membres as $m): if ((int)$m['etudiant_id'] === (int)$etudiant_id) continue; ?><option value="<?= (int)$m['etudiant_id'] ?>"><?= htmlspecialchars($m['prenom'] . ' ' . $m['nom'] . ' (' . $m['matricule'] . ')') ?></option><?php endforeach; ?>
                    </select>
                    <i class="fas fa-exchange-alt"></i>
                    <select name="equipe_cible" id="selEquipeCible" required style="padding:8px;border:1.5px solid var(--border);border-radius:8px;background:var(--surface);color:var(--text);">
                        <option value="">Groupe…</option>
                        <?php foreach ($autres_equipes as $eid => $ae): ?><option value="<?= (int)$eid ?>"><?= htmlspecialchars($ae['nom']) ?></option><?php endforeach; ?>
                    </select>
                    <select name="membre_cible" id="selMembreCible" required style="padding:8px;border:1.5px solid var(--border);border-radius:8px;background:var(--surface);color:var(--text);">
                        <option value="">Étudiant du groupe…</option>
                    </select>
                    <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-paper-plane"></i> Envoyer la demande</button>
                </form>
                <script>
                (function(){
                    var data = <?= json_encode($autres_equipes, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
                    var se = document.getElementById('selEquipeCible'), sm = document.getElementById('selMembreCible');
                    se.addEventListener('change', function(){
                        sm.innerHTML = '<option value="">Étudiant du groupe…</option>';
                        ((data[se.value] || {}).membres || []).forEach(function(m){ var o = document.createElement('option'); o.value = m.id; o.textContent = m.nom; sm.appendChild(o); });
                    });
                })();
                </script>
                <?php endif; ?>

                <?php if ($echanges_hist): ?>
                <div style="margin-top:12px;font-size:13px;">
                    <strong>Mes demandes d'échange</strong>
                    <?php foreach ($echanges_hist as $d): [$lib, $cls] = em_statut_label($d['statut']); ?>
                        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:6px;">
                            <span class="badge <?= $cls ?>"><?= $lib ?></span>
                            <span><?= htmlspecialchars(em_nom_equipe($db, $d['equipe_demandeur_id'])) ?> : <?= htmlspecialchars(em_nom_etudiant($db, $d['etudiant_demandeur_id'])) ?> ⇄ <?= htmlspecialchars(em_nom_equipe($db, $d['equipe_receveur_id'])) ?> : <?= htmlspecialchars(em_nom_etudiant($db, $d['etudiant_receveur_id'])) ?></span>
                            <?php if ($d['statut'] === 'en_attente' && (int)$d['equipe_demandeur_id'] === (int)$equipe_id): ?>
                                <a href="?annuler_echange=<?= (int)$d['id'] ?>" class="btn btn-danger btn-sm">Annuler</a>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <!-- QUITTER / SUPPRIMER -->
            <div style="margin-top:20px;padding-top:15px;border-top:1px solid var(--border);display:flex;gap:10px;flex-wrap:wrap;">
                <?php if (!$est_chef && !$equipe_verrouillee): ?>
                    <a href="?quitter" class="btn btn-danger" onclick="return confirm('Voulez-vous vraiment quitter l\'équipe ?')">
                        <i class="fas fa-sign-out-alt"></i> Quitter
                    </a>
                <?php else: ?>
                    <a href="?supprimer" class="btn btn-danger" onclick="return confirm('Voulez-vous vraiment supprimer l\'équipe ? Cette action est irréversible.')">
                        <i class="fas fa-trash"></i> Supprimer l'équipe
                    </a>
                    <div style="font-size:12px;color:var(--text-muted);padding:8px;background:var(--bg);border-radius:8px;">
                        <i class="fas fa-info-circle"></i> En tant que chef, vous ne pouvez pas quitter. Vous devez supprimer l'équipe.
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <?php else: ?>
        <!-- PAS D'ÉQUIPE -->
        <div class="card">
            <div class="empty-state">
                <i class="fas fa-users"></i>
                <h3>Vous n'avez pas encore d'équipe</h3>
                <p style="color:var(--text-muted);margin-bottom:20px;">Créez votre équipe ou attendez une invitation.</p>
                
                <div style="max-width:400px;margin:0 auto;text-align:left;">
                    <h4 style="margin-bottom:15px;font-size:15px;"><i class="fas fa-plus-circle"></i> Créer une équipe</h4>
                    <form method="POST">
                        <input type="hidden" name="action" value="creer">
                        <p style="font-size:13px;color:var(--text-muted);margin-bottom:12px;">Le nom du groupe est attribué automatiquement (G1, G2, G3…).</p>
                        <button type="submit" class="btn btn-green btn-sm btn-creer"><i class="fas fa-plus"></i> Créer le groupe</button>
                    </form>
                </div>
            </div>
        </div>
        <?php endif; ?>
        
    </div>
</div>

<script>
    const toggleBtn = document.getElementById('toggleBtn');
    const sidebar = document.getElementById('sidebar');
    const mainContent = document.getElementById('mainContent');
    let isCollapsed = false;

    toggleBtn.addEventListener('click', function() {
        isCollapsed = !isCollapsed;
        sidebar.classList.toggle('collapsed', isCollapsed);
        mainContent.classList.toggle('expanded', isCollapsed);
    });

    const themeBtn = document.getElementById('themeBtn');
    let isDark = false;

    themeBtn.addEventListener('click', function() {
        isDark = !isDark;
        document.documentElement.setAttribute('data-theme', isDark ? 'dark' : 'light');
        this.innerHTML = isDark ? '<i class="fas fa-sun"></i>' : '<i class="fas fa-moon"></i>';
    });
</script>

<script src="../assets/responsive.js"></script>
</body>
</html>