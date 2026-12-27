<?php
// ============================================================
// config/co_encadrants.php — Plusieurs encadrants pour un même projet d'enseignant
//
// - projets.enseignant_id reste l'encadrant PRINCIPAL : il a proposé le projet, lui seul peut le supprimer.
// - projets_co_encadrants contient les autres. Ils voient le projet et ses équipes et ont les mêmes droits
//   que le principal pour le suivi, les réunions, les livrables et la déclaration de soutenance.
// - Aucune migration à lancer : la table est créée à la première utilisation.
// ============================================================

function ce_installer(PDO $db): void {
    static $fait = false;
    if ($fait) return;
    if (!$db->query("SHOW TABLES LIKE 'projets\\_co\\_encadrants'")->fetch()) {
        $db->exec("CREATE TABLE IF NOT EXISTS projets_co_encadrants (
            projet_id INT NOT NULL,
            enseignant_id INT NOT NULL,
            date_ajout DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (projet_id, enseignant_id),
            KEY idx_enseignant (enseignant_id)
        )");
    }
    $fait = true;
}

/** Condition SQL : l'enseignant encadre ce projet, comme principal ou comme co-encadrant. $p : alias de la table projets. */
function ce_condition(PDO $db, int $enseignant_id, string $p = 'p'): string {
    ce_installer($db);
    return "($p.enseignant_id = $enseignant_id OR EXISTS (SELECT 1 FROM projets_co_encadrants ce WHERE ce.projet_id = $p.id AND ce.enseignant_id = $enseignant_id))";
}

/** Expression SQL : « Prénom Nom, Prénom Nom » de tous les encadrants, le principal en premier. */
function ce_noms_sql(PDO $db, string $p = 'p'): string {
    ce_installer($db);
    return "(SELECT COALESCE(GROUP_CONCAT(TRIM(CONCAT(ceu.prenom, ' ', ceu.nom)) ORDER BY cen.id <> $p.enseignant_id, ceu.nom, ceu.prenom SEPARATOR ', '), '')
             FROM enseignants cen JOIN utilisateurs ceu ON ceu.id = cen.utilisateur_id
             WHERE cen.id = $p.enseignant_id OR EXISTS (SELECT 1 FROM projets_co_encadrants ce WHERE ce.projet_id = $p.id AND ce.enseignant_id = cen.id))";
}

/** Tous les enseignants : [id => « Prénom Nom »]. */
function ce_enseignants(PDO $db): array {
    return $db->query("SELECT en.id, TRIM(CONCAT(u.prenom, ' ', u.nom)) FROM enseignants en JOIN utilisateurs u ON u.id = en.utilisateur_id
                       ORDER BY TRIM(CONCAT(u.prenom, ' ', u.nom)), en.id")->fetchAll(PDO::FETCH_KEY_PAIR);
}

/** Identifiants des co-encadrants d'un projet (sans le principal). */
function ce_ids(PDO $db, int $projet_id): array {
    ce_installer($db);
    $st = $db->prepare("SELECT enseignant_id FROM projets_co_encadrants WHERE projet_id = ?");
    $st->execute([$projet_id]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/** Remplace les co-encadrants d'un projet. Les identifiants inconnus et le principal sont ignorés. Les nouveaux sont prévenus. */
function ce_enregistrer(PDO $db, int $projet_id, array $ids): void {
    ce_installer($db);
    $st = $db->prepare("SELECT titre, enseignant_id FROM projets WHERE id = ?");
    $st->execute([$projet_id]);
    $projet = $st->fetch(PDO::FETCH_ASSOC);
    if (!$projet) return;
    $ids = array_unique(array_map('intval', array_filter($ids, 'is_scalar')));
    $ids = array_values(array_diff(array_intersect($ids, array_keys(ce_enseignants($db))), [(int)$projet['enseignant_id']]));
    $avant = ce_ids($db, $projet_id);
    $retirer = $db->prepare("DELETE FROM projets_co_encadrants WHERE projet_id = ? AND enseignant_id = ?");
    foreach (array_diff($avant, $ids) as $e) $retirer->execute([$projet_id, $e]);
    $ajouter = $db->prepare("INSERT IGNORE INTO projets_co_encadrants (projet_id, enseignant_id) VALUES (?, ?)");
    foreach (array_diff($ids, $avant) as $e) {
        $ajouter->execute([$projet_id, $e]);
        ce_prevenir($db, $e, $projet['titre']);
    }
}

function ce_prevenir(PDO $db, int $enseignant_id, string $titre): void {
    $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu) SELECT utilisateur_id, 'projet', 'Encadrement d''un projet', ?, 0 FROM enseignants WHERE id = ?")
       ->execute(["Vous êtes encadrant du projet « $titre ».", $enseignant_id]);
}

/** À appeler quand un projet est supprimé. */
function ce_oublier_projet(PDO $db, int $projet_id): void {
    ce_installer($db);
    $db->prepare("DELETE FROM projets_co_encadrants WHERE projet_id = ? AND NOT EXISTS (SELECT 1 FROM projets p WHERE p.id = ?)")->execute([$projet_id, $projet_id]);
}

/** Cases à cocher « co_encadrants[] », avec une recherche par nom. $sauf : enseignant à ne pas proposer. */
function ce_cases(PDO $db, array $coches = [], int $sauf = 0): string {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $o = '<input type="search" placeholder="Rechercher un enseignant…" aria-label="Rechercher un enseignant" style="margin-bottom:6px;width:100%;" oninput="const q=this.value.toLowerCase();this.nextElementSibling.querySelectorAll(\'label\').forEach(l=>l.style.display=l.textContent.toLowerCase().includes(q)?\'flex\':\'none\')">'
       . '<div style="max-height:190px;overflow-y:auto;border:1.5px solid var(--border);border-radius:8px;padding:6px 10px;">';
    foreach (ce_enseignants($db) as $id => $nom) {
        if ((int)$id === $sauf) continue;
        $o .= '<label style="display:flex;align-items:center;gap:8px;padding:4px 0;margin:0;font-weight:500;font-size:13px;cursor:pointer;"><input type="checkbox" name="co_encadrants[]" value="' . (int)$id . '"'
            . (in_array((int)$id, $coches, true) ? ' checked' : '') . ' style="width:auto;margin:0;"> ' . $h($nom) . '</label>';
    }
    return $o . '</div>';
}
