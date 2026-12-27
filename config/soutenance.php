<?php
/**
 * Soutenance : groupes attribués à chaque jury, étudiants retirés de la soutenance,
 * taux d'avancement des projets. Les tables sont créées automatiquement si elles n'existent pas.
 */
function sout_installer(PDO $db): void {
    static $fait = false; if ($fait) return; $fait = true;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS jury_groupes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            enseignant_id INT NOT NULL,
            equipe_id INT NOT NULL,
            date_attribution DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_jury_groupe (enseignant_id, equipe_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS soutenance_exclusions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            equipe_id INT NOT NULL,
            etudiant_id INT NOT NULL,
            exclu_par INT DEFAULT NULL,
            motif VARCHAR(255) DEFAULT NULL,
            date_exclusion DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_exclusion (equipe_id, etudiant_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS avancement_projets (
            id INT AUTO_INCREMENT PRIMARY KEY,
            equipe_id INT NOT NULL,
            enseignant_id INT NOT NULL,
            taux TINYINT UNSIGNED NOT NULL,
            etape VARCHAR(60) DEFAULT NULL,
            commentaire TEXT,
            date_maj DATETIME DEFAULT CURRENT_TIMESTAMP,
            lu_admin TINYINT(1) NOT NULL DEFAULT 0,
            KEY idx_equipe (equipe_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS soutenance_pret (
            id INT AUTO_INCREMENT PRIMARY KEY,
            equipe_id INT NOT NULL,
            enseignant_id INT NOT NULL,
            date_declaration DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_pret (equipe_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $col = $db->query("SHOW COLUMNS FROM soutenance_exclusions LIKE 'motif'")->fetch();
        if (!$col) $db->exec("ALTER TABLE soutenance_exclusions ADD COLUMN motif VARCHAR(255) DEFAULT NULL");
        // Communauté de jury : les enseignants d'un même jury partagent mêmes dates et mêmes groupes
        $col = $db->query("SHOW COLUMNS FROM jury_membres LIKE 'communaute_id'")->fetch();
        if (!$col) $db->exec("ALTER TABLE jury_membres ADD COLUMN communaute_id INT NULL");
        $db->exec("UPDATE jury_membres SET communaute_id = id WHERE communaute_id IS NULL OR communaute_id = 0");
    } catch (Exception $e) { /* silencieux */ }
}

/** Étapes proposées pour le taux d'avancement (valeur = taux conseillé). */
function sout_etapes(): array {
    return [
        10  => 'Cadrage : cahier des charges validé',
        25  => 'Conception : maquettes, base de données, architecture',
        50  => 'Développement : fonctionnalités principales faites',
        75  => 'Développement terminé : tests en cours',
        90  => 'Finalisation : corrections, déploiement, rapport',
        100 => 'Prêt pour la soutenance',
    ];
}

/** Ids des étudiants retirés de la soutenance d'un groupe. */
function sout_exclus_ids(PDO $db, int $equipe_id): array {
    try {
        $st = $db->prepare("SELECT etudiant_id FROM soutenance_exclusions WHERE equipe_id = ?");
        $st->execute([$equipe_id]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (Exception $e) { return []; }
}
