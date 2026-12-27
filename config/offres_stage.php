<?php
// ============================================================
// config/offres_stage.php — Étape 7 DevLab : suites des projets partenaires -> stages
//  1. Le PARTENAIRE propose un stage à des étudiants choisis de son équipe projet.
//  2. L'ÉTUDIANT accepte ou refuse.
//  3. L'ADMIN valide : un vrai stage est créé dans le circuit habituel (stages_admin),
//     lié au compte du partenaire (fiche « entreprise » créée automatiquement si besoin),
//     puis encadrant, convention de stage (signée par le partenaire dans son espace), rapport, jury…
//  4. Statistiques : taux de conversion projet -> stage par organisation.
// ============================================================

function os_installer(PDO $db): void {
    static $fait = false;
    if ($fait) return;
    $fait = true;
    $db->exec("CREATE TABLE IF NOT EXISTS offres_stage_partenaires (
        id INT AUTO_INCREMENT PRIMARY KEY,
        projet_id INT NOT NULL,           -- projets_partenariat.id
        groupe_id INT NOT NULL,           -- groupes_partenariat.id
        etudiant_id INT NOT NULL,
        partenaire_uid INT NOT NULL,      -- utilisateurs.id du partenaire
        sujet TEXT NOT NULL,
        date_debut DATE NULL, date_fin DATE NULL,
        statut VARCHAR(20) NOT NULL DEFAULT 'proposee',   -- proposee | acceptee | refusee | validee | rejetee | annulee
        motif VARCHAR(255) NULL,
        stage_admin_id INT NULL,
        date_offre DATETIME DEFAULT CURRENT_TIMESTAMP,
        date_reponse DATETIME NULL, date_validation DATETIME NULL,
        KEY idx_etu (etudiant_id), KEY idx_proj (projet_id)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
}

function os_statuts(): array {
    return [
        'proposee' => ['Proposée à l\'étudiant', 'badge-info'],
        'acceptee' => ['Acceptée — à valider par SupNum', 'badge-warning'],
        'refusee'  => ['Refusée par l\'étudiant', 'badge-danger'],
        'validee'  => ['Stage créé', 'badge-success'],
        'rejetee'  => ['Non validée par SupNum', 'badge-danger'],
        'annulee'  => ['Annulée', 'badge-danger'],
    ];
}
function os_badge(string $s): string {
    [$l, $c] = os_statuts()[$s] ?? [$s, 'badge-info'];
    return '<span class="badge ' . $c . '">' . htmlspecialchars($l) . '</span>';
}
/** Type de stage déduit du niveau (S1–S4 -> S4, S5–S6 -> S6), comme dans etudiant/stages.php. */
function os_type_stage(string $niveau): string {
    // SupNum n'a que deux stages : S4 (jusqu'au S4) et S6 (à partir du S5)
    return (int)substr($niveau, 1) >= 5 ? 'S6' : 'S4';
}
function os_notifier(PDO $db, ?int $uid, string $titre, string $msg, string $lien): void {
    if (!$uid) return;
    $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu, lien) VALUES (?, 'stage', ?, ?, 0, ?)")->execute([$uid, $titre, $msg, $lien]);
}
function os_notifier_admins(PDO $db, string $titre, string $msg): void {
    foreach ($db->query("SELECT id FROM utilisateurs WHERE role = 'administrateur'")->fetchAll(PDO::FETCH_COLUMN) as $a) os_notifier($db, (int)$a, $titre, $msg, 'offres_partenaires.php');
}

/** Offres avec infos complètes. $where / $params : filtre SQL optionnel sur o.* */
function os_liste(PDO $db, string $where = '1', array $params = []): array {
    $st = $db->prepare("SELECT o.*, p.titre, p.organisation, g.nom AS groupe, e.matricule, e.niveau, e.utilisateur_id AS etu_uid,
                               ue.nom AS etu_nom, ue.prenom AS etu_prenom, up.nom AS part_nom, up.prenom AS part_prenom
                        FROM offres_stage_partenaires o
                        JOIN projets_partenariat p ON p.id = o.projet_id
                        LEFT JOIN groupes_partenariat g ON g.id = o.groupe_id
                        JOIN etudiants e ON e.id = o.etudiant_id JOIN utilisateurs ue ON ue.id = e.utilisateur_id
                        LEFT JOIN utilisateurs up ON up.id = o.partenaire_uid
                        WHERE $where ORDER BY o.date_offre DESC");
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** L'étudiant a-t-il déjà un stage validé ? */
function os_a_un_stage(PDO $db, int $etudiant_id): bool {
    try {
        $st = $db->prepare("SELECT 1 FROM stages_admin WHERE etudiant_id = ? AND statut = 'valide' LIMIT 1");
        $st->execute([$etudiant_id]);
        return (bool)$st->fetchColumn();
    } catch (Exception $e) { return false; }
}

// ---------------------------------------------------------------- 1. le partenaire propose
function os_proposer(PDO $db, int $partenaire_uid, int $groupe_id, array $etudiants, string $sujet, string $debut, string $fin): array {
    $st = $db->prepare("SELECT g.id, g.projet_id, p.titre, p.organisation FROM groupes_partenariat g JOIN projets_partenariat p ON p.id = g.projet_id WHERE g.id = ? AND p.utilisateur_id = ?");
    $st->execute([$groupe_id, $partenaire_uid]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if (!$g) return [0, "Groupe introuvable."];
    $sujet = trim($sujet);
    if (mb_strlen($sujet) < 5) return [0, "Décrivez le sujet ou les missions du stage."];
    foreach ([$debut, $fin] as $d) if ($d !== '' && !DateTime::createFromFormat('Y-m-d', $d)) return [0, "Dates invalides."];
    if ($debut !== '' && $fin !== '' && $fin < $debut) return [0, "La date de fin doit être après la date de début."];
    $membre = $db->prepare("SELECT e.utilisateur_id FROM groupes_partenariat_membres m JOIN etudiants e ON e.id = m.etudiant_id WHERE m.groupe_id = ? AND m.etudiant_id = ?");
    $deja = $db->prepare("SELECT 1 FROM offres_stage_partenaires WHERE projet_id = ? AND etudiant_id = ? AND statut IN ('proposee','acceptee','validee')");
    $ins = $db->prepare("INSERT INTO offres_stage_partenaires (projet_id, groupe_id, etudiant_id, partenaire_uid, sujet, date_debut, date_fin) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $n = 0;
    foreach (array_unique(array_map('intval', $etudiants)) as $eid) {
        $membre->execute([$groupe_id, $eid]);
        $uid = $membre->fetchColumn();
        if (!$uid) continue;
        $deja->execute([$g['projet_id'], $eid]);
        if ($deja->fetchColumn()) continue;
        $ins->execute([$g['projet_id'], $groupe_id, $eid, $partenaire_uid, $sujet, $debut ?: null, $fin ?: null]);
        os_notifier($db, (int)$uid, 'Offre de stage', ($g['organisation'] ?: 'Une organisation partenaire') . ' vous propose un stage à la suite du projet « ' . $g['titre'] . ' ». Répondez dans « Offres des partenaires ».', 'offres_partenaires.php');
        $n++;
    }
    if (!$n) return [0, "Aucun étudiant sélectionné (ou une offre est déjà en cours pour eux)."];
    os_notifier_admins($db, 'Offre de stage partenaire', ($g['organisation'] ?: 'Un partenaire') . " propose $n stage(s) à la suite du projet « " . $g['titre'] . " ».");
    return [$n, ''];
}
function os_annuler(PDO $db, int $offre_id, int $partenaire_uid): bool {
    $st = $db->prepare("UPDATE offres_stage_partenaires SET statut = 'annulee', date_reponse = NOW() WHERE id = ? AND partenaire_uid = ? AND statut IN ('proposee','acceptee')");
    $st->execute([$offre_id, $partenaire_uid]);
    return $st->rowCount() > 0;
}

// ---------------------------------------------------------------- 2. l'étudiant répond
function os_repondre(PDO $db, int $offre_id, int $etudiant_id, bool $accepte): string {
    $o = os_liste($db, 'o.id = ? AND o.etudiant_id = ?', [$offre_id, $etudiant_id])[0] ?? null;
    if (!$o || $o['statut'] !== 'proposee') return "Offre introuvable ou déjà traitée.";
    if ($accepte && os_a_un_stage($db, $etudiant_id)) return "Vous avez déjà un stage validé : vous ne pouvez pas accepter une deuxième offre.";
    $db->prepare("UPDATE offres_stage_partenaires SET statut = ?, date_reponse = NOW() WHERE id = ?")->execute([$accepte ? 'acceptee' : 'refusee', $offre_id]);
    $nom = $o['etu_prenom'] . ' ' . $o['etu_nom'] . ' (' . $o['matricule'] . ')';
    os_notifier($db, (int)$o['partenaire_uid'], $accepte ? 'Offre de stage acceptée' : 'Offre de stage refusée',
        "$nom a " . ($accepte ? 'accepté' : 'refusé') . " votre offre de stage (projet « " . $o['titre'] . " »)." . ($accepte ? ' SupNum va valider le stage.' : ''), 'stages.php');
    if ($accepte) os_notifier_admins($db, 'Stage partenaire à valider', "$nom a accepté le stage proposé par " . ($o['organisation'] ?: 'le partenaire') . '.');
    return '';
}

// ---------------------------------------------------------------- 3. l'admin valide -> vrai stage
/** Fiche « entreprise » liée au compte du partenaire (créée si besoin) : permet la convention de stage. */
function os_entreprise_partenaire(PDO $db, int $partenaire_uid, string $organisation): int {
    $st = $db->prepare("SELECT id FROM entreprises WHERE utilisateur_id = ? LIMIT 1");
    $st->execute([$partenaire_uid]);
    if ($id = $st->fetchColumn()) return (int)$id;
    $u = $db->prepare("SELECT nom, prenom, email, telephone FROM utilisateurs WHERE id = ?");
    $u->execute([$partenaire_uid]);
    $u = $u->fetch(PDO::FETCH_ASSOC) ?: [];
    $db->prepare("INSERT INTO entreprises (utilisateur_id, nom_entreprise, domaine, responsable, telephone, email) VALUES (?, ?, 'Partenaire', ?, ?, ?)")
       ->execute([$partenaire_uid, $organisation ?: trim(($u['prenom'] ?? '') . ' ' . ($u['nom'] ?? '')), trim(($u['prenom'] ?? '') . ' ' . ($u['nom'] ?? '')), $u['telephone'] ?? null, $u['email'] ?? null]);
    return (int)$db->lastInsertId();
}

function os_valider(PDO $db, int $offre_id, string $type_stage, string $debut, string $fin): string {
    $o = os_liste($db, 'o.id = ?', [$offre_id])[0] ?? null;
    if (!$o || $o['statut'] !== 'acceptee') return "Offre introuvable ou pas encore acceptée par l'étudiant.";
    if (!in_array($type_stage, ['S4', 'S6'], true)) return "Type de stage invalide.";
    if (os_a_un_stage($db, (int)$o['etudiant_id'])) return "Cet étudiant a déjà un stage validé.";
    $debut = $debut ?: $o['date_debut']; $fin = $fin ?: $o['date_fin'];
    $db->beginTransaction();
    try {
        $ent = os_entreprise_partenaire($db, (int)$o['partenaire_uid'], (string)$o['organisation']);
        $db->prepare("INSERT INTO stages_admin (etudiant_id, entreprise_id, type_stage, description, matricule, statut, date_debut, date_fin, enseignant_id)
                      VALUES (?, ?, ?, ?, ?, 'valide', ?, ?, NULL)")
           ->execute([$o['etudiant_id'], $ent, $type_stage, 'Stage partenaire — suite du projet « ' . $o['titre'] . ' » : ' . $o['sujet'], $o['matricule'], $debut ?: null, $fin ?: null]);
        $sid = (int)$db->lastInsertId();
        $db->prepare("UPDATE offres_stage_partenaires SET statut = 'validee', stage_admin_id = ?, date_validation = NOW(), date_debut = ?, date_fin = ? WHERE id = ?")
           ->execute([$sid, $debut ?: null, $fin ?: null, $offre_id]);
        // Les autres offres en cours pour cet étudiant deviennent sans objet
        $db->prepare("UPDATE offres_stage_partenaires SET statut = 'annulee', motif = 'Stage obtenu ailleurs' WHERE etudiant_id = ? AND id <> ? AND statut IN ('proposee','acceptee')")->execute([$o['etudiant_id'], $offre_id]);
        $db->commit();
    } catch (Exception $e) {
        $db->rollBack();
        return "Erreur : " . msg_erreur($e);
    }
    os_notifier($db, (int)$o['etu_uid'], 'Votre stage est validé', 'Votre stage chez ' . ($o['organisation'] ?: 'le partenaire') . ' est validé. Retrouvez-le dans la page Stages.', 'stages.php');
    os_notifier($db, (int)$o['partenaire_uid'], 'Stage validé par SupNum', 'Le stage de ' . $o['etu_prenom'] . ' ' . $o['etu_nom'] . ' (' . $o['matricule'] . ') est validé. La convention de stage vous sera proposée à la signature.', 'conventions_stage.php');
    return '';
}
function os_rejeter(PDO $db, int $offre_id, string $motif): string {
    $o = os_liste($db, 'o.id = ?', [$offre_id])[0] ?? null;
    if (!$o || !in_array($o['statut'], ['proposee', 'acceptee'], true)) return "Offre introuvable ou déjà traitée.";
    $db->prepare("UPDATE offres_stage_partenaires SET statut = 'rejetee', motif = ?, date_validation = NOW() WHERE id = ?")->execute([$motif ?: null, $offre_id]);
    $txt = 'Le stage de ' . $o['etu_prenom'] . ' ' . $o['etu_nom'] . ' (' . $o['matricule'] . ') (projet « ' . $o['titre'] . ' ») n\'a pas été validé par SupNum.' . ($motif ? ' Motif : ' . $motif : '');
    os_notifier($db, (int)$o['etu_uid'], 'Offre de stage non validée', $txt, 'offres_partenaires.php');
    os_notifier($db, (int)$o['partenaire_uid'], 'Offre de stage non validée', $txt, 'stages.php');
    return '';
}

// ---------------------------------------------------------------- 4. statistiques
/** Par organisation : projets publiés, projets ayant donné au moins un stage, stages créés, taux. */
function os_stats(PDO $db): array {
    $rows = $db->query("SELECT COALESCE(NULLIF(p.organisation,''), CONCAT(u.prenom,' ',u.nom)) AS organisation,
                               COUNT(DISTINCT p.id) AS projets,
                               COUNT(DISTINCT CASE WHEN o.statut = 'validee' THEN p.id END) AS projets_stage,
                               COUNT(DISTINCT CASE WHEN o.statut = 'validee' THEN o.id END) AS stages,
                               COUNT(DISTINCT CASE WHEN o.statut IN ('proposee','acceptee','validee','refusee') THEN o.id END) AS offres
                        FROM projets_partenariat p JOIN utilisateurs u ON u.id = p.utilisateur_id
                        LEFT JOIN offres_stage_partenaires o ON o.projet_id = p.id
                        WHERE p.statut IN ('approuve','termine')
                        GROUP BY COALESCE(NULLIF(p.organisation,''), CONCAT(u.prenom,' ',u.nom)) ORDER BY stages DESC, projets DESC")->fetchAll(PDO::FETCH_ASSOC);
    $tot = ['organisation' => 'TOTAL', 'projets' => 0, 'projets_stage' => 0, 'stages' => 0, 'offres' => 0];
    foreach ($rows as &$r) {
        $r['taux'] = $r['projets'] ? round(100 * $r['projets_stage'] / $r['projets']) : 0;
        foreach (['projets', 'projets_stage', 'stages', 'offres'] as $k) $tot[$k] += (int)$r[$k];
    }
    unset($r);
    $tot['taux'] = $tot['projets'] ? round(100 * $tot['projets_stage'] / $tot['projets']) : 0;
    return [$rows, $tot];
}
