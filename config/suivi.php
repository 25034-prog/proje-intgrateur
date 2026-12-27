<?php
// ============================================================
// config/suivi.php — Étape 5 DevLab : Réalisation et suivi des équipes
// Un seul module pour les ÉQUIPES INTERNES (equipes) et les GROUPES PARTENAIRES (groupes_partenariat).
// Une équipe est identifiée par un type ('interne' | 'partenaire') + son id, ou la clé « i-12 » / « p-5 ».
//
//  - Fiches d'évolution (compte rendu de réunion + taux d'avancement)  -> écrites par l'encadrant
//  - Jalons (étapes avec date cible)                                   -> définis par l'encadrant
//  - Statut automatique : à jour / en retard / bloqué / pas encore de fiche
//  - Livrables (fichiers déposés par l'équipe, rattachés à un jalon)
//  - Fil d'échanges (équipe, encadrant, admin, partenaire)
//  - Planning des réunions (rappel automatique la veille)
//  - Alertes d'inactivité et de jalon dépassé (sans tâche planifiée : vérifiées au chargement des pages)
// Remplace l'ancien formulaire « taux d'avancement » : les anciens taux sont repris comme fiches.
// ============================================================

require_once __DIR__ . '/co_encadrants.php';   // plusieurs encadrants par projet
require_once __DIR__ . '/soutenance.php';   // sout_etapes() : étapes et taux conseillés

const SUIVI_DOSSIER = __DIR__ . '/../uploads/livrables/';
const SUIVI_TAILLE_MAX = 50 * 1024 * 1024;

function suivi_installer(PDO $db): void {
    static $fait = false;
    if ($fait) return;
    $fait = true;
    $db->exec("CREATE TABLE IF NOT EXISTS suivi_fiches (
        id INT AUTO_INCREMENT PRIMARY KEY,
        type_equipe VARCHAR(10) NOT NULL, equipe_id INT NOT NULL,
        auteur_id INT NULL,
        date_reunion DATE NOT NULL,
        participants VARCHAR(255) NULL,
        avancees TEXT NOT NULL, difficultes TEXT NULL, decisions TEXT NULL, prochaines_etapes TEXT NULL,
        taux TINYINT UNSIGNED NOT NULL DEFAULT 0, etape VARCHAR(80) NULL,
        bloque TINYINT(1) NOT NULL DEFAULT 0,
        lu_admin TINYINT(1) NOT NULL DEFAULT 0,
        date_creation DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_eq (type_equipe, equipe_id)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS suivi_jalons (
        id INT AUTO_INCREMENT PRIMARY KEY,
        type_equipe VARCHAR(10) NOT NULL, equipe_id INT NOT NULL,
        titre VARCHAR(150) NOT NULL, description TEXT NULL,
        date_cible DATE NOT NULL,
        atteint TINYINT(1) NOT NULL DEFAULT 0, date_atteint DATETIME NULL,
        alerte_envoyee TINYINT(1) NOT NULL DEFAULT 0,
        rappel_envoye TINYINT(1) NOT NULL DEFAULT 0,
        cree_par INT NULL, date_creation DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_eq (type_equipe, equipe_id)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS suivi_livrables (
        id INT AUTO_INCREMENT PRIMARY KEY,
        type_equipe VARCHAR(10) NOT NULL, equipe_id INT NOT NULL,
        jalon_id INT NULL,
        titre VARCHAR(150) NOT NULL, commentaire TEXT NULL,
        fichier VARCHAR(120) NOT NULL, nom_original VARCHAR(200) NOT NULL, taille INT NOT NULL DEFAULT 0,
        depose_par INT NOT NULL, date_depot DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_eq (type_equipe, equipe_id)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS suivi_messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        type_equipe VARCHAR(10) NOT NULL, equipe_id INT NOT NULL,
        auteur_id INT NOT NULL, message TEXT NOT NULL,
        date_envoi DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_eq (type_equipe, equipe_id)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS suivi_reunions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        type_equipe VARCHAR(10) NOT NULL, equipe_id INT NOT NULL,
        date_heure DATETIME NOT NULL, lieu VARCHAR(150) NULL, objet VARCHAR(255) NULL,
        rappel_envoye TINYINT(1) NOT NULL DEFAULT 0,
        cree_par INT NULL, date_creation DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_eq (type_equipe, equipe_id), KEY idx_date (date_heure)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS suivi_alertes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        type_equipe VARCHAR(10) NOT NULL, equipe_id INT NOT NULL,
        motif VARCHAR(30) NOT NULL, date_alerte DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_eq (type_equipe, equipe_id)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS config (cle VARCHAR(100) PRIMARY KEY, valeur VARCHAR(255) NOT NULL)");

    // Colonne ajoutée après la première version : rappel « jalon qui approche »
    try { if (!$db->query("SHOW COLUMNS FROM suivi_jalons LIKE 'rappel_envoye'")->fetch()) $db->exec("ALTER TABLE suivi_jalons ADD COLUMN rappel_envoye TINYINT(1) NOT NULL DEFAULT 0"); } catch (Exception $e) {}

    if (!is_dir(SUIVI_DOSSIER)) @mkdir(SUIVI_DOSSIER, 0775, true);
    if (is_dir(SUIVI_DOSSIER) && !file_exists(SUIVI_DOSSIER . '.htaccess')) {
        @file_put_contents(SUIVI_DOSSIER . '.htaccess',
            "# Accès direct interdit : fichiers servis uniquement par suivi_fichier.php\n"
          . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
          . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
    }

    // Reprise (une seule fois) des anciens « taux d'avancement » en fiches d'évolution
    if (suivi_config($db, 'suivi_import_avancement') === null) {
        try {
            $db->exec("INSERT INTO suivi_fiches (type_equipe, equipe_id, auteur_id, date_reunion, avancees, taux, etape, lu_admin, date_creation)
                       SELECT 'interne', a.equipe_id, en.utilisateur_id, DATE(a.date_maj),
                              COALESCE(NULLIF(a.commentaire, ''), 'Mise à jour du taux d''avancement (ancien système).'),
                              a.taux, a.etape, a.lu_admin, a.date_maj
                       FROM avancement_projets a LEFT JOIN enseignants en ON en.id = a.enseignant_id");
        } catch (Exception $e) { /* table absente : rien à reprendre */ }
        suivi_config_set($db, 'suivi_import_avancement', date('Y-m-d H:i:s'));
    }
}

// ---------------------------------------------------------------- réglages
function suivi_config(PDO $db, string $cle): ?string {
    try {
        $st = $db->prepare("SELECT valeur FROM config WHERE cle = ?");
        $st->execute([$cle]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string)$v;
    } catch (Exception $e) { return null; }
}
function suivi_config_set(PDO $db, string $cle, string $valeur): void {
    $db->prepare("INSERT INTO config (cle, valeur) VALUES (?, ?) ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)")->execute([$cle, $valeur]);
}
/** Nombre de jours sans fiche avant alerte d'inactivité (réglable par l'admin, 14 par défaut). */
function suivi_jours_inactivite(PDO $db): int {
    $v = (int)(suivi_config($db, 'suivi_inactivite_jours') ?? 14);
    return $v >= 3 && $v <= 90 ? $v : 14;
}

// ---------------------------------------------------------------- équipes
function suivi_cle(array $eq): string { return ($eq['type'] === 'partenaire' ? 'p-' : 'i-') . (int)$eq['id']; }
function suivi_parse_cle(string $cle): ?array {
    if (!preg_match('/^([ip])-(\d+)$/', $cle, $m)) return null;
    return [$m[1] === 'p' ? 'partenaire' : 'interne', (int)$m[2]];
}

/**
 * Liste normalisée des équipes. $filtre : [] (toutes) | ['enseignant' => id] | ['etudiant' => id] | ['partenaire_uid' => uid] | ['projet' => id de projet partenaire]
 * Chaque équipe : type, id, nom, titre, projet_id, enseignant_id, enc_nom, partenaire_uid, organisation, date_creation, nb_membres
 */
function suivi_equipes(PDO $db, array $filtre = []): array {
    $res = [];
    // --- équipes internes (encadrants = enseignant qui a proposé le projet et co-encadrants)
    if (!isset($filtre['partenaire_uid']) && !isset($filtre['projet'])) {
        $sql = "SELECT 'interne' AS type, eq.id, eq.nom, eq.date_creation, p.id AS projet_id, p.titre, p.enseignant_id,
                       " . ce_noms_sql($db) . " AS enc_nom, NULL AS partenaire_uid, NULL AS organisation,
                       (SELECT COUNT(*) FROM membres_equipe me WHERE me.equipe_id = eq.id) AS nb_membres
                FROM equipes eq JOIN projets p ON p.id = eq.projet_id";
        $w = []; $pa = [];
        if (isset($filtre['enseignant'])) $w[] = ce_condition($db, (int)$filtre['enseignant']);
        if (isset($filtre['etudiant']))   { $w[] = "eq.id IN (SELECT equipe_id FROM membres_equipe WHERE etudiant_id = ?)"; $pa[] = (int)$filtre['etudiant']; }
        $w[] = "eq.archivee = 0";   // les équipes des semestres clôturés restent dans l'historique, pas dans le suivi
        $sql .= " WHERE " . implode(' AND ', $w);
        try { $st = $db->prepare($sql . " ORDER BY eq.nom"); $st->execute($pa); $res = array_merge($res, $st->fetchAll(PDO::FETCH_ASSOC)); }
        catch (Exception $e) { /* tables internes absentes */ }
    }
    // --- groupes partenaires (encadrant = groupes_partenariat.enseignant_id)
    $sql = "SELECT 'partenaire' AS type, g.id, g.nom, g.date_creation, p.id AS projet_id, p.titre, g.enseignant_id,
                   TRIM(CONCAT(COALESCE(u.prenom,''), ' ', COALESCE(u.nom,''))) AS enc_nom, p.utilisateur_id AS partenaire_uid, p.organisation,
                   (SELECT COUNT(*) FROM groupes_partenariat_membres gm WHERE gm.groupe_id = g.id) AS nb_membres
            FROM groupes_partenariat g JOIN projets_partenariat p ON p.id = g.projet_id
            LEFT JOIN enseignants en ON en.id = g.enseignant_id LEFT JOIN utilisateurs u ON u.id = en.utilisateur_id";
    $w = []; $pa = [];
    if (isset($filtre['enseignant']))     { $w[] = "g.enseignant_id = ?"; $pa[] = (int)$filtre['enseignant']; }
    if (isset($filtre['etudiant']))       { $w[] = "g.id IN (SELECT groupe_id FROM groupes_partenariat_membres WHERE etudiant_id = ?)"; $pa[] = (int)$filtre['etudiant']; }
    if (isset($filtre['partenaire_uid'])) { $w[] = "p.utilisateur_id = ?"; $pa[] = (int)$filtre['partenaire_uid']; }
    if (isset($filtre['projet']))         { $w[] = "p.id = ?"; $pa[] = (int)$filtre['projet']; }
    if ($w) $sql .= " WHERE " . implode(' AND ', $w);
    try { $st = $db->prepare($sql . " ORDER BY p.titre, g.nom"); $st->execute($pa); $res = array_merge($res, $st->fetchAll(PDO::FETCH_ASSOC)); }
    catch (Exception $e) { /* tables partenaires absentes */ }
    return $res;
}

function suivi_equipe(PDO $db, string $type, int $id): ?array {
    foreach (suivi_equipes($db) as $e) if ($e['type'] === $type && (int)$e['id'] === $id) return $e;
    return null;
}

/** Membres : [etudiant_id, utilisateur_id, nom, prenom, matricule, niveau] */
function suivi_membres(PDO $db, array $eq): array {
    $sql = $eq['type'] === 'partenaire'
        ? "SELECT e.id AS etudiant_id, e.utilisateur_id, u.nom, u.prenom, e.matricule, e.niveau FROM groupes_partenariat_membres m JOIN etudiants e ON e.id = m.etudiant_id JOIN utilisateurs u ON u.id = e.utilisateur_id WHERE m.groupe_id = ? ORDER BY u.nom"
        : "SELECT e.id AS etudiant_id, e.utilisateur_id, u.nom, u.prenom, e.matricule, e.niveau FROM membres_equipe m JOIN etudiants e ON e.id = m.etudiant_id JOIN utilisateurs u ON u.id = e.utilisateur_id WHERE m.equipe_id = ? ORDER BY u.nom";
    $st = $db->prepare($sql);
    $st->execute([(int)$eq['id']]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Utilisateurs des encadrants : le principal et, pour une équipe interne, les co-encadrants du projet. */
function suivi_encadrants_uid(PDO $db, array $eq): array {
    $ids = array_filter([(int)($eq['enseignant_id'] ?? 0)]);
    if ($eq['type'] === 'interne') $ids = array_merge($ids, ce_ids($db, (int)$eq['projet_id']));
    if (!$ids) return [];
    return array_map('intval', $db->query("SELECT utilisateur_id FROM enseignants WHERE id IN (" . implode(',', $ids) . ")")->fetchAll(PDO::FETCH_COLUMN));
}

/** Droits de l'utilisateur sur l'équipe. */
function suivi_droits(PDO $db, array $eq, int $uid, string $role): array {
    $d = ['voir' => false, 'encadrant' => false, 'membre' => false, 'message' => false, 'livrable' => false];
    if ($role === 'administrateur') { $d['voir'] = $d['message'] = true; return $d; }
    if ($role === 'enseignant' && in_array($uid, suivi_encadrants_uid($db, $eq), true)) {
        return ['voir' => true, 'encadrant' => true, 'membre' => false, 'message' => true, 'livrable' => true];
    }
    if ($role === 'etudiant') {
        foreach (suivi_membres($db, $eq) as $m) if ((int)$m['utilisateur_id'] === $uid) {
            return ['voir' => true, 'encadrant' => false, 'membre' => true, 'message' => true, 'livrable' => true];
        }
    }
    if ($role === 'partenariat' && $eq['type'] === 'partenaire' && (int)$eq['partenaire_uid'] === $uid) {
        $d['voir'] = $d['message'] = true;
    }
    return $d;
}

// ---------------------------------------------------------------- notifications
/** Participants : [[utilisateur_id, lien], …] (membres, encadrant, partenaire). */
function suivi_participants(PDO $db, array $eq): array {
    $p = [];
    foreach (suivi_membres($db, $eq) as $m) $p[(int)$m['utilisateur_id']] = 'suivi.php';
    foreach (suivi_encadrants_uid($db, $eq) as $u) $p[$u] = 'avancement.php';
    if ($eq['type'] === 'partenaire' && !empty($eq['partenaire_uid'])) $p[(int)$eq['partenaire_uid']] = 'suivi.php';
    return $p;
}
function suivi_notifier(PDO $db, array $destinataires, string $titre, string $message, int $sauf = 0): void {
    $st = $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu, lien) VALUES (?, 'projet', ?, ?, 0, ?)");
    foreach ($destinataires as $uid => $lien) {
        if ((int)$uid === $sauf || !$uid) continue;
        try { $st->execute([(int)$uid, $titre, $message, $lien]); } catch (Exception $e) {}
    }
}
function suivi_admins(PDO $db): array {
    $r = [];
    foreach ($db->query("SELECT id FROM utilisateurs WHERE role = 'administrateur'")->fetchAll(PDO::FETCH_COLUMN) as $a) $r[(int)$a] = 'avancement.php';
    return $r;
}

// ---------------------------------------------------------------- état / statut
/**
 * État de suivi d'une équipe :
 *  statut : 'bloque' | 'en_retard' | 'a_jour' | 'sans_fiche'
 */
function suivi_etat(PDO $db, array $eq, ?int $jours_max = null): array {
    $jours_max = $jours_max ?? suivi_jours_inactivite($db);
    $t = $eq['type']; $id = (int)$eq['id'];
    $st = $db->prepare("SELECT * FROM suivi_fiches WHERE type_equipe = ? AND equipe_id = ? ORDER BY date_reunion DESC, id DESC LIMIT 1");
    $st->execute([$t, $id]);
    $fiche = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    $st = $db->prepare("SELECT COUNT(*) FROM suivi_jalons WHERE type_equipe = ? AND equipe_id = ? AND atteint = 0 AND date_cible < CURDATE()");
    $st->execute([$t, $id]);
    $jalons_retard = (int)$st->fetchColumn();
    $st = $db->prepare("SELECT * FROM suivi_jalons WHERE type_equipe = ? AND equipe_id = ? AND atteint = 0 ORDER BY date_cible LIMIT 1");
    $st->execute([$t, $id]);
    $prochain_jalon = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    $st = $db->prepare("SELECT * FROM suivi_reunions WHERE type_equipe = ? AND equipe_id = ? AND date_heure >= NOW() ORDER BY date_heure LIMIT 1");
    $st->execute([$t, $id]);
    $prochaine_reunion = $st->fetch(PDO::FETCH_ASSOC) ?: null;

    $ref = $fiche ? $fiche['date_reunion'] : ($eq['date_creation'] ?? null);
    $jours = $ref ? (int)floor((strtotime(date('Y-m-d')) - strtotime(substr($ref, 0, 10))) / 86400) : 0;
    $inactif = !empty($eq['enseignant_id']) && $jours >= $jours_max;

    if ($fiche && (int)$fiche['bloque'] === 1) $statut = 'bloque';
    elseif ($jalons_retard > 0 || $inactif)     $statut = 'en_retard';
    elseif ($fiche)                             $statut = 'a_jour';
    else                                        $statut = 'sans_fiche';

    $raisons = [];
    if ($statut === 'bloque') $raisons[] = "L'encadrant a signalé un blocage";
    if ($jalons_retard) $raisons[] = "$jalons_retard jalon(s) dépassé(s)";
    if ($inactif) $raisons[] = $fiche ? "Aucune fiche depuis $jours jours" : "Aucune fiche depuis la création ($jours jours)";

    return [
        'statut' => $statut, 'fiche' => $fiche, 'taux' => $fiche ? (int)$fiche['taux'] : 0,
        'jalons_retard' => $jalons_retard, 'prochain_jalon' => $prochain_jalon, 'prochaine_reunion' => $prochaine_reunion,
        'jours' => $jours, 'inactif' => $inactif, 'raisons' => $raisons,
    ];
}
function suivi_statuts(): array {
    return [
        'a_jour'     => ['À jour', 'badge-success', 'fa-check-circle'],
        'en_retard'  => ['En retard', 'badge-warning', 'fa-clock'],
        'bloque'     => ['Bloqué', 'badge-danger', 'fa-ban'],
        'sans_fiche' => ['Pas encore de fiche', 'badge-info', 'fa-hourglass-start'],
    ];
}
function suivi_badge_statut(array $etat): string {
    [$lib, $cls, $ico] = suivi_statuts()[$etat['statut']];
    $titre = $etat['raisons'] ? implode(' · ', $etat['raisons']) : $lib;
    return '<span class="badge ' . $cls . '" title="' . htmlspecialchars($titre, ENT_QUOTES) . '"><i class="fas ' . $ico . '" style="margin-right:4px;"></i>' . $lib . '</span>';
}

// ---------------------------------------------------------------- tâches automatiques
/** Rappels de réunion, jalons dépassés, inactivité. Au plus une fois toutes les 30 min. */
function suivi_taches(PDO $db, bool $forcer = false): void {
    try {
        suivi_installer($db);
        $der = suivi_config($db, 'suivi_taches_last');
        if (!$forcer && $der && time() - strtotime($der) < 1800) return;
        suivi_config_set($db, 'suivi_taches_last', date('Y-m-d H:i:s'));
        $equipes = [];
        foreach (suivi_equipes($db) as $e) $equipes[suivi_cle($e)] = $e;
        $cle = fn($t, $id) => ($t === 'partenaire' ? 'p-' : 'i-') . (int)$id;

        // 1. Rappel la veille des réunions
        $rs = $db->query("SELECT * FROM suivi_reunions WHERE rappel_envoye = 0 AND date_heure > NOW() AND date_heure <= DATE_ADD(NOW(), INTERVAL 24 HOUR)")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rs as $r) {
            $db->prepare("UPDATE suivi_reunions SET rappel_envoye = 1 WHERE id = ?")->execute([$r['id']]);
            if (!($eq = $equipes[$cle($r['type_equipe'], $r['equipe_id'])] ?? null)) continue;
            suivi_notifier($db, suivi_participants($db, $eq), 'Rappel : réunion de suivi',
                'Réunion « ' . $eq['nom'] . ' » le ' . date('d/m/Y à H:i', strtotime($r['date_heure'])) . ($r['lieu'] ? ' — ' . $r['lieu'] : '') . ($r['objet'] ? ' : ' . $r['objet'] : '') . '.');
        }
        // 1 bis. Jalon qui approche (3 jours avant la date cible)
        $js = $db->query("SELECT * FROM suivi_jalons WHERE atteint = 0 AND rappel_envoye = 0 AND date_cible >= CURDATE() AND date_cible <= DATE_ADD(CURDATE(), INTERVAL 3 DAY)")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($js as $j) {
            $db->prepare("UPDATE suivi_jalons SET rappel_envoye = 1 WHERE id = ?")->execute([$j['id']]);
            if (!($eq = $equipes[$cle($j['type_equipe'], $j['equipe_id'])] ?? null)) continue;
            suivi_notifier($db, suivi_participants($db, $eq), 'Rappel : jalon à atteindre',
                'Le jalon « ' . $j['titre'] . ' » de « ' . $eq['nom'] . ' » est à atteindre le ' . date('d/m/Y', strtotime($j['date_cible'])) . '.');
        }
        // 2. Jalons dépassés (une alerte par jalon)
        $js = $db->query("SELECT * FROM suivi_jalons WHERE atteint = 0 AND alerte_envoyee = 0 AND date_cible < CURDATE()")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($js as $j) {
            $db->prepare("UPDATE suivi_jalons SET alerte_envoyee = 1 WHERE id = ?")->execute([$j['id']]);
            if (!($eq = $equipes[$cle($j['type_equipe'], $j['equipe_id'])] ?? null)) continue;
            suivi_notifier($db, suivi_participants($db, $eq), 'Jalon dépassé',
                'Le jalon « ' . $j['titre'] . ' » de « ' . $eq['nom'] . ' » devait être atteint le ' . date('d/m/Y', strtotime($j['date_cible'])) . '.');
        }
        // 3. Inactivité : aucune fiche depuis X jours (alerte au plus tous les X jours)
        $x = suivi_jours_inactivite($db);
        $q_alerte = $db->prepare("SELECT 1 FROM suivi_alertes WHERE type_equipe = ? AND equipe_id = ? AND motif = 'inactivite' AND date_alerte >= DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT 1");
        foreach ($equipes as $eq) {
            if (empty($eq['enseignant_id'])) continue;
            $etat = suivi_etat($db, $eq, $x);
            if (!$etat['inactif']) continue;
            $q_alerte->execute([$eq['type'], $eq['id'], $x]);
            if ($q_alerte->fetchColumn()) continue;
            $db->prepare("INSERT INTO suivi_alertes (type_equipe, equipe_id, motif) VALUES (?, ?, 'inactivite')")->execute([$eq['type'], $eq['id']]);
            $dest = suivi_admins($db);
            foreach (suivi_encadrants_uid($db, $eq) as $u) $dest[$u] = 'avancement.php';
            suivi_notifier($db, $dest, 'Équipe inactive', 'Aucune fiche d\'évolution pour « ' . $eq['nom'] . ' » (' . $eq['titre'] . ') depuis ' . $etat['jours'] . ' jours.');
        }
        // 4. Fin des projets partenaires : rappels avant la date et alerte si elle est dépassée
        require_once __DIR__ . '/carte_projet.php';
        dl_installer($db);
        cp_rappels($db);
    } catch (Exception $e) { /* ne bloque jamais la page */ }
}

// ---------------------------------------------------------------- fichiers (livrables)
function suivi_extensions(): array {
    return ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'csv', 'txt', 'md', 'json', 'xml', 'sql',
            'zip', 'rar', '7z', 'png', 'jpg', 'jpeg', 'gif', 'svg', 'mp4', 'webm', 'mp3'];
}
function suivi_taille_max(): int {
    $conv = function ($v) {
        $v = trim((string)$v); if ($v === '') return PHP_INT_MAX;
        $n = (int)$v; $u = strtolower(substr($v, -1));
        return $u === 'g' ? $n << 30 : ($u === 'm' ? $n << 20 : ($u === 'k' ? $n << 10 : $n));
    };
    return min(SUIVI_TAILLE_MAX, $conv(ini_get('upload_max_filesize')), $conv(ini_get('post_max_size')));
}
function suivi_taille_txt(int $o): string { return $o >= 1048576 ? round($o / 1048576, 1) . ' Mo' : max(1, round($o / 1024)) . ' Ko'; }

// ---------------------------------------------------------------- actions (POST / GET)
/**
 * Traite les actions du module. Retourne [message, erreur, cle_equipe] ; les pages font ensuite une redirection.
 */
function suivi_traiter(PDO $db, int $uid, string $role): array {
    $act = $_POST['suivi_action'] ?? $_GET['suivi_action'] ?? '';
    if ($act === '') return ['', '', ''];
    $cle = $_POST['eq'] ?? $_GET['eq'] ?? '';
    $p = suivi_parse_cle((string)$cle);
    $eq = $p ? suivi_equipe($db, $p[0], $p[1]) : null;
    if (!$eq) return ['', "Équipe introuvable.", ''];
    $dr = suivi_droits($db, $eq, $uid, $role);
    if (!$dr['voir']) return ['', "Accès refusé.", ''];
    $t = $eq['type']; $id = (int)$eq['id'];
    $partic = suivi_participants($db, $eq);

    // ---- Fiche d'évolution (encadrant)
    if ($act === 'fiche' && $dr['encadrant']) {
        $date = $_POST['date_reunion'] ?? '';
        $av = trim($_POST['avancees'] ?? '');
        $taux = max(0, min(100, (int)($_POST['taux'] ?? 0)));
        $etape = trim($_POST['etape'] ?? '');
        if (!in_array($etape, sout_etapes(), true)) $etape = null;
        if (!DateTime::createFromFormat('Y-m-d', $date) || strtotime($date) > time() + 86400) return ['', "Date de réunion invalide.", $cle];
        if ($av === '') return ['', "Décrivez au moins les avancées.", $cle];
        $bloque = isset($_POST['bloque']) ? 1 : 0;
        $db->prepare("INSERT INTO suivi_fiches (type_equipe, equipe_id, auteur_id, date_reunion, participants, avancees, difficultes, decisions, prochaines_etapes, taux, etape, bloque)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
           ->execute([$t, $id, $uid, $date, trim($_POST['participants'] ?? '') ?: null, $av,
                      trim($_POST['difficultes'] ?? '') ?: null, trim($_POST['decisions'] ?? '') ?: null,
                      trim($_POST['prochaines_etapes'] ?? '') ?: null, $taux, $etape, $bloque]);
        suivi_notifier($db, $partic + suivi_admins($db), $bloque ? '⚠ Équipe bloquée : ' . $eq['nom'] : 'Nouvelle fiche d\'évolution',
            'Fiche de la réunion du ' . date('d/m/Y', strtotime($date)) . ' pour « ' . $eq['nom'] . ' » : ' . $taux . ' % d\'avancement.' . ($bloque ? ' L\'encadrant signale un blocage.' : ''), $uid);
        return ["✅ Fiche d'évolution enregistrée ($taux %).", '', $cle];
    }
    if ($act === 'suppr_fiche' && $dr['encadrant']) {
        $db->prepare("DELETE FROM suivi_fiches WHERE id = ? AND type_equipe = ? AND equipe_id = ?")->execute([(int)($_GET['id'] ?? 0), $t, $id]);
        return ["Fiche supprimée.", '', $cle];
    }
    // ---- Jalons (encadrant)
    if ($act === 'jalon' && $dr['encadrant']) {
        $titre = trim($_POST['titre'] ?? '');
        $date = $_POST['date_cible'] ?? '';
        if ($titre === '' || !DateTime::createFromFormat('Y-m-d', $date)) return ['', "Titre et date du jalon obligatoires.", $cle];
        $db->prepare("INSERT INTO suivi_jalons (type_equipe, equipe_id, titre, description, date_cible, cree_par) VALUES (?, ?, ?, ?, ?, ?)")
           ->execute([$t, $id, mb_substr($titre, 0, 150), trim($_POST['description'] ?? '') ?: null, $date, $uid]);
        suivi_notifier($db, $partic, 'Nouveau jalon', 'Jalon « ' . $titre . ' » à atteindre le ' . date('d/m/Y', strtotime($date)) . ' (' . $eq['nom'] . ').', $uid);
        return ["✅ Jalon ajouté.", '', $cle];
    }
    if ($act === 'jalon_atteint' && $dr['encadrant']) {
        $jid = (int)($_GET['id'] ?? 0);
        $db->prepare("UPDATE suivi_jalons SET atteint = 1 - atteint, date_atteint = IF(atteint = 1, NOW(), NULL) WHERE id = ? AND type_equipe = ? AND equipe_id = ?")->execute([$jid, $t, $id]);
        return ["Jalon mis à jour.", '', $cle];
    }
    if ($act === 'suppr_jalon' && $dr['encadrant']) {
        $jid = (int)($_GET['id'] ?? 0);
        $db->prepare("DELETE FROM suivi_jalons WHERE id = ? AND type_equipe = ? AND equipe_id = ?")->execute([$jid, $t, $id]);
        $db->prepare("UPDATE suivi_livrables SET jalon_id = NULL WHERE jalon_id = ?")->execute([$jid]);
        return ["Jalon supprimé.", '', $cle];
    }
    // ---- Livrables (équipe et encadrant)
    if ($act === 'livrable' && $dr['livrable']) {
        $f = $_FILES['fichier'] ?? null;
        $titre = trim($_POST['titre'] ?? '');
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return ['', "Choisissez un fichier.", $cle];
        if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $f['size'] > suivi_taille_max())
            return ['', "Fichier trop volumineux (max " . suivi_taille_txt(suivi_taille_max()) . ").", $cle];
        if ($f['error'] !== UPLOAD_ERR_OK) return ['', "Erreur pendant l'envoi du fichier.", $cle];
        $nom = mb_substr(basename($f['name']), 0, 200);
        $ext = strtolower(pathinfo($nom, PATHINFO_EXTENSION));
        if (!in_array($ext, suivi_extensions(), true)) return ['', "Format non accepté.", $cle];
        $jalon = (int)($_POST['jalon_id'] ?? 0);
        if ($jalon) {
            $st = $db->prepare("SELECT 1 FROM suivi_jalons WHERE id = ? AND type_equipe = ? AND equipe_id = ?");
            $st->execute([$jalon, $t, $id]);
            if (!$st->fetchColumn()) $jalon = 0;
        }
        $nouveau = 'lv_' . $t[0] . $id . '_' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
        if (!move_uploaded_file($f['tmp_name'], SUIVI_DOSSIER . $nouveau)) return ['', "Impossible d'enregistrer le fichier.", $cle];
        $db->prepare("INSERT INTO suivi_livrables (type_equipe, equipe_id, jalon_id, titre, commentaire, fichier, nom_original, taille, depose_par) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
           ->execute([$t, $id, $jalon ?: null, mb_substr($titre !== '' ? $titre : $nom, 0, 150), trim($_POST['commentaire'] ?? '') ?: null, $nouveau, $nom, (int)$f['size'], $uid]);
        suivi_notifier($db, $partic, 'Nouveau livrable', 'Livrable « ' . ($titre ?: $nom) . ' » déposé pour « ' . $eq['nom'] . ' ».', $uid);
        return ["✅ Livrable déposé.", '', $cle];
    }
    if ($act === 'suppr_livrable' && $dr['livrable']) {
        $st = $db->prepare("SELECT * FROM suivi_livrables WHERE id = ? AND type_equipe = ? AND equipe_id = ?");
        $st->execute([(int)($_GET['id'] ?? 0), $t, $id]);
        $l = $st->fetch(PDO::FETCH_ASSOC);
        if ($l && ((int)$l['depose_par'] === $uid || $dr['encadrant'])) {
            @unlink(SUIVI_DOSSIER . basename($l['fichier']));
            $db->prepare("DELETE FROM suivi_livrables WHERE id = ?")->execute([$l['id']]);
            return ["Livrable supprimé.", '', $cle];
        }
        return ['', "Vous ne pouvez supprimer que vos propres livrables.", $cle];
    }
    // ---- Fil d'échanges
    if ($act === 'message' && $dr['message']) {
        $msg = trim($_POST['message'] ?? '');
        if ($msg === '') return ['', "Message vide.", $cle];
        $db->prepare("INSERT INTO suivi_messages (type_equipe, equipe_id, auteur_id, message) VALUES (?, ?, ?, ?)")->execute([$t, $id, $uid, mb_substr($msg, 0, 4000)]);
        $dest = $partic;
        if ($role === 'administrateur') { /* l'admin écrit : on prévient les participants */ }
        suivi_notifier($db, $dest, 'Nouveau message — ' . $eq['nom'], mb_strimwidth($msg, 0, 140, '…'), $uid);
        return ["Message envoyé.", '', $cle];
    }
    // ---- Réunions (encadrant)
    if ($act === 'reunion' && $dr['encadrant']) {
        $dh = str_replace('T', ' ', $_POST['date_heure'] ?? '');
        $ts = strtotime($dh);
        if (!$ts || $ts < time() - 3600) return ['', "Date et heure de réunion invalides (dans le futur).", $cle];
        $lieu = trim($_POST['lieu'] ?? '');
        $objet = trim($_POST['objet'] ?? '');
        $db->prepare("INSERT INTO suivi_reunions (type_equipe, equipe_id, date_heure, lieu, objet, cree_par, rappel_envoye) VALUES (?, ?, ?, ?, ?, ?, ?)")
           ->execute([$t, $id, date('Y-m-d H:i:s', $ts), $lieu ?: null, $objet ?: null, $uid, 0]);
        suivi_notifier($db, $partic, 'Réunion programmée',
            'Réunion « ' . $eq['nom'] . ' » le ' . date('d/m/Y à H:i', $ts) . ($lieu ? ' — ' . $lieu : '') . ($objet ? ' : ' . $objet : '') . '.', $uid);
        return ["✅ Réunion programmée. Un rappel sera envoyé la veille.", '', $cle];
    }
    if ($act === 'suppr_reunion' && $dr['encadrant']) {
        $st = $db->prepare("SELECT * FROM suivi_reunions WHERE id = ? AND type_equipe = ? AND equipe_id = ?");
        $st->execute([(int)($_GET['id'] ?? 0), $t, $id]);
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $db->prepare("DELETE FROM suivi_reunions WHERE id = ?")->execute([$r['id']]);
            if (strtotime($r['date_heure']) > time())
                suivi_notifier($db, $partic, 'Réunion annulée', 'La réunion du ' . date('d/m/Y à H:i', strtotime($r['date_heure'])) . ' (« ' . $eq['nom'] . ' ») est annulée.', $uid);
        }
        return ["Réunion supprimée.", '', $cle];
    }
    return ['', "Action non autorisée.", $cle];
}

/** Traite + redirige (PRG). À appeler en haut de chaque page de suivi. */
function suivi_controleur(PDO $db, int $uid, string $role, string $page): void {
    [$ok, $err, $cle] = suivi_traiter($db, $uid, $role);
    if ($ok === '' && $err === '') return;
    $_SESSION['suivi_flash'] = [$ok, $err];
    $onglet = preg_replace('/[^a-z]/', '', $_POST['onglet'] ?? $_GET['onglet'] ?? '');
    header('Location: ' . $page . ($cle ? (strpos($page, '?') === false ? '?' : '&') . 'eq=' . urlencode($cle) . ($onglet ? '&onglet=' . $onglet : '') . '#eq-' . $cle : ''));
    exit;
}
function suivi_flash(): array {
    $f = $_SESSION['suivi_flash'] ?? ['', ''];
    unset($_SESSION['suivi_flash']);
    return $f;
}

// ---------------------------------------------------------------- affichage
function suivi_css(): string {
    return '<style>
.sv-card{background:var(--surface);border:1px solid var(--border);border-left:5px solid var(--green-main);border-radius:var(--radius,14px);margin-bottom:16px;box-shadow:var(--shadow)}
.sv-card.sv-partenaire{border-left-color:#7c3aed}
.sv-card > summary{list-style:none;cursor:pointer;padding:14px 18px;display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.sv-card > summary::-webkit-details-marker{display:none}
.sv-card > summary .sv-titre{font-weight:700;font-size:15px}
.sv-card > summary .sv-sous{font-size:12px;color:var(--text-muted);width:100%}
.sv-body{padding:0 18px 18px}
.sv-bar{height:10px;background:var(--bg);border:1px solid var(--border);border-radius:999px;overflow:hidden;min-width:120px;flex:1;max-width:220px}
.sv-fill{height:100%;background:linear-gradient(90deg,#1a3a8f,#2db34a)}
.sv-tabs{display:flex;gap:6px;flex-wrap:wrap;border-bottom:2px solid var(--border);margin:6px 0 14px;padding-bottom:8px}
.sv-tab{border:none;background:var(--bg);color:var(--text-muted);padding:7px 14px;border-radius:8px;cursor:pointer;font-weight:600;font-size:13px;font-family:inherit}
.sv-tab.active{background:var(--blue-main);color:#fff}
.sv-pane{display:none}.sv-pane.active{display:block}
.sv-form{display:grid;gap:10px;border:1px dashed var(--border);border-radius:10px;padding:12px;margin-bottom:14px;background:var(--bg)}
.sv-form label{font-size:12px;font-weight:600;color:var(--text-sec)}
.sv-form input[type=text],.sv-form input[type=date],.sv-form input[type=datetime-local],.sv-form textarea,.sv-form select{width:100%;padding:8px 10px;border:1.5px solid var(--border);border-radius:8px;background:var(--surface);color:var(--text);font-family:inherit;font-size:13px;margin-top:3px}
.sv-row{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px}
.sv-item{border:1px solid var(--border);border-radius:10px;padding:10px 12px;margin-bottom:8px;font-size:13px;background:var(--surface)}
.sv-item h5{font-size:13px;margin-bottom:4px;display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.sv-item .sv-k{font-size:11px;font-weight:700;text-transform:uppercase;color:var(--text-muted);margin-top:6px}
.sv-msg{padding:8px 12px;border-radius:10px;margin-bottom:6px;background:var(--bg);font-size:13px;max-width:85%}
.sv-msg.moi{background:#dcfce7;margin-left:auto}
.sv-msg small{display:block;color:var(--text-muted);font-size:11px;margin-bottom:2px}
.sv-vide{color:var(--text-muted);font-size:13px;padding:6px 0}
.sv-acts a{font-size:12px;margin-left:6px}
.badge-purple{background:#ede9fe;color:#5b21b6}
</style>';
}

function suivi_js(): string {
    return '<script>
document.querySelectorAll(".sv-card").forEach(function(c){
  c.querySelectorAll(".sv-tab").forEach(function(b){
    b.addEventListener("click",function(){
      c.querySelectorAll(".sv-tab").forEach(function(x){x.classList.toggle("active",x===b);});
      c.querySelectorAll(".sv-pane").forEach(function(p){p.classList.toggle("active",p.dataset.pane===b.dataset.tab);});
      c.querySelectorAll("input[name=onglet]").forEach(function(i){i.value=b.dataset.tab;});
    });
  });
});
</script>';
}

/** Panneau complet d'une équipe. $base = préfixe vers la racine (« ../ »), $page = page courante. */
function suivi_panneau(PDO $db, array $eq, int $uid, string $role, string $page, bool $ouvert = false, string $onglet = ''): string {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $nl = fn($s) => nl2br($h($s));
    $dr = suivi_droits($db, $eq, $uid, $role);
    if (!$dr['voir']) return '';
    $cle = suivi_cle($eq); $t = $eq['type']; $id = (int)$eq['id'];
    $etat = suivi_etat($db, $eq);
    $lien = fn($act, $extra = '') => $h($page . (strpos($page, '?') === false ? '?' : '&') . 'suivi_action=' . $act . '&eq=' . $cle . $extra);
    $onglets = ['fiches' => "Fiches d'évolution", 'jalons' => 'Jalons', 'livrables' => 'Livrables', 'echanges' => 'Échanges', 'reunions' => 'Réunions'];
    if (!isset($onglets[$onglet])) $onglet = 'fiches';
    $hidden = '<input type="hidden" name="eq" value="' . $cle . '"><input type="hidden" name="onglet" value="' . $onglet . '">';

    $st = $db->prepare("SELECT f.*, TRIM(CONCAT(COALESCE(u.prenom,''),' ',COALESCE(u.nom,''))) AS auteur FROM suivi_fiches f LEFT JOIN utilisateurs u ON u.id = f.auteur_id WHERE f.type_equipe = ? AND f.equipe_id = ? ORDER BY f.date_reunion DESC, f.id DESC");
    $st->execute([$t, $id]); $fiches = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $db->prepare("SELECT * FROM suivi_jalons WHERE type_equipe = ? AND equipe_id = ? ORDER BY date_cible");
    $st->execute([$t, $id]); $jalons = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $db->prepare("SELECT l.*, TRIM(CONCAT(u.prenom,' ',u.nom,COALESCE((SELECT CONCAT(' (',e.matricule,')') FROM etudiants e WHERE e.utilisateur_id = u.id LIMIT 1),''))) AS auteur FROM suivi_livrables l LEFT JOIN utilisateurs u ON u.id = l.depose_par WHERE l.type_equipe = ? AND l.equipe_id = ? ORDER BY l.date_depot DESC");
    $st->execute([$t, $id]); $livrables = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $db->prepare("SELECT m.*, TRIM(CONCAT(u.prenom,' ',u.nom,COALESCE((SELECT CONCAT(' (',e.matricule,')') FROM etudiants e WHERE e.utilisateur_id = u.id LIMIT 1),''))) AS auteur, u.role FROM suivi_messages m LEFT JOIN utilisateurs u ON u.id = m.auteur_id WHERE m.type_equipe = ? AND m.equipe_id = ? ORDER BY m.date_envoi");
    $st->execute([$t, $id]); $messages = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $db->prepare("SELECT * FROM suivi_reunions WHERE type_equipe = ? AND equipe_id = ? ORDER BY date_heure DESC");
    $st->execute([$t, $id]); $reunions = $st->fetchAll(PDO::FETCH_ASSOC);
    $membres = suivi_membres($db, $eq);
    $jalon_nom = array_column($jalons, 'titre', 'id');

    // ---------- en-tête
    $o = '<details class="sv-card' . ($t === 'partenaire' ? ' sv-partenaire' : '') . '" id="eq-' . $cle . '"' . ($ouvert ? ' open' : '') . '><summary>';
    $o .= '<span class="sv-titre">' . $h($eq['nom']) . '</span>';
    $o .= '<span class="badge ' . ($t === 'partenaire' ? 'badge-purple' : 'badge-info') . '">' . ($t === 'partenaire' ? 'Partenaire' : 'Interne') . '</span>';
    $o .= suivi_badge_statut($etat);
    $o .= '<span class="sv-bar" title="' . $etat['taux'] . ' %"><span class="sv-fill" style="display:block;width:' . $etat['taux'] . '%"></span></span><b>' . $etat['taux'] . ' %</b>';
    if ($role === 'administrateur' && $etat['fiche'] && !(int)$etat['fiche']['lu_admin']) $o .= '<span class="badge badge-success">Nouvelle fiche</span>';
    $o .= '<span class="sv-sous"><i class="fas fa-project-diagram"></i> ' . $h($eq['titre']) . ($eq['organisation'] ? ' — ' . $h($eq['organisation']) : '')
        . ' · <i class="fas fa-chalkboard-teacher"></i> ' . ($eq['enc_nom'] ? $h($eq['enc_nom']) : '<b style="color:#b91c1c;">sans encadrant</b>')
        . ' · ' . (int)$eq['nb_membres'] . ' membre(s)'
        . ($etat['fiche'] ? ' · dernière fiche le ' . date('d/m/Y', strtotime($etat['fiche']['date_reunion'])) : '')
        . ($etat['prochain_jalon'] ? ' · prochain jalon : ' . $h($etat['prochain_jalon']['titre']) . ' (' . date('d/m/Y', strtotime($etat['prochain_jalon']['date_cible'])) . ')' : '')
        . ($etat['prochaine_reunion'] ? ' · réunion le ' . date('d/m/Y H:i', strtotime($etat['prochaine_reunion']['date_heure'])) : '')
        . ($etat['raisons'] ? '<br><span style="color:#b45309;">⚠ ' . $h(implode(' · ', $etat['raisons'])) . '</span>' : '')
        . '</span></summary><div class="sv-body">';
    if ($membres) {
        $o .= '<div style="font-size:12px;color:var(--text-muted);margin-bottom:6px;"><i class="fas fa-users"></i> '
            . implode(', ', array_map(fn($m) => $h($m['prenom'] . ' ' . $m['nom']) . ' (' . $h($m['matricule'] . ' · ' . $m['niveau']) . ')', $membres)) . '</div>';
    }

    // ---------- onglets
    $nb = ['fiches' => count($fiches), 'jalons' => count($jalons), 'livrables' => count($livrables), 'echanges' => count($messages), 'reunions' => count($reunions)];
    $o .= '<div class="sv-tabs">';
    foreach ($onglets as $k => $lib) $o .= '<button type="button" class="sv-tab' . ($k === $onglet ? ' active' : '') . '" data-tab="' . $k . '">' . $lib . ' (' . $nb[$k] . ')</button>';
    $o .= '</div>';

    // ===== Fiches
    $o .= '<div class="sv-pane' . ($onglet === 'fiches' ? ' active' : '') . '" data-pane="fiches">';
    if ($dr['encadrant']) {
        $etapes = '';
        foreach (sout_etapes() as $tx => $lib) $etapes .= '<option value="' . $h($lib) . '" data-taux="' . $tx . '">' . $tx . ' % — ' . $h($lib) . '</option>';
        $o .= '<details' . (!$fiches ? ' open' : '') . '><summary class="btn btn-green btn-sm" style="display:inline-flex;margin-bottom:10px;"><i class="fas fa-plus"></i> Nouvelle fiche d\'évolution</summary>'
            . '<form method="POST" action="' . $h($page) . '" class="sv-form">' . $hidden . '<input type="hidden" name="suivi_action" value="fiche">'
            . '<div class="sv-row"><label>Date de la réunion *<input type="date" name="date_reunion" required value="' . date('Y-m-d') . '" max="' . date('Y-m-d') . '"></label>'
            . '<label>Participants<input type="text" name="participants" placeholder="Ex : toute l\'équipe, référent GIZ"></label></div>'
            . '<label>Avancées *<textarea name="avancees" rows="2" required placeholder="Ce qui a été fait depuis la dernière réunion"></textarea></label>'
            . '<label>Difficultés<textarea name="difficultes" rows="2" placeholder="Problèmes rencontrés"></textarea></label>'
            . '<label>Décisions<textarea name="decisions" rows="2" placeholder="Ce qui a été décidé pendant la réunion"></textarea></label>'
            . '<label>Prochaines étapes<textarea name="prochaines_etapes" rows="2" placeholder="Ce que l\'équipe doit faire d\'ici la prochaine réunion"></textarea></label>'
            . '<div class="sv-row"><label>Étape du projet<select name="etape" onchange="var o=this.options[this.selectedIndex];if(o.dataset.taux){var r=this.form.taux;r.value=o.dataset.taux;r.nextElementSibling.textContent=o.dataset.taux+\' %\';}"><option value="">—</option>' . $etapes . '</select></label>'
            . '<label>Taux d\'avancement *<input type="range" name="taux" min="0" max="100" step="5" value="' . $etat['taux'] . '" style="width:100%;accent-color:#2db34a;" oninput="this.nextElementSibling.textContent=this.value+\' %\'"><b>' . $etat['taux'] . ' %</b></label></div>'
            . '<label style="display:flex;gap:8px;align-items:center;"><input type="checkbox" name="bloque" value="1"> L\'équipe est <b style="color:#b91c1c;">bloquée</b> (le statut passe à « Bloqué » et l\'admin est prévenu)</label>'
            . '<div><button type="submit" class="btn btn-green"><i class="fas fa-save"></i> Enregistrer la fiche</button></div></form></details>';
    }
    if (!$fiches) $o .= '<div class="sv-vide">Aucune fiche d\'évolution pour le moment.</div>';
    foreach ($fiches as $f) {
        $o .= '<div class="sv-item"><h5><i class="fas fa-clipboard-list"></i> Réunion du ' . date('d/m/Y', strtotime($f['date_reunion']))
            . ' <span class="badge badge-info">' . (int)$f['taux'] . ' %</span>'
            . ((int)$f['bloque'] ? ' <span class="badge badge-danger">Bloqué</span>' : '')
            . ($f['etape'] ? ' <small style="color:var(--text-muted);font-weight:400;">' . $h($f['etape']) . '</small>' : '')
            . ($dr['encadrant'] ? '<span class="sv-acts" style="margin-left:auto;"><a href="' . $lien('suppr_fiche', '&id=' . (int)$f['id'] . '&onglet=fiches') . '" style="color:#b91c1c;" onclick="return confirm(\'Supprimer cette fiche ?\')">supprimer</a></span>' : '')
            . '</h5>';
        if ($f['participants']) $o .= '<div style="font-size:12px;color:var(--text-muted);">Participants : ' . $h($f['participants']) . '</div>';
        foreach (['avancees' => 'Avancées', 'difficultes' => 'Difficultés', 'decisions' => 'Décisions', 'prochaines_etapes' => 'Prochaines étapes'] as $k => $lib) {
            if (!empty($f[$k])) $o .= '<div class="sv-k">' . $lib . '</div><div>' . $nl($f[$k]) . '</div>';
        }
        $o .= '<div style="font-size:11px;color:var(--text-muted);margin-top:6px;">Rédigée par ' . $h($f['auteur'] ?: 'l\'encadrant') . ' le ' . date('d/m/Y H:i', strtotime($f['date_creation'])) . '</div></div>';
    }
    $o .= '</div>';

    // ===== Jalons
    $o .= '<div class="sv-pane' . ($onglet === 'jalons' ? ' active' : '') . '" data-pane="jalons">';
    if ($dr['encadrant']) {
        $o .= '<form method="POST" action="' . $h($page) . '" class="sv-form">' . $hidden . '<input type="hidden" name="suivi_action" value="jalon">'
            . '<div class="sv-row"><label>Jalon *<input type="text" name="titre" required maxlength="150" placeholder="Ex : Maquette validée"></label>'
            . '<label>Date cible *<input type="date" name="date_cible" required></label></div>'
            . '<label>Description<input type="text" name="description" placeholder="Ce qui est attendu"></label>'
            . '<div><button type="submit" class="btn btn-green btn-sm"><i class="fas fa-flag"></i> Ajouter le jalon</button></div></form>';
    }
    if (!$jalons) $o .= '<div class="sv-vide">Aucun jalon défini.</div>';
    foreach ($jalons as $j) {
        $retard = !$j['atteint'] && strtotime($j['date_cible']) < strtotime(date('Y-m-d'));
        $o .= '<div class="sv-item"><h5>' . ($j['atteint'] ? '✅' : ($retard ? '⏰' : '🏁')) . ' ' . $h($j['titre'])
            . ' <span class="badge ' . ($j['atteint'] ? 'badge-success' : ($retard ? 'badge-danger' : 'badge-warning')) . '">'
            . ($j['atteint'] ? 'Atteint' . ($j['date_atteint'] ? ' le ' . date('d/m/Y', strtotime($j['date_atteint'])) : '') : ($retard ? 'En retard' : 'À venir')) . '</span>'
            . ' <small style="font-weight:400;">pour le ' . date('d/m/Y', strtotime($j['date_cible'])) . '</small>';
        if ($dr['encadrant']) {
            $o .= '<span class="sv-acts" style="margin-left:auto;"><a href="' . $lien('jalon_atteint', '&id=' . (int)$j['id'] . '&onglet=jalons') . '">' . ($j['atteint'] ? 'marquer non atteint' : 'marquer atteint') . '</a>'
                . '<a href="' . $lien('suppr_jalon', '&id=' . (int)$j['id'] . '&onglet=jalons') . '" style="color:#b91c1c;" onclick="return confirm(\'Supprimer ce jalon ?\')">supprimer</a></span>';
        }
        $o .= '</h5>' . ($j['description'] ? '<div>' . $h($j['description']) . '</div>' : '');
        $lj = array_filter($livrables, fn($l) => (int)$l['jalon_id'] === (int)$j['id']);
        if ($lj) $o .= '<div style="font-size:12px;margin-top:4px;"><i class="fas fa-paperclip"></i> ' . count($lj) . ' livrable(s) rattaché(s)</div>';
        $o .= '</div>';
    }
    $o .= '</div>';

    // ===== Livrables
    $o .= '<div class="sv-pane' . ($onglet === 'livrables' ? ' active' : '') . '" data-pane="livrables">';
    if ($dr['livrable']) {
        $opts = '<option value="">— Aucun jalon —</option>';
        foreach ($jalons as $j) $opts .= '<option value="' . (int)$j['id'] . '">' . $h($j['titre']) . ' (' . date('d/m/Y', strtotime($j['date_cible'])) . ')</option>';
        $o .= '<form method="POST" action="' . $h($page) . '" enctype="multipart/form-data" class="sv-form">' . $hidden . '<input type="hidden" name="suivi_action" value="livrable">'
            . '<div class="sv-row"><label>Titre<input type="text" name="titre" maxlength="150" placeholder="Ex : Cahier des charges v1"></label>'
            . '<label>Jalon concerné<select name="jalon_id">' . $opts . '</select></label></div>'
            . '<label>Fichier * <small style="font-weight:400;color:var(--text-muted);">(max ' . suivi_taille_txt(suivi_taille_max()) . ')</small><input type="file" name="fichier" required accept=".' . implode(',.', suivi_extensions()) . '" style="margin-top:4px;"></label>'
            . '<label>Commentaire<input type="text" name="commentaire" placeholder="Facultatif"></label>'
            . '<div><button type="submit" class="btn btn-green btn-sm"><i class="fas fa-upload"></i> Déposer le livrable</button></div></form>';
    }
    if (!$livrables) $o .= '<div class="sv-vide">Aucun livrable déposé.</div>';
    foreach ($livrables as $l) {
        $o .= '<div class="sv-item"><h5><i class="fas fa-file"></i> <a href="../suivi_fichier.php?id=' . (int)$l['id'] . '" style="color:var(--blue-main);">' . $h($l['titre']) . '</a>'
            . ' <small style="font-weight:400;color:var(--text-muted);">' . $h($l['nom_original']) . ' · ' . suivi_taille_txt((int)$l['taille']) . '</small>'
            . ($l['jalon_id'] && isset($jalon_nom[$l['jalon_id']]) ? ' <span class="badge badge-warning"><i class="fas fa-flag" style="margin-right:3px;"></i>' . $h($jalon_nom[$l['jalon_id']]) . '</span>' : '')
            . ((int)$l['depose_par'] === $uid || $dr['encadrant'] ? '<span class="sv-acts" style="margin-left:auto;"><a href="' . $lien('suppr_livrable', '&id=' . (int)$l['id'] . '&onglet=livrables') . '" style="color:#b91c1c;" onclick="return confirm(\'Supprimer ce livrable ?\')">supprimer</a></span>' : '')
            . '</h5>' . ($l['commentaire'] ? '<div>' . $h($l['commentaire']) . '</div>' : '')
            . '<div style="font-size:11px;color:var(--text-muted);">Déposé par ' . $h($l['auteur']) . ' le ' . date('d/m/Y H:i', strtotime($l['date_depot'])) . '</div></div>';
    }
    $o .= '</div>';

    // ===== Échanges
    $roles = ['administrateur' => 'Admin', 'enseignant' => 'Encadrant', 'etudiant' => 'Étudiant', 'partenariat' => 'Partenaire'];
    $o .= '<div class="sv-pane' . ($onglet === 'echanges' ? ' active' : '') . '" data-pane="echanges">';
    $o .= '<div style="max-height:360px;overflow-y:auto;display:flex;flex-direction:column;padding:4px;">';
    if (!$messages) $o .= '<div class="sv-vide">Aucun message. Écrivez le premier !</div>';
    foreach ($messages as $m) {
        $o .= '<div class="sv-msg' . ((int)$m['auteur_id'] === $uid ? ' moi' : '') . '"><small><b>' . $h($m['auteur']) . '</b> · ' . ($roles[$m['role']] ?? '') . ' · ' . date('d/m/Y H:i', strtotime($m['date_envoi'])) . '</small>' . $nl($m['message']) . '</div>';
    }
    $o .= '</div>';
    if ($dr['message']) {
        $o .= '<form method="POST" action="' . $h($page) . '" class="sv-form" style="margin-top:10px;">' . $hidden . '<input type="hidden" name="suivi_action" value="message">'
            . '<textarea name="message" rows="2" required placeholder="Votre message à l\'équipe, l\'encadrant' . ($t === 'partenaire' ? ' et le partenaire' : '') . '…"></textarea>'
            . '<div><button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-paper-plane"></i> Envoyer</button></div></form>';
    }
    $o .= '</div>';

    // ===== Réunions
    $o .= '<div class="sv-pane' . ($onglet === 'reunions' ? ' active' : '') . '" data-pane="reunions">';
    if ($dr['encadrant']) {
        $o .= '<form method="POST" action="' . $h($page) . '" class="sv-form">' . $hidden . '<input type="hidden" name="suivi_action" value="reunion">'
            . '<div class="sv-row"><label>Date et heure *<input type="datetime-local" name="date_heure" required min="' . date('Y-m-d\TH:i') . '"></label>'
            . '<label>Lieu<input type="text" name="lieu" placeholder="Ex : Salle B12, ou lien visio"></label></div>'
            . '<label>Objet<input type="text" name="objet" placeholder="Ex : Point sur la maquette"></label>'
            . '<div><button type="submit" class="btn btn-green btn-sm"><i class="fas fa-calendar-plus"></i> Programmer la réunion</button>'
            . ' <small style="color:var(--text-muted);">L\'équipe' . ($t === 'partenaire' ? ' et le partenaire' : '') . ' sont prévenus, avec un rappel la veille.</small></div></form>';
    }
    if (!$reunions) $o .= '<div class="sv-vide">Aucune réunion programmée.</div>';
    foreach ($reunions as $r) {
        $futur = strtotime($r['date_heure']) >= time();
        $o .= '<div class="sv-item"><h5><i class="fas fa-calendar-alt"></i> ' . date('d/m/Y à H:i', strtotime($r['date_heure']))
            . ' <span class="badge ' . ($futur ? 'badge-success' : 'badge-info') . '">' . ($futur ? 'À venir' : 'Passée') . '</span>'
            . ($dr['encadrant'] ? '<span class="sv-acts" style="margin-left:auto;"><a href="' . $lien('suppr_reunion', '&id=' . (int)$r['id'] . '&onglet=reunions') . '" style="color:#b91c1c;" onclick="return confirm(\'Supprimer cette réunion ?\')">' . ($futur ? 'annuler' : 'supprimer') . '</a></span>' : '')
            . '</h5>' . ($r['lieu'] ? '<div><i class="fas fa-map-marker-alt"></i> ' . $h($r['lieu']) . '</div>' : '') . ($r['objet'] ? '<div>' . $h($r['objet']) . '</div>' : '') . '</div>';
    }
    $o .= '</div>';

    $o .= '</div></details>';
    return $o;
}
