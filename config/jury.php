<?php
// ============================================================
// config/jury.php - Outils pour le rôle « jury » des enseignants
// ============================================================

/**
 * Un enseignant est jury tant que la date actuelle est comprise entre
 * date_debut et date_fin (le retrait est donc automatique à la fin).
 */
function est_jury(PDO $db, int $utilisateur_id): bool {
    try {
        jury_expirer($db);
        $st = $db->prepare("SELECT 1 FROM jury_membres j JOIN enseignants e ON e.id = j.enseignant_id
                            WHERE e.utilisateur_id = ? AND j.date_debut <= NOW() AND j.date_fin >= NOW() LIMIT 1");
        $st->execute([$utilisateur_id]);
        return (bool)$st->fetchColumn();
    } catch (Exception $e) {
        return false;   // table absente (migration non faite) : personne n'est jury
    }
}

/** Jury DE STAGE (distinct du jury de projet) : vrai tant que le mandat est en cours. */
function est_jury_stage(PDO $db, int $utilisateur_id): bool {
    try {
        sj_expirer($db);
        $st = $db->prepare("SELECT 1 FROM jury_stage_membres j JOIN enseignants e ON e.id = j.enseignant_id
                            WHERE e.utilisateur_id = ? AND j.date_debut <= NOW() AND j.date_fin >= NOW() LIMIT 1");
        $st->execute([$utilisateur_id]);
        return (bool)$st->fetchColumn();
    } catch (Exception $e) {
        return false;   // table absente : personne n'est jury stage
    }
}

/** Date de fin du mandat de jury en cours (ou null). */
function jury_fin(PDO $db, int $utilisateur_id): ?string {
    try {
        $st = $db->prepare("SELECT MAX(j.date_fin) FROM jury_membres j JOIN enseignants e ON e.id = j.enseignant_id
                            WHERE e.utilisateur_id = ? AND j.date_debut <= NOW() AND j.date_fin >= NOW()");
        $st->execute([$utilisateur_id]);
        return $st->fetchColumn() ?: null;
    } catch (Exception $e) { return null; }
}

/** Petit bandeau « Vous êtes jury jusqu'au … » (vide si l'enseignant n'est pas jury). */
function jury_bandeau(PDO $db, int $utilisateur_id): string {
    $fin = jury_fin($db, $utilisateur_id);
    if (!$fin) return '';
    $reste = strtotime($fin) - time();
    $jours = (int)floor($reste / 86400);
    $txt = $jours >= 1 ? "encore $jours jour(s)" : "moins de 24 h";
    $salle = '';
    try {
        $q = $db->prepare("SELECT j.salle FROM jury_membres j JOIN enseignants e ON e.id = j.enseignant_id WHERE e.utilisateur_id = ? AND j.date_fin >= NOW() ORDER BY j.date_fin DESC LIMIT 1");
        $q->execute([$utilisateur_id]);
        $salle = trim((string)$q->fetchColumn());
    } catch (Exception $e) { $salle = ''; }
    return '<div class="card" style="border-left:6px solid #7c3aed;padding:14px 18px;">'
         . '<i class="fas fa-gavel" style="color:#7c3aed;"></i> <strong>Vous êtes membre du jury jusqu\'au '
         . date('d/m/Y à H:i', strtotime($fin)) . '</strong> (' . $txt . '). '
         . ($salle !== '' ? '<br><i class="fas fa-door-open" style="color:#7c3aed;"></i> Salle de soutenance : <strong>' . htmlspecialchars($salle) . '</strong>. ' : '')
         . 'Après cette date, votre accès à « Note du jury » sera retiré automatiquement.</div>';
}

/** Envoie une notification « mandat terminé » une seule fois par mandat échu. */
function jury_expirer(PDO $db): void {
    try {
        $rows = $db->query("SELECT j.id, e.utilisateur_id, j.date_fin FROM jury_membres j JOIN enseignants e ON e.id = j.enseignant_id
                            WHERE j.date_fin < NOW() AND j.notif_fin = 0")->fetchAll();
        foreach ($rows as $r) {
            $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu) VALUES (?, 'general', ?, ?, 0)")
               ->execute([$r['utilisateur_id'], 'Fin de votre mandat de jury',
                          'Votre mandat de jury s\'est terminé le ' . date('d/m/Y à H:i', strtotime($r['date_fin'])) . '. La rubrique « Note du jury » n\'est plus accessible.']);
            $db->prepare("UPDATE jury_membres SET notif_fin = 1 WHERE id = ?")->execute([$r['id']]);
        }
    } catch (Exception $e) { /* silencieux */ }
}

require_once __DIR__ . '/jury_stage.php';

// --- Envoi d'email (PHPMailer, mêmes paramètres SMTP que etudiant/equipe.php) ---
require_once __DIR__ . '/smtp.php';

$GLOBALS['jury_derniere_erreur'] = '';
function jury_derniere_erreur(): string { return $GLOBALS['jury_derniere_erreur'] ?? ''; }

/** Une tentative d'envoi ; retourne '' si OK, sinon le message d'erreur. */
function jury_tentative(string $dest, string $sujet, string $corps, int $port, string $secure, bool $verifier): string {
    $mail = new PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host = SMTP_HOST;
        $mail->SMTPAuth = true;
        $mail->Username = SMTP_USER;
        $mail->Password = SMTP_PASS;
        $mail->SMTPSecure = $secure;
        $mail->SMTPAutoTLS = ($secure !== '');
        $mail->Port = $port;
        $mail->Timeout = 10;
        if (!$verifier) {
            $mail->SMTPOptions = ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]];
        }
        $mail->setFrom(SMTP_USER, 'SupNum GPIS');
        $mail->addAddress($dest);
        $mail->isHTML(true);
        $mail->CharSet = 'UTF-8';
        $mail->Subject = $sujet;
        $mail->Body = $corps;
        $mail->send();
        return '';
    } catch (Throwable $e) {
        return trim($mail->ErrorInfo ?: $e->getMessage());
    }
}

/**
 * Envoie un vrai email via SMTP. Essaie le port configuré (587/TLS), puis 465/SSL pour Gmail.
 * Sur un serveur LOCAL uniquement (localhost / WAMP), si le certificat ne peut pas être vérifié
 * (CA absente dans php.ini), un nouvel essai est fait sans vérification. En ligne, la vérification reste stricte.
 * En cas d'échec, jury_derniere_erreur() donne la cause réelle.
 */
function jury_envoyer_email(string $destinataire, string $sujet, string $corps_html): bool {
    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (!file_exists($autoload)) { $GLOBALS['jury_derniere_erreur'] = "vendor/autoload.php introuvable (PHPMailer non installé)."; return false; }
    require_once $autoload;
    if (!filter_var($destinataire, FILTER_VALIDATE_EMAIL)) { $GLOBALS['jury_derniere_erreur'] = "Adresse email invalide : $destinataire"; return false; }

    $hote = $_SERVER['SERVER_NAME'] ?? '';
    $local = in_array($hote, ['localhost', '127.0.0.1', '::1'], true);
    $essais = [[(int)SMTP_PORT, (string)SMTP_SECURE]];
    if (SMTP_HOST === 'smtp.gmail.com' && !((int)SMTP_PORT === 465)) { $essais[] = [465, 'ssl']; }

    $erreurs = [];
    foreach ($essais as [$port, $secure]) {
        $err = jury_tentative($destinataire, $sujet, $corps_html, $port, $secure, true);
        if ($err === '') { $GLOBALS['jury_derniere_erreur'] = ''; return true; }
        if ($local && preg_match('/certificate|verify|SSL operation failed|stream_socket_enable_crypto/i', $err)) {
            $err2 = jury_tentative($destinataire, $sujet, $corps_html, $port, $secure, false);
            if ($err2 === '') { $GLOBALS['jury_derniere_erreur'] = ''; return true; }
            $err = $err2;
        }
        $erreurs[] = "port $port : $err";
        if (stripos($err, 'Username and Password not accepted') !== false || stripos($err, '535') !== false) break; // inutile d'insister
    }
    $GLOBALS['jury_derniere_erreur'] = implode(' | ', $erreurs);
    error_log('Erreur email jury : ' . $GLOBALS['jury_derniere_erreur']);
    return false;
}
