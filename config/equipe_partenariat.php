<?php
// ============================================================
// config/equipe_partenariat.php — Étape 4 DevLab : constitution des équipes partenaires
// - Un encadrant (enseignant SupNum) par groupe
// - Taille : le nombre d'étudiants demandé par l'étude du projet, sinon 4 à 5 (avertissement, pas de blocage)
// - Mélange des niveaux (S1 … S6)
// - Charge des encadrants (groupes partenaires, projets internes, stages)
// ============================================================

const EP_TAILLE_MIN = 4;
const EP_TAILLE_MAX = 5;

function ep_installer(PDO $db): void {
    static $fait = false;
    if ($fait) return;
    $fait = true;
    try { $cols = $db->query("SHOW COLUMNS FROM groupes_partenariat")->fetchAll(PDO::FETCH_COLUMN); }
    catch (Exception $e) { return; }
    if (!in_array('enseignant_id', $cols, true)) $db->exec("ALTER TABLE groupes_partenariat ADD COLUMN enseignant_id INT NULL");
    if (!in_array('date_encadrant', $cols, true)) $db->exec("ALTER TABLE groupes_partenariat ADD COLUMN date_encadrant DATETIME NULL");
}

/** Message d'avertissement si la taille ne convient pas ('' sinon). $requis : nombre demandé par l'étude du projet. */
function ep_alerte_taille(int $n, ?int $requis = null): string {
    if ($requis) return $n === $requis ? '' : "Le groupe a $n étudiant(s) : ce projet en demande $requis.";
    if ($n >= EP_TAILLE_MIN && $n <= EP_TAILLE_MAX) return '';
    return $n < EP_TAILLE_MIN
        ? "Le groupe a $n étudiant(s) : il est recommandé d'avoir " . EP_TAILLE_MIN . " à " . EP_TAILLE_MAX . " étudiants."
        : "Le groupe a $n étudiants : il est recommandé d'avoir " . EP_TAILLE_MIN . " à " . EP_TAILLE_MAX . " étudiants maximum.";
}

/** Badge taille : vert si la taille convient, orange sinon. */
function ep_badge_taille(int $n, ?int $requis = null): string {
    $alerte = ep_alerte_taille($n, $requis);
    $ok = $alerte === '';
    return '<span class="badge ' . ($ok ? 'badge-success' : 'badge-warning') . '" title="' . htmlspecialchars($ok ? 'Taille conforme' : $alerte) . '">'
         . ($ok ? '' : '⚠ ') . $n . ($requis ? '/' . $requis : '') . ' étudiant(s)</span>';
}

/** Niveaux d'un groupe : ['S2' => 2, 'S4' => 1, …] */
function ep_niveaux(PDO $db, int $groupe_id): array {
    $st = $db->prepare("SELECT e.niveau, COUNT(*) n FROM groupes_partenariat_membres gm JOIN etudiants e ON e.id = gm.etudiant_id WHERE gm.groupe_id = ? GROUP BY e.niveau ORDER BY e.niveau");
    $st->execute([$groupe_id]);
    return array_map('intval', array_column($st->fetchAll(PDO::FETCH_ASSOC), 'n', 'niveau'));
}

/** Badges « 2×S2 · 1×S4 » + signal si un seul niveau. */
function ep_badge_niveaux(array $niv): string {
    if (!$niv) return '';
    $txt = implode(' · ', array_map(fn($k, $v) => $v . '×' . $k, array_keys($niv), $niv));
    $melange = count($niv) > 1;
    return '<span class="badge ' . ($melange ? 'badge-info' : 'badge-warning') . '" title="'
         . ($melange ? 'Niveaux mélangés' : 'Tous les membres ont le même niveau : il est conseillé de mélanger les niveaux si possible') . '">'
         . ($melange ? '<i class="fas fa-layer-group"></i> ' : '⚠ ') . htmlspecialchars($txt) . '</span>';
}

/** Liste des enseignants avec leur charge actuelle. */
function ep_enseignants(PDO $db): array {
    $sql = "SELECT en.id, u.nom, u.prenom,
              (SELECT COUNT(*) FROM groupes_partenariat g WHERE g.enseignant_id = en.id) AS nb_groupes,
              (SELECT COUNT(*) FROM projets p WHERE p.enseignant_id = en.id AND p.statut = 'approuve') AS nb_projets";
    $stages = true;
    try { $db->query("SELECT enseignant_id FROM stages_admin LIMIT 0"); } catch (Exception $e) { $stages = false; }
    if ($stages) $sql .= ", (SELECT COUNT(*) FROM stages_admin s WHERE s.enseignant_id = en.id) AS nb_stages";
    $sql .= " FROM enseignants en JOIN utilisateurs u ON u.id = en.utilisateur_id WHERE u.is_active = 1 ORDER BY u.nom, u.prenom";
    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['nb_stages'] = (int)($r['nb_stages'] ?? 0);
        $r['charge'] = (int)$r['nb_groupes'] + (int)$r['nb_projets'] + $r['nb_stages'];
    }
    return $rows;
}

/** Texte de charge : « 2 groupes partenaires · 1 projet interne · 0 stage ». */
function ep_charge_txt(array $e): string {
    $p = fn($n, $s, $pl) => $n . ' ' . ($n > 1 ? $pl : $s);
    return $p((int)$e['nb_groupes'], 'groupe partenaire', 'groupes partenaires') . ' · '
         . $p((int)$e['nb_projets'], 'projet interne', 'projets internes') . ' · '
         . $p((int)$e['nb_stages'], 'stage', 'stages');
}

/** <select> des encadrants avec la charge dans chaque option. */
function ep_select_encadrant(array $enseignants, $selected = null, string $name = 'enseignant_id'): string {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $o = '<select name="' . $h($name) . '" style="padding:6px 10px;border:1.5px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);max-width:100%;">';
    $o .= '<option value="">— Aucun encadrant —</option>';
    foreach ($enseignants as $e) {
        $o .= '<option value="' . (int)$e['id'] . '"' . ((int)$selected === (int)$e['id'] ? ' selected' : '') . '>'
            . $h($e['prenom'] . ' ' . $e['nom']) . ' — charge ' . (int)$e['charge'] . ' (' . $h(ep_charge_txt($e)) . ')</option>';
    }
    return $o . '</select>';
}

/** Groupes partenaires d'un projet, avec encadrant, membres et niveaux. */
function ep_groupes_projet(PDO $db, int $projet_id): array {
    $st = $db->prepare("SELECT g.*, u.nom AS enc_nom, u.prenom AS enc_prenom, u.email AS enc_email
                        FROM groupes_partenariat g
                        LEFT JOIN enseignants en ON en.id = g.enseignant_id
                        LEFT JOIN utilisateurs u ON u.id = en.utilisateur_id
                        WHERE g.projet_id = ? ORDER BY g.id");
    $st->execute([$projet_id]);
    $groupes = $st->fetchAll(PDO::FETCH_ASSOC);
    $qm = $db->prepare("SELECT e.id, e.matricule, e.niveau, us.nom, us.prenom, us.email FROM groupes_partenariat_membres gm
                        JOIN etudiants e ON e.id = gm.etudiant_id JOIN utilisateurs us ON us.id = e.utilisateur_id
                        WHERE gm.groupe_id = ? ORDER BY us.nom");
    foreach ($groupes as &$g) {
        $qm->execute([$g['id']]);
        $g['membres'] = $qm->fetchAll(PDO::FETCH_ASSOC);
        $g['niveaux'] = ep_niveaux($db, (int)$g['id']);
    }
    return $groupes;
}
