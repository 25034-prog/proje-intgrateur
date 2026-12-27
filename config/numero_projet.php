<?php
// ============================================================
// config/numero_projet.php — Numéro fixe des projets et affichage des vœux des groupes
//
// - Chaque projet approuvé reçoit un numéro (1, 2, 3… dans son semestre), enregistré dans projets.numero.
//   Ce numéro ne change JAMAIS, quel que soit le rang donné par un groupe, et n'est jamais redonné
//   à un autre projet, même après une suppression.
// - Le rang choisi par le groupe est, lui, dans demandes_projet.priorite.
// - Aucune migration à lancer : la colonne est créée à la première ouverture d'une page « Projets ».
//   Les projets déjà approuvés gardent le numéro que les étudiants voyaient (ordre de création).
// ============================================================

require_once __DIR__ . '/niveau_utilisateur.php';   // nu_libelle()

/** Crée la colonne si besoin et numérote les projets approuvés qui n'ont pas encore de numéro. */
function np_installer(PDO $db): void {
    if (!$db->query("SHOW COLUMNS FROM projets LIKE 'numero'")->fetch()) {
        try { $db->exec("ALTER TABLE projets ADD COLUMN numero INT NULL"); }
        catch (PDOException $e) { if (($e->errorInfo[1] ?? 0) !== 1060) throw $e; }   // 1060 : une autre page vient de la créer
    }
    $sql = "SELECT id, niveau FROM projets WHERE statut = 'approuve' AND numero IS NULL ORDER BY id";
    if (!$db->query($sql)->fetch()) return;

    // Un seul numéroteur à la fois, sinon deux projets pourraient recevoir le même numéro
    if (!$db->query("SELECT GET_LOCK('supnum_numero_projet', 10)")->fetchColumn()) return;
    try {
        $lire = $db->prepare("SELECT GREATEST(
            COALESCE((SELECT MAX(numero) FROM projets WHERE niveau = ?), 0),
            COALESCE((SELECT CAST(valeur AS UNSIGNED) FROM config WHERE cle = ? LIMIT 1), 0))");
        $retenir = $db->prepare("INSERT INTO config (cle, valeur) VALUES (?, ?) ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)");
        $donner = $db->prepare("UPDATE projets SET numero = ? WHERE id = ? AND numero IS NULL");
        foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $cle = 'dernier_numero_projet_' . $p['niveau'];
            $lire->execute([$p['niveau'], $cle]);
            $n = (int)$lire->fetchColumn() + 1;
            $lire->closeCursor();
            $retenir->execute([$cle, $n]);
            $donner->execute([$n, $p['id']]);
        }
    } finally {
        $db->query("SELECT RELEASE_LOCK('supnum_numero_projet')")->fetchColumn();
    }
}

/** « N° 52 — Titre » (titre seul si le projet n'a pas encore de numéro). Texte brut : à échapper à l'affichage. */
function np_titre($numero, $titre): string {
    return ($numero ? "N° $numero — " : '') . $titre;
}

/** Vœux de tous les groupes : [equipe_id => liste des projets dans l'ordre choisi par le groupe]. */
function np_voeux_par_groupe(PDO $db): array {
    $voeux = [];
    foreach ($db->query("SELECT d.equipe_id, d.priorite, d.statut, p.numero, p.titre
                         FROM demandes_projet d JOIN projets p ON p.id = d.projet_id
                         JOIN equipes q ON q.id = d.equipe_id AND q.archivee = 0
                         ORDER BY d.equipe_id, d.priorite, d.id")->fetchAll(PDO::FETCH_ASSOC) as $v) {
        $voeux[$v['equipe_id']][] = $v;
    }
    return $voeux;
}

/** Projets choisis par un groupe, dans l'ordre du groupe ; chaque projet garde son numéro fixe. */
function np_voeux_html(array $voeux): string {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $statuts = ['acceptee' => ['badge-success', 'Attribué'], 'refusee' => ['badge-danger', 'Non retenu'], 'en_attente' => ['badge-warning', 'En attente']];
    if (!$voeux) return '<p class="np-vide">Ce groupe n\'a pas encore choisi ses projets.</p>';
    $o = '<table class="np-choix"><thead><tr><th>Choix du groupe</th><th>N° du projet</th><th>Projet</th><th>Statut</th></tr></thead><tbody>';
    foreach ($voeux as $v) {
        [$cls, $lib] = $statuts[$v['statut']] ?? ['badge-info', $v['statut']];
        $rang = (int)$v['priorite'];
        $o .= '<tr><td>' . $rang . ($rang === 1 ? 'er' : 'e') . ' choix</td><td><span class="np-num">' . ($v['numero'] ? (int)$v['numero'] : '—') . '</span></td>'
            . '<td>' . $h($v['titre']) . '</td><td><span class="badge ' . $cls . '">' . $h($lib) . '</span></td></tr>';
    }
    return $o . '</tbody></table>';
}

/**
 * Liste des groupes : un clic sur un groupe ouvre ses projets (un seul groupe ouvert à la fois).
 * $groupes : lignes avec id, nom, projet_titre, projet_numero, membres ; $ouvert : id du groupe ouvert à l'arrivée.
 */
function np_groupes_html(array $groupes, array $voeux, int $ouvert = 0): string {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    usort($groupes, fn($a, $b) => strnatcasecmp($a['nom'], $b['nom']));
    $o = '<style>.np-num{display:inline-flex;align-items:center;justify-content:center;min-width:36px;height:36px;padding:0 8px;border-radius:18px;background:var(--blue-main);color:#fff;font-weight:700}'
        . '.np-groupe{border:1px solid var(--border);border-radius:10px;margin-bottom:8px;background:var(--surface)}.np-groupe[open]{border-color:var(--blue-main)}'
        . '.np-groupe summary{display:flex;flex-wrap:wrap;gap:12px;align-items:center;padding:13px 16px;cursor:pointer;list-style:none;font-size:14px}.np-groupe summary::-webkit-details-marker{display:none}'
        . '.np-groupe summary::before{content:"";width:8px;height:8px;border-right:2px solid var(--text-muted);border-bottom:2px solid var(--text-muted);transform:rotate(-45deg)}.np-groupe[open] summary::before{transform:rotate(45deg)}'
        . '.np-groupe summary b{font-size:16px;min-width:52px}.np-groupe summary .np-fin{margin-left:auto}.np-corps{padding:0 16px 14px;overflow-x:auto}.np-membres,.np-vide{font-size:13px;color:var(--text-muted);margin-bottom:10px}</style>';
    foreach ($groupes as $g) {
        $liste = $voeux[$g['id']] ?? []; $m = $g['membres'];
        $moyenne = $m ? max(array_map(fn($x) => (float)$x['moyenne_bac'], $m)) : 0;
        $o .= '<details class="np-groupe" name="np-groupes" id="groupe-' . (int)$g['id'] . '"' . ((int)$g['id'] === $ouvert ? ' open' : '') . '><summary><b>' . $h($g['nom']) . '</b>'
            . '<span>' . $h($m ? nu_libelle($m[0]['niveau']) : '—') . '</span><span>Meilleure moyenne : ' . number_format($moyenne, 2, ',', ' ') . '</span>'
            . '<span class="np-fin badge ' . ($g['projet_titre'] ? 'badge-success' : ($liste ? 'badge-info' : 'badge-warning')) . '">'
            . $h($g['projet_titre'] ? 'Projet attribué : ' . np_titre($g['projet_numero'], $g['projet_titre']) : ($liste ? count($liste) . ' projet(s) choisi(s)' : 'Aucun choix')) . '</span></summary>'
            . '<div class="np-corps"><p class="np-membres">Membres : ' . $h(implode(', ', array_map(fn($x) => $x['prenom'] . ' ' . $x['nom'] . ' (' . $x['matricule'] . ')', $m))) . '</p>'
            . np_voeux_html($liste) . '</div></details>';
    }
    return $o;
}
