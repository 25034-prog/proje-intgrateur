<?php
// ============================================================
// config/nettoyage.php — Supprime les « traces » laissées par un compte supprimé
// (lignes qui pointent vers un étudiant, une équipe ou un utilisateur qui n'existe plus)
// et redonne un chef aux équipes qui ont perdu le leur.
// Appelé après chaque suppression d'utilisateur, et une première fois automatiquement.
// Ne crée et ne modifie aucune table : sans risque dans une transaction.
// ============================================================
function nettoyer_orphelins(PDO $db): int {
    $total = 0;
    $etudiant = [   // table => colonnes contenant un id d'étudiant
        'membres_equipe' => ['etudiant_id'], 'demandes_changement_equipe' => ['etudiant_id'],
        'demandes_echange_membres' => ['etudiant_demandeur_id', 'etudiant_receveur_id'],
        'demandes_integration_equipe' => ['expediteur_id', 'destinataire_id'],
        'destinataires_partenariat' => ['etudiant_id'], 'donnees_partenariat_notifs' => ['etudiant_id'],
        'etudiants_niveaux' => ['etudiant_id'], 'groupes_partenariat_membres' => ['etudiant_id'],
        'interets_partenariat' => ['etudiant_id'], 'soutenance_exclusions' => ['etudiant_id'],
        'notes_individuelles' => ['etudiant_id'], 'stages_hors_admin' => ['etudiant_id'],
        'stages_admin' => ['etudiant_id'], 'rapports_stage' => ['etudiant_id'],
    ];
    $utilisateur = ['notifications', 'preferences', 'historique_connexions', 'etudiants', 'enseignants', 'entreprises'];
    $sql = [];
    foreach ($etudiant as $t => $cols) foreach ($cols as $c)
        $sql[] = "DELETE x FROM `$t` x LEFT JOIN etudiants e ON e.id = x.`$c` WHERE x.`$c` IS NOT NULL AND e.id IS NULL";
    foreach ($utilisateur as $t)
        $sql[] = "DELETE x FROM `$t` x LEFT JOIN utilisateurs u ON u.id = x.utilisateur_id WHERE x.utilisateur_id IS NOT NULL AND u.id IS NULL";
    // membres d'équipes supprimées
    $sql[] = "DELETE m FROM membres_equipe m LEFT JOIN equipes q ON q.id = m.equipe_id WHERE q.id IS NULL";
    $sql[] = "DELETE d FROM demandes_integration_equipe d LEFT JOIN equipes q ON q.id = d.equipe_id WHERE q.id IS NULL";
    // co-encadrants : enseignant ou projet supprimé
    $sql[] = "DELETE c FROM projets_co_encadrants c LEFT JOIN enseignants e ON e.id = c.enseignant_id LEFT JOIN projets p ON p.id = c.projet_id WHERE e.id IS NULL OR p.id IS NULL";
    foreach ($sql as $s) {
        try { $total += $db->exec($s); } catch (Throwable $e) { /* table ou colonne absente : on passe */ }
    }
    // Équipe en cours devenue VIDE parce que son seul membre (le chef) a été supprimé : on la supprime
    $sql2 = ["DELETE q FROM equipes q LEFT JOIN etudiants e ON e.id = q.chef_equipe_id
              WHERE q.archivee = 0 AND q.chef_equipe_id IS NOT NULL AND e.id IS NULL
                AND NOT EXISTS (SELECT 1 FROM membres_equipe m WHERE m.equipe_id = q.id)",
             // équipe archivée (historique) vide : on la garde mais sans chef fantôme
             "UPDATE equipes q LEFT JOIN etudiants e ON e.id = q.chef_equipe_id SET q.chef_equipe_id = NULL
              WHERE q.chef_equipe_id IS NOT NULL AND e.id IS NULL",
             "DELETE d FROM demandes_integration_equipe d LEFT JOIN equipes q ON q.id = d.equipe_id WHERE q.id IS NULL"];
    foreach ($sql2 as $s2) { try { $total += $db->exec($s2); } catch (Throwable $e) {} }
    // Équipes dont le chef n'est plus membre : le plus ancien membre devient chef
    try {
        $q = $db->query("SELECT q.id FROM equipes q WHERE q.chef_equipe_id IS NULL
                         OR NOT EXISTS (SELECT 1 FROM membres_equipe m WHERE m.equipe_id = q.id AND m.etudiant_id = q.chef_equipe_id)");
        $nouveau = $db->prepare("SELECT etudiant_id FROM membres_equipe WHERE equipe_id = ? ORDER BY date_ajout ASC, id ASC LIMIT 1");
        $maj = $db->prepare("UPDATE equipes SET chef_equipe_id = ? WHERE id = ?");
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $eq) {
            $nouveau->execute([$eq]);
            if ($n = $nouveau->fetchColumn()) { $maj->execute([$n, $eq]); $total++; }
        }
    } catch (Throwable $e) {}
    return $total;
}

/** Premier nettoyage automatique (une seule fois) des traces déjà présentes dans la base. */
function nettoyage_initial(PDO $db): void {
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS config (cle VARCHAR(100) PRIMARY KEY, valeur VARCHAR(255) NOT NULL)");
        if ($db->query("SELECT COUNT(*) FROM config WHERE cle = 'nettoyage_orphelins_v1'")->fetchColumn()) return;
        $n = nettoyer_orphelins($db);
        $db->prepare("INSERT INTO config (cle, valeur) VALUES ('nettoyage_orphelins_v1', ?)")->execute([date('Y-m-d H:i:s') . " ($n lignes)"]);
    } catch (Throwable $e) {}
}
