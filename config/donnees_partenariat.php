<?php
// ============================================================
// config/donnees_partenariat.php — Fichiers de données des projets partenaires
// - Le partenaire dépose ses fichiers de données sur la plateforme.
// - Les fichiers restent VERROUILLÉS jusqu'à la « date d'accès aux données ».
// - Ensuite, seuls les étudiants membres d'un groupe du projet peuvent les télécharger.
// - Le jour J, chaque membre reçoit une notification automatique (au premier chargement d'une page).
// - Les fichiers ne sont jamais accessibles par une URL directe (.htaccess) : ils passent par donnees_partenariat.php.
// ============================================================

const DP_DOSSIER = __DIR__ . '/../uploads/donnees_partenariat/';
const DP_TAILLE_MAX = 50 * 1024 * 1024;   // 50 Mo (limité aussi par upload_max_filesize de PHP)

function dp_extensions(): array {
    return ['csv', 'xlsx', 'xls', 'ods', 'json', 'xml', 'txt', 'sql', 'pdf', 'doc', 'docx', 'zip', 'rar', '7z', 'png', 'jpg', 'jpeg'];
}

/** Taille réellement acceptée = le plus petit entre 50 Mo et la config PHP. */
function dp_taille_max(): int {
    $conv = function ($v) {
        $v = trim((string)$v); if ($v === '') return PHP_INT_MAX;
        $n = (int)$v; $u = strtolower(substr($v, -1));
        return $u === 'g' ? $n << 30 : ($u === 'm' ? $n << 20 : ($u === 'k' ? $n << 10 : $n));
    };
    return min(DP_TAILLE_MAX, $conv(ini_get('upload_max_filesize')), $conv(ini_get('post_max_size')));
}

function dp_taille_txt(int $o): string {
    return $o >= 1048576 ? round($o / 1048576, 1) . ' Mo' : max(1, round($o / 1024)) . ' Ko';
}

function dp_installer(PDO $db): void {
    static $fait = false;
    if ($fait) return;
    $fait = true;
    $db->exec("CREATE TABLE IF NOT EXISTS donnees_partenariat (
        id INT AUTO_INCREMENT PRIMARY KEY,
        projet_id INT NOT NULL,
        fichier VARCHAR(120) NOT NULL,
        nom_original VARCHAR(200) NOT NULL,
        taille INT NOT NULL DEFAULT 0,
        depose_par INT NOT NULL,
        date_depot DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_projet (projet_id)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS donnees_partenariat_notifs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        projet_id INT NOT NULL,
        etudiant_id INT NOT NULL,
        date_notif DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_proj_etu (projet_id, etudiant_id)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    if (!is_dir(DP_DOSSIER)) @mkdir(DP_DOSSIER, 0775, true);
    if (is_dir(DP_DOSSIER) && !file_exists(DP_DOSSIER . '.htaccess')) {
        @file_put_contents(DP_DOSSIER . '.htaccess',
            "# Accès direct interdit : fichiers servis uniquement par donnees_partenariat.php\n"
          . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
          . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
    }
}

/** Vrai si la date d'accès est atteinte (ou non renseignée). */
function dp_disponible(array $p): bool {
    return empty($p['date_acces_donnees']) || strtotime($p['date_acces_donnees']) <= strtotime(date('Y-m-d'));
}

function dp_fichiers(PDO $db, int $projet_id): array {
    $st = $db->prepare("SELECT * FROM donnees_partenariat WHERE projet_id = ? ORDER BY date_depot DESC");
    $st->execute([$projet_id]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Dépôt d'un ou plusieurs fichiers par le partenaire. Retourne [nb_ok, erreurs[]]. */
function dp_deposer(PDO $db, int $projet_id, int $uid, array $files): array {
    $ok = 0; $err = [];
    $noms = (array)($files['name'] ?? []);
    foreach ($noms as $i => $nom) {
        if ($nom === '' || $nom === null) continue;
        $code = $files['error'][$i] ?? UPLOAD_ERR_NO_FILE;
        $nom_original = mb_substr(basename((string)$nom), 0, 200);
        if ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) { $err[] = "$nom_original : trop volumineux (max " . dp_taille_txt(dp_taille_max()) . ")."; continue; }
        if ($code !== UPLOAD_ERR_OK) { $err[] = "$nom_original : erreur pendant l'envoi."; continue; }
        $ext = strtolower(pathinfo($nom_original, PATHINFO_EXTENSION));
        if (!in_array($ext, dp_extensions(), true)) { $err[] = "$nom_original : format non accepté."; continue; }
        $taille = (int)$files['size'][$i];
        if ($taille > dp_taille_max()) { $err[] = "$nom_original : trop volumineux (max " . dp_taille_txt(dp_taille_max()) . ")."; continue; }
        $nouveau = 'dp_' . $projet_id . '_' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
        if (!move_uploaded_file($files['tmp_name'][$i], DP_DOSSIER . $nouveau)) { $err[] = "$nom_original : impossible d'enregistrer le fichier."; continue; }
        $db->prepare("INSERT INTO donnees_partenariat (projet_id, fichier, nom_original, taille, depose_par) VALUES (?, ?, ?, ?, ?)")
           ->execute([$projet_id, $nouveau, $nom_original, $taille, $uid]);
        $ok++;
    }
    if ($ok > 0) {
        // Nouveaux fichiers : les membres seront de nouveau prévenus.
        $db->prepare("DELETE FROM donnees_partenariat_notifs WHERE projet_id = ?")->execute([$projet_id]);
        dp_notifier($db);
    }
    return [$ok, $err];
}

/** Suppression d'un fichier par le partenaire propriétaire du projet (ou l'admin). */
function dp_supprimer(PDO $db, int $fichier_id, int $uid, bool $admin = false): bool {
    $st = $db->prepare("SELECT d.*, p.utilisateur_id FROM donnees_partenariat d JOIN projets_partenariat p ON p.id = d.projet_id WHERE d.id = ?");
    $st->execute([$fichier_id]);
    $f = $st->fetch(PDO::FETCH_ASSOC);
    if (!$f || (!$admin && (int)$f['utilisateur_id'] !== $uid)) return false;
    @unlink(DP_DOSSIER . basename($f['fichier']));
    $db->prepare("DELETE FROM donnees_partenariat WHERE id = ?")->execute([$fichier_id]);
    return true;
}

/** L'étudiant est-il membre d'un groupe de ce projet ? */
function dp_est_membre(PDO $db, int $projet_id, int $etudiant_id): bool {
    $st = $db->prepare("SELECT 1 FROM groupes_partenariat g JOIN groupes_partenariat_membres gm ON gm.groupe_id = g.id WHERE g.projet_id = ? AND gm.etudiant_id = ? LIMIT 1");
    $st->execute([$projet_id, $etudiant_id]);
    return (bool)$st->fetchColumn();
}

/**
 * Notifications automatiques : pour chaque projet dont la date d'accès est atteinte
 * et qui a des fichiers, prévient chaque membre d'équipe qui ne l'a pas encore été.
 * Appelée au chargement des pages concernées (pas besoin de tâche planifiée).
 */
function dp_notifier(PDO $db): void {
    try {
        $rows = $db->query("
            SELECT DISTINCT p.id AS projet_id, p.titre, gm.etudiant_id, e.utilisateur_id
            FROM projets_partenariat p
            JOIN donnees_partenariat d ON d.projet_id = p.id
            JOIN groupes_partenariat g ON g.projet_id = p.id
            JOIN groupes_partenariat_membres gm ON gm.groupe_id = g.id
            JOIN etudiants e ON e.id = gm.etudiant_id
            LEFT JOIN donnees_partenariat_notifs n ON n.projet_id = p.id AND n.etudiant_id = gm.etudiant_id
            WHERE n.id IS NULL AND (p.date_acces_donnees IS NULL OR p.date_acces_donnees <= CURDATE())
        ")->fetchAll(PDO::FETCH_ASSOC);
        $ins_notif = $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu, lien) VALUES (?, 'projet', ?, ?, 0, 'projets_partenariat.php')");
        $ins_flag  = $db->prepare("INSERT IGNORE INTO donnees_partenariat_notifs (projet_id, etudiant_id) VALUES (?, ?)");
        foreach ($rows as $r) {
            $ins_flag->execute([$r['projet_id'], $r['etudiant_id']]);
            if ($ins_flag->rowCount() > 0) {
                $ins_notif->execute([$r['utilisateur_id'], 'Données du projet disponibles',
                    "Les données du projet « " . $r['titre'] . " » sont disponibles. Vous pouvez les télécharger."]);
            }
        }
    } catch (Exception $e) { /* tables pas encore prêtes : on réessaiera plus tard */ }
}

/**
 * Bloc HTML de la liste des fichiers.
 * $peut_dl : l'utilisateur a le droit de télécharger ; $suppr_url : préfixe du lien de suppression (ou '').
 */
function dp_bloc(array $p, array $fichiers, bool $peut_dl, string $suppr_url = '', string $base = '../'): string {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $date = !empty($p['date_acces_donnees']) ? date('d/m/Y', strtotime($p['date_acces_donnees'])) : null;
    $dispo = dp_disponible($p);
    $html = '<div style="border:1px solid var(--border);border-left:4px solid var(--blue-main);border-radius:10px;padding:12px 14px;margin:8px 0;background:var(--surface);">';
    $html .= '<div style="font-weight:700;font-size:13px;margin-bottom:6px;"><i class="fas fa-database"></i> Fichiers de données '
           . ($dispo ? '<span class="badge badge-success">accessibles à l\'équipe</span>'
                     : '<span class="badge badge-warning"><i class="fas fa-lock"></i> verrouillés jusqu\'au ' . $h($date) . '</span>') . '</div>';
    if (!$fichiers) {
        $html .= '<div style="font-size:13px;color:var(--text-muted);">Aucun fichier déposé pour le moment.</div>';
    } else {
        $html .= '<ul style="list-style:none;margin:0;padding:0;">';
        foreach ($fichiers as $f) {
            $html .= '<li style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;padding:5px 0;border-bottom:1px dashed var(--border);font-size:13px;">'
                   . '<i class="fas fa-file"></i> ';
            $html .= $peut_dl
                ? '<a href="' . $h($base) . 'donnees_partenariat.php?id=' . (int)$f['id'] . '" style="color:var(--blue-main);font-weight:600;">' . $h($f['nom_original']) . '</a>'
                : '<span style="font-weight:600;">' . $h($f['nom_original']) . '</span>';
            $html .= ' <small style="color:var(--text-muted);">' . dp_taille_txt((int)$f['taille']) . ' · ' . date('d/m/Y', strtotime($f['date_depot'])) . '</small>';
            if ($suppr_url !== '') {
                $html .= ' <a href="' . $h($suppr_url . (int)$f['id']) . '" class="btn btn-danger btn-sm" style="margin-left:auto;" onclick="return confirm(\'Supprimer ce fichier ?\')"><i class="fas fa-trash"></i></a>';
            }
            $html .= '</li>';
        }
        $html .= '</ul>';
    }
    $html .= '</div>';
    return $html;
}
