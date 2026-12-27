<?php
/**
 * JURY DE STAGE (distinct du jury de projet).
 * Une « communauté » = au moins 2 enseignants, même type de stage (S4 ou S6), mêmes dates, mêmes stagiaires.
 * Les accès sont éphémères (retrait automatique à la date de fin). Les notes vont dans « notes_stage » (type 'jury').
 */
function sj_installer(PDO $db): void {
    static $fait = false; if ($fait) return; $fait = true;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS jury_stage_membres (
            id INT AUTO_INCREMENT PRIMARY KEY,
            communaute_id INT NOT NULL,
            type_stage ENUM('S4','S6') NOT NULL,
            enseignant_id INT NOT NULL,
            date_debut DATETIME NOT NULL,
            date_fin DATETIME NOT NULL,
            nomme_par INT DEFAULT NULL,
            date_nomination DATETIME DEFAULT CURRENT_TIMESTAMP,
            notif_fin TINYINT(1) NOT NULL DEFAULT 0,
            KEY idx_ens (enseignant_id), KEY idx_comm (communaute_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS jury_stage_stages (
            id INT AUTO_INCREMENT PRIMARY KEY,
            communaute_id INT NOT NULL,
            stage_admin_id INT NOT NULL,
            UNIQUE KEY uq_cs (communaute_id, stage_admin_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS notes_jury_stage (
            id INT AUTO_INCREMENT PRIMARY KEY,
            stage_admin_id INT NOT NULL,
            enseignant_id INT NOT NULL,
            note DECIMAL(4,2) DEFAULT NULL,
            commentaire TEXT DEFAULT NULL,
            statut ENUM('brouillon','soumis') NOT NULL DEFAULT 'brouillon',
            date_saisie DATETIME DEFAULT CURRENT_TIMESTAMP,
            date_soumission DATETIME DEFAULT NULL,
            UNIQUE KEY uq_note (stage_admin_id, enseignant_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        // La note de stage doit accepter les décimales (ex. 14,5) : entier → décimal
        $col = $db->query("SHOW COLUMNS FROM notes_stage LIKE 'note'")->fetch();
        if ($col && stripos((string)$col['Type'], 'int') === 0) $db->exec("ALTER TABLE notes_stage MODIFY note DECIMAL(4,2) DEFAULT NULL");
    } catch (Exception $e) { /* silencieux */ }
}

function sj_date(string $v): ?string {
    $v = str_replace('T', ' ', trim($v));
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $v)) return null;
    return strlen($v) === 16 ? $v . ':00' : $v;
}

/** Notification « mandat terminé » (une seule fois par mandat échu). */
function sj_expirer(PDO $db): void {
    try {
        $rows = $db->query("SELECT j.id, e.utilisateur_id, j.date_fin, j.type_stage FROM jury_stage_membres j JOIN enseignants e ON e.id = j.enseignant_id WHERE j.date_fin < NOW() AND j.notif_fin = 0")->fetchAll();
        foreach ($rows as $r) {
            $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu) VALUES (?, 'general', ?, ?, 0)")
               ->execute([$r['utilisateur_id'], 'Fin de votre mandat de jury stage', 'Votre mandat de jury stage ' . $r['type_stage'] . ' s\'est terminé le ' . date('d/m/Y à H:i', strtotime($r['date_fin'])) . '. La rubrique « Note jury stage » n\'est plus accessible.']);
            $db->prepare("UPDATE jury_stage_membres SET notif_fin = 1 WHERE id = ?")->execute([$r['id']]);
        }
    } catch (Exception $e) { /* silencieux */ }
}

/** Moyenne finale d'un stage. S4 : note du jury. S6 : moyenne (notes de l'encadrant ; note du jury). Sans note du jury : ancien calcul (3 notes de l'encadrant). */
function sj_moyenne(string $type, $tech, $comp, $ens, $jury): ?float {
    $enc = ($tech !== null && $comp !== null && $ens !== null) ? ($tech + $comp + $ens) / 3 : null;
    if ($jury === null) return $enc !== null ? round($enc, 2) : null;
    if ($type === 'S4') return round((float)$jury, 2);
    return $enc !== null ? round(($enc + (float)$jury) / 2, 2) : null;
}

/** Recalcule la note du jury (moyenne des notes soumises) puis la moyenne finale du stage. */
function sj_recalculer(PDO $db, int $stage_admin_id): void {
    $q = $db->prepare("SELECT AVG(note) FROM notes_jury_stage WHERE stage_admin_id = ? AND statut = 'soumis' AND note IS NOT NULL");
    $q->execute([$stage_admin_id]);
    $avg = $q->fetchColumn();
    $db->prepare("DELETE FROM notes_stage WHERE stage_admin_id = ? AND type = 'jury'")->execute([$stage_admin_id]);
    if ($avg !== null && $avg !== false) {
        $db->prepare("INSERT INTO notes_stage (stage_admin_id, type, note, date_ajout) VALUES (?, 'jury', ?, NOW())")->execute([$stage_admin_id, round((float)$avg, 2)]);
    }
    // Plus de moyenne : seul le jury note. note_moyenne reprend simplement la note du jury.
    $db->prepare("UPDATE stages_admin SET note_moyenne = ? WHERE id = ?")->execute([($avg !== null && $avg !== false) ? round((float)$avg, 2) : null, $stage_admin_id]);
}

/** Notification plateforme à un étudiant (visible dans son tableau de bord : garder ou supprimer). */
function notif_etudiant(PDO $db, int $etudiant_id, string $titre, string $msg, string $lien = 'stages.php'): void {
    try {
        $q = $db->prepare("SELECT utilisateur_id FROM etudiants WHERE id = ?"); $q->execute([$etudiant_id]);
        $uid = (int)$q->fetchColumn(); if (!$uid) return;
        $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu, lien) VALUES (?, 'stage', ?, ?, 0, ?)")->execute([$uid, $titre, $msg, $lien]);
    } catch (Exception $e) { /* silencieux */ }
}
function notif_etudiant_stage_admin(PDO $db, int $stage_admin_id, string $titre, string $msg): void {
    $q = $db->prepare("SELECT etudiant_id FROM stages_admin WHERE id = ?"); $q->execute([$stage_admin_id]);
    if ($e = $q->fetchColumn()) notif_etudiant($db, (int)$e, $titre, $msg);
}
function notif_etudiant_stage_hors(PDO $db, int $hors_id, string $titre, string $msg): void {
    $q = $db->prepare("SELECT etudiant_id FROM stages_hors_admin WHERE id = ?"); $q->execute([$hors_id]);
    if ($e = $q->fetchColumn()) notif_etudiant($db, (int)$e, $titre, $msg);
}
function nom_enseignant(PDO $db, int $enseignant_id): string {
    $q = $db->prepare("SELECT CONCAT(u.prenom, ' ', u.nom) FROM enseignants e JOIN utilisateurs u ON u.id = e.utilisateur_id WHERE e.id = ?"); $q->execute([$enseignant_id]);
    return (string)($q->fetchColumn() ?: 'un enseignant');
}
