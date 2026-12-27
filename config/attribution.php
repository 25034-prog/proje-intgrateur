<?php
/**
 * Règles d'attribution des projets.
 *  - Moyenne de référence d'un étudiant : la moyenne enregistrée (bac en S2, moyenne du semestre précédent ensuite).
 *  - Pour chaque groupe (≥ 6 membres) on parcourt TOUS les membres : la meilleure moyenne du groupe
 *    sert à départager les groupes (le chef reste le créateur du groupe). Les groupes sont comparés entre eux par cette meilleure moyenne.
 *  - Si deux groupes ont la même meilleure moyenne, on passe à la suivante : on compare la 2e meilleure
 *    moyenne, puis la 3e, etc. Si tout est identique, le groupe créé en premier passe devant.
 */
function attr_ref_sql(string $a = 'e'): string {
    return "COALESCE($a.moyenne_bac, 0)";
}

/** Retourne les groupes éligibles, classés du meilleur au moins bon, (le chef, lui, n'est jamais modifié). */
function attr_classer_groupes(PDO $db): array {
    $equipes = $db->query("SELECT id, nom, chef_equipe_id FROM equipes WHERE archivee = 0")->fetchAll();
    $lignes = $db->query("
        SELECT me.equipe_id, e.id AS etudiant_id, " . attr_ref_sql('e') . " AS ref
        FROM membres_equipe me
        JOIN etudiants e ON e.id = me.etudiant_id
        ORDER BY me.equipe_id, ref DESC, e.id ASC
    ")->fetchAll();

    $par_equipe = [];
    foreach ($lignes as $l) {
        $par_equipe[$l['equipe_id']][] = ['id' => (int)$l['etudiant_id'], 'ref' => (float)$l['ref']];
    }

    $groupes = [];
    foreach ($equipes as $eq) {
        $membres = $par_equipe[$eq['id']] ?? [];
        if (count($membres) < 6) continue;               // groupe incomplet : non éligible
        $groupes[] = [
            'equipe_id'      => (int)$eq['id'],
            'nom'            => $eq['nom'],
            'chef_equipe_id' => (int)$eq['chef_equipe_id'],   // le chef = créateur du groupe (jamais modifié)
            'moyenne_chef'   => $membres[0]['ref'],      // meilleure moyenne du groupe : sert seulement à départager les groupes
            'moyennes'       => array_column($membres, 'ref'),
            'ancien_chef'    => $eq['chef_equipe_id'],
        ];
    }

    usort($groupes, function ($a, $b) {
        $n = min(count($a['moyennes']), count($b['moyennes']));
        for ($i = 0; $i < $n; $i++) {                    // égalité : on passe à la moyenne suivante
            if ($a['moyennes'][$i] != $b['moyennes'][$i]) {
                return $a['moyennes'][$i] < $b['moyennes'][$i] ? 1 : -1;
            }
        }
        return $a['equipe_id'] <=> $b['equipe_id'];      // égalité totale : groupe le plus ancien
    });

    return $groupes;
}
