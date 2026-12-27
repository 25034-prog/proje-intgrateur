<?php
// ============================================================
// config/mailer.php — E-mails des événements importants
// Principe : chaque notification « importante » créée dans la plateforme est AUSSI envoyée par e-mail.
//   - Nouvelle proposition de projet partenaire (aux admins) + accusé de réception (au partenaire)
//   - Convention à signer (au partenaire)
//   - Jalon qui approche (3 jours avant) et jalon dépassé
//   - Retards : équipe inactive, équipe bloquée, convention non signée
// Les e-mails passent par une file d'attente : quelques envois à chaque chargement de page (jamais de blocage).
// Envoi réel via jury_envoyer_email() (PHPMailer + config/smtp.php, déjà utilisé pour le jury).
// L'admin peut couper les e-mails (Tableau de bord DevLab).
// ============================================================

/** Débuts de titres de notification qui déclenchent un e-mail. */
function mail_titres_importants(): array {
    return ['Proposition reçue', 'Nouveau projet proposé', 'Convention à signer', 'Convention non signée', 'Rappel : jalon', 'Jalon dépassé', 'Équipe inactive', 'Échéance du projet', '⚠ Équipe bloquée'];
}

function mail_installer(PDO $db): void {
    static $fait = false;
    if ($fait) return;
    $fait = true;
    $db->exec("CREATE TABLE IF NOT EXISTS mail_file (
        id INT AUTO_INCREMENT PRIMARY KEY,
        notification_id INT NULL,
        destinataire VARCHAR(150) NOT NULL,
        sujet VARCHAR(255) NOT NULL,
        corps TEXT NOT NULL,
        statut VARCHAR(10) NOT NULL DEFAULT 'attente',   -- attente | envoye | echec
        essais TINYINT NOT NULL DEFAULT 0,
        erreur VARCHAR(255) NULL,
        date_creation DATETIME DEFAULT CURRENT_TIMESTAMP,
        date_envoi DATETIME NULL,
        UNIQUE KEY uq_notif (notification_id)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS config (cle VARCHAR(100) PRIMARY KEY, valeur VARCHAR(255) NOT NULL)");
}

function mail_cfg(PDO $db, string $cle): ?string {
    $st = $db->prepare("SELECT valeur FROM config WHERE cle = ?");
    $st->execute([$cle]);
    $v = $st->fetchColumn();
    return $v === false ? null : (string)$v;
}
function mail_cfg_set(PDO $db, string $cle, string $v): void {
    $db->prepare("INSERT INTO config (cle, valeur) VALUES (?, ?) ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)")->execute([$cle, $v]);
}
function mail_actifs(PDO $db): bool { return mail_cfg($db, 'emails_actifs') !== '0'; }

/** Met en file les e-mails des nouvelles notifications importantes. */
function mail_collecter(PDO $db): void {
    $dernier = mail_cfg($db, 'mail_dernier_notif_id');
    if ($dernier === null) {   // première fois : on ne renvoie pas l'historique
        mail_cfg_set($db, 'mail_dernier_notif_id', (string)(int)$db->query("SELECT COALESCE(MAX(id),0) FROM notifications")->fetchColumn());
        return;
    }
    $st = $db->prepare("SELECT n.id, n.titre, n.message, u.email, u.prenom, u.nom FROM notifications n JOIN utilisateurs u ON u.id = n.utilisateur_id WHERE n.id > ? ORDER BY n.id LIMIT 500");
    $st->execute([(int)$dernier]);
    $max = (int)$dernier;
    $ins = $db->prepare("INSERT IGNORE INTO mail_file (notification_id, destinataire, sujet, corps) VALUES (?, ?, ?, ?)");
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $n) {
        $max = max($max, (int)$n['id']);
        $imp = false;
        foreach (mail_titres_importants() as $t) if (mb_strpos($n['titre'], $t) === 0) { $imp = true; break; }
        if (!$imp || !filter_var($n['email'], FILTER_VALIDATE_EMAIL)) continue;
        $corps = '<div style="font-family:Arial,sans-serif;font-size:14px;color:#0d2461;">'
               . '<p>Bonjour ' . $h(trim($n['prenom'] . ' ' . $n['nom'])) . ',</p>'
               . '<p><b>' . $h($n['titre']) . '</b></p><p>' . nl2br($h($n['message'])) . '</p>'
               . '<p style="color:#5a74b5;font-size:12px;">Connectez-vous à la plateforme SupNum GPIS pour plus de détails.<br>— SupNum GPIS (message automatique)</p></div>';
        $ins->execute([(int)$n['id'], $n['email'], 'SupNum GPIS — ' . $n['titre'], $corps]);
    }
    mail_cfg_set($db, 'mail_dernier_notif_id', (string)$max);
}

/** Collecte + envoie au plus $max e-mails (au plus une fois par minute). */
function mail_traiter(PDO $db, int $max = 3, bool $forcer = false): void {
    try {
        mail_installer($db);
        $der = mail_cfg($db, 'mail_dernier_passage');
        if (!$forcer && $der && time() - strtotime($der) < 60) return;
        mail_cfg_set($db, 'mail_dernier_passage', date('Y-m-d H:i:s'));
        mail_collecter($db);
        if (!mail_actifs($db)) return;
        require_once __DIR__ . '/jury.php';   // jury_envoyer_email()
        if (!function_exists('jury_envoyer_email')) return;
        $st = $db->prepare("SELECT * FROM mail_file WHERE statut = 'attente' AND essais < 3 ORDER BY id LIMIT " . max(1, $max));
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $ok = jury_envoyer_email($m['destinataire'], $m['sujet'], $m['corps']);
            $err = $ok ? null : mb_substr((string)jury_derniere_erreur(), 0, 250);
            $db->prepare("UPDATE mail_file SET essais = essais + 1, statut = ?, erreur = ?, date_envoi = IF(? = 'envoye', NOW(), date_envoi) WHERE id = ?")
               ->execute([$ok ? 'envoye' : ($m['essais'] + 1 >= 3 ? 'echec' : 'attente'), $err, $ok ? 'envoye' : '', $m['id']]);
            if (!$ok) break;   // SMTP en panne : on réessaiera plus tard
        }
    } catch (Throwable $e) { /* les e-mails ne bloquent jamais une page */ }
}

function mail_stats(PDO $db): array {
    mail_installer($db);
    $r = ['attente' => 0, 'envoye' => 0, 'echec' => 0];
    foreach ($db->query("SELECT statut, COUNT(*) n FROM mail_file GROUP BY statut")->fetchAll(PDO::FETCH_ASSOC) as $x) $r[$x['statut']] = (int)$x['n'];
    $r['derniere_erreur'] = $db->query("SELECT erreur FROM mail_file WHERE erreur IS NOT NULL ORDER BY id DESC LIMIT 1")->fetchColumn() ?: '';
    return $r;
}
