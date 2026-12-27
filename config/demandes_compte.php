<?php
// ============================================================
// config/demandes_compte.php — Demandes de création de compte
// Rôles concernés : enseignant, entreprise, partenariat.
// Les étudiants ne passent PAS par ici : l'admin les importe par fichier Excel.
// ============================================================

/** Rôles autorisés à demander un compte (clé = rôle, valeur = libellé). */
function dc_roles(): array {
    return [
        'enseignant'  => 'Enseignant',
        'entreprise'  => 'Entreprise (stages)',
        'partenariat' => 'Organisation partenaire',
    ];
}

/** Crée la table si elle n'existe pas encore (même principe que les autres *_installer). */
function dc_installer(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS demandes_compte (
        id INT AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(150) NOT NULL,
        nom VARCHAR(100) NOT NULL,
        prenom VARCHAR(100) NOT NULL,
        role ENUM('enseignant','entreprise','partenariat') NOT NULL,
        organisation VARCHAR(200) DEFAULT NULL,
        fonction VARCHAR(150) DEFAULT NULL,
        telephone VARCHAR(40) DEFAULT NULL,
        message TEXT DEFAULT NULL,
        mot_de_passe VARCHAR(255) NOT NULL,
        statut ENUM('en_attente','acceptee','refusee') NOT NULL DEFAULT 'en_attente',
        motif_refus VARCHAR(255) DEFAULT NULL,
        traite_par INT DEFAULT NULL,
        date_demande DATETIME DEFAULT CURRENT_TIMESTAMP,
        date_traitement DATETIME DEFAULT NULL,
        KEY idx_statut (statut),
        KEY idx_email (email)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
}

/** Nombre de demandes en attente (pour le badge du menu admin). */
function dc_nb_en_attente(PDO $db): int {
    try {
        return (int)$db->query("SELECT COUNT(*) FROM demandes_compte WHERE statut = 'en_attente'")->fetchColumn();
    } catch (Exception $e) {
        return 0;   // table pas encore créée
    }
}

/** Notifie tous les administrateurs (notification interne). */
function dc_notifier_admins(PDO $db, string $titre, string $message): void {
    $st = $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu, lien) VALUES (?, 'general', ?, ?, 0, 'demandes_compte.php')");
    foreach ($db->query("SELECT id FROM utilisateurs WHERE role = 'administrateur'")->fetchAll(PDO::FETCH_COLUMN) as $aid) {
        $st->execute([$aid, $titre, $message]);
    }
}

/**
 * Informe par e-mail le titulaire d'une adresse déjà connue (au plus un message par 24 h et par adresse).
 * Ne bloque jamais le formulaire : une erreur est seulement notée dans le journal du serveur.
 */
function dc_prevenir_titulaire(PDO $db, string $email, string $texte): void {
    try {
        require_once __DIR__ . '/mailer.php';
        mail_installer($db);
        if (!mail_actifs($db)) return;
        $sujet = 'SupNum GPIS — Votre demande de compte';
        $st = $db->prepare("SELECT 1 FROM mail_file WHERE destinataire = ? AND sujet = ? AND date_creation > NOW() - INTERVAL 1 DAY");
        $st->execute([$email, $sujet]);
        if ($st->fetchColumn()) return;
        $corps = '<p>Bonjour,</p><p>Une demande de compte vient d\'être faite avec votre adresse sur la plateforme SupNum GPIS.</p>'
               . '<p>' . htmlspecialchars($texte, ENT_QUOTES, 'UTF-8') . '</p>'
               . '<p>Si vous n\'êtes pas à l\'origine de cette demande, ignorez ce message.</p><p>— SupNum GPIS (message automatique)</p>';
        // Trace dans mail_file, avec le statut « echec » tant que l'envoi n'a pas réussi : la file d'attente ne le renvoie pas.
        $db->prepare("INSERT INTO mail_file (destinataire, sujet, corps, statut, essais) VALUES (?, ?, ?, 'echec', 1)")
           ->execute([$email, $sujet, $corps]);
        $id = (int)$db->lastInsertId();
        if (!function_exists('jury_envoyer_email')) require_once __DIR__ . '/jury.php';
        if (jury_envoyer_email($email, $sujet, $corps)) {
            $db->prepare("UPDATE mail_file SET statut = 'envoye', date_envoi = NOW() WHERE id = ?")->execute([$id]);
        }
    } catch (Throwable $e) {
        error_log('SupNum - avis demande de compte : ' . $e->getMessage());
    }
}

/**
 * Enregistre une nouvelle demande (formulaire public).
 * Retourne '' si tout va bien, sinon le message d'erreur.
 */
function dc_enregistrer(PDO $db, array $p): string {
    $email  = trim($p['email'] ?? '');
    $nom    = trim($p['nom'] ?? '');
    $prenom = trim($p['prenom'] ?? '');
    $role   = $p['role'] ?? '';
    $org    = trim($p['organisation'] ?? '');
    $mdp    = $p['mot_de_passe'] ?? '';
    $mdp2   = $p['confirme_mot_de_passe'] ?? '';

    if (!$email || !$nom || !$prenom || !$role) return "Veuillez remplir tous les champs obligatoires.";
    if (!filter_var($email, FILTER_VALIDATE_EMAIL))  return "Adresse e-mail invalide.";
    if (!array_key_exists($role, dc_roles()))        return "Rôle non autorisé. Les étudiants sont inscrits directement par l'administration.";
    if ($role !== 'enseignant' && $org === '')       return "Le nom de l'organisation / entreprise est obligatoire.";
    if (strlen($mdp) < 6)                            return "Le mot de passe doit contenir au moins 6 caractères.";
    if ($mdp !== $mdp2)                              return "Les mots de passe ne correspondent pas.";

    // Adresse déjà connue : rien n'est enregistré, et l'écran répond comme pour une nouvelle demande
    // (on ne révèle pas quels e-mails sont inscrits). Seul le titulaire de l'adresse est informé, par e-mail.
    $st = $db->prepare("SELECT 1 FROM utilisateurs WHERE email = ?");
    $st->execute([$email]);
    if ($st->fetchColumn()) {
        dc_prevenir_titulaire($db, $email, "Un compte existe déjà avec cette adresse. Utilisez la page de connexion. Si vous avez oublié votre mot de passe, contactez l'administration SupNum.");
        return '';
    }

    $st = $db->prepare("SELECT 1 FROM demandes_compte WHERE email = ? AND statut = 'en_attente'");
    $st->execute([$email]);
    if ($st->fetchColumn()) {
        dc_prevenir_titulaire($db, $email, "Une demande de compte est déjà en cours pour cette adresse. Elle sera traitée prochainement.");
        return '';
    }

    $db->prepare("INSERT INTO demandes_compte (email, nom, prenom, role, organisation, fonction, telephone, message, mot_de_passe)
                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
       ->execute([
           $email, $nom, $prenom, $role,
           $org ?: null,
           trim($p['fonction'] ?? '') ?: null,
           trim($p['telephone'] ?? '') ?: null,
           trim($p['message'] ?? '') ?: null,
           password_hash($mdp, PASSWORD_DEFAULT),
       ]);

    $lib = dc_roles()[$role];
    dc_notifier_admins($db, 'Nouvelle demande de compte',
        "$prenom $nom ($lib" . ($org ? " — $org" : '') . ") demande un compte.");
    return '';
}

/**
 * Accepte une demande : crée le compte utilisateur + la fiche liée au rôle.
 * Retourne la demande (array) si OK, sinon lève une Exception.
 */
function dc_accepter(PDO $db, int $id, int $admin_id): array {
    $st = $db->prepare("SELECT * FROM demandes_compte WHERE id = ? AND statut = 'en_attente'");
    $st->execute([$id]);
    $d = $st->fetch(PDO::FETCH_ASSOC);
    if (!$d) throw new Exception("Demande introuvable ou déjà traitée.");

    $st = $db->prepare("SELECT 1 FROM utilisateurs WHERE email = ?");
    $st->execute([$d['email']]);
    if ($st->fetchColumn()) throw new Exception("Un compte existe déjà avec l'e-mail " . $d['email'] . ".");

    $db->beginTransaction();
    try {
        // Le mot de passe est déjà haché dans la demande : on le recopie tel quel.
        $db->prepare("INSERT INTO utilisateurs (email, password, nom, prenom, role, telephone, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)")
           ->execute([$d['email'], $d['mot_de_passe'], $d['nom'], $d['prenom'], $d['role'], $d['telephone']]);
        $uid = (int)$db->lastInsertId();

        if ($d['role'] === 'enseignant') {
            $db->prepare("INSERT INTO enseignants (utilisateur_id, specialite, grade, departement) VALUES (?, ?, 'Professeur', '')")
               ->execute([$uid, (string)$d['fonction']]);
        } elseif ($d['role'] === 'entreprise') {
            $db->prepare("INSERT INTO entreprises (utilisateur_id, nom_entreprise, domaine, responsable, telephone, email) VALUES (?, ?, 'Informatique', ?, ?, ?)")
               ->execute([$uid, $d['organisation'], $d['prenom'] . ' ' . $d['nom'], $d['telephone'], $d['email']]);
        }
        // 'partenariat' : pas de table dédiée, l'organisation est saisie avec chaque projet proposé.

        $db->prepare("UPDATE demandes_compte SET statut = 'acceptee', traite_par = ?, date_traitement = NOW() WHERE id = ?")
           ->execute([$admin_id, $id]);
        $db->commit();
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    return $d;
}

/** Refuse une demande. Retourne la demande refusée (ou null). */
function dc_refuser(PDO $db, int $id, int $admin_id, string $motif): ?array {
    $st = $db->prepare("SELECT * FROM demandes_compte WHERE id = ? AND statut = 'en_attente'");
    $st->execute([$id]);
    $d = $st->fetch(PDO::FETCH_ASSOC);
    if (!$d) return null;
    $db->prepare("UPDATE demandes_compte SET statut = 'refusee', motif_refus = ?, traite_par = ?, date_traitement = NOW() WHERE id = ?")
       ->execute([$motif ?: null, $admin_id, $id]);
    return $d;
}
