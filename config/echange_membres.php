<?php
/**
 * Échange d'étudiants entre deux groupes (ex. un étudiant de G1 contre un étudiant de G2).
 *  - avant la date de clôture : le chef de l'autre groupe accepte ou refuse, l'échange est alors immédiat ;
 *  - après la date de clôture : l'autre chef accepte, puis l'administrateur doit approuver.
 * Statuts : en_attente (attend l'autre chef) · acceptee (échange fait) · attente_admin · approuvee · refusee · rejetee · annulee
 */
function em_installer(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS demandes_echange_membres (
        id INT AUTO_INCREMENT PRIMARY KEY,
        equipe_demandeur_id INT NOT NULL,
        equipe_receveur_id INT NOT NULL,
        etudiant_demandeur_id INT NOT NULL,
        etudiant_receveur_id INT NOT NULL,
        statut VARCHAR(20) NOT NULL DEFAULT 'en_attente',
        date_demande TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
        date_reponse TIMESTAMP NULL DEFAULT NULL,
        date_decision_admin TIMESTAMP NULL DEFAULT NULL,
        KEY (equipe_demandeur_id), KEY (equipe_receveur_id)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
}

function em_statut_label(string $s): array {
    return [
        'en_attente'   => ['En attente de l\'autre chef', 'badge-warning'],
        'acceptee'     => ['Échange effectué', 'badge-success'],
        'attente_admin'=> ['En attente de l\'administrateur', 'badge-info'],
        'approuvee'    => ['Approuvé par l\'administrateur', 'badge-success'],
        'refusee'      => ['Refusé par l\'autre chef', 'badge-danger'],
        'rejetee'      => ['Refusé par l\'administrateur', 'badge-danger'],
        'annulee'      => ['Annulé', 'badge-danger'],
    ][$s] ?? [$s, 'badge-info'];
}

function em_notifier(PDO $db, $utilisateur_id, string $titre, string $message, string $lien = 'equipe.php'): void {
    if (!$utilisateur_id) return;
    $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu, lien) VALUES (?, 'equipe', ?, ?, 0, ?)")
       ->execute([$utilisateur_id, $titre, $message, $lien]);
}

function em_notifier_admins(PDO $db, string $titre, string $message): void {
    foreach ($db->query("SELECT id FROM utilisateurs WHERE role = 'administrateur'")->fetchAll(PDO::FETCH_COLUMN) as $aid)
        em_notifier($db, $aid, $titre, $message, 'echanges_membres.php');
}

function em_user_etudiant(PDO $db, $etudiant_id) {
    $s = $db->prepare("SELECT utilisateur_id FROM etudiants WHERE id = ?");
    $s->execute([$etudiant_id]);
    return $s->fetchColumn();
}

function em_user_chef(PDO $db, $equipe_id) {
    $s = $db->prepare("SELECT et.utilisateur_id FROM equipes e JOIN etudiants et ON et.id = e.chef_equipe_id WHERE e.id = ?");
    $s->execute([$equipe_id]);
    return $s->fetchColumn();
}

function em_nom_etudiant(PDO $db, $etudiant_id): string {
    $s = $db->prepare("SELECT u.prenom, u.nom, et.matricule FROM etudiants et JOIN utilisateurs u ON u.id = et.utilisateur_id WHERE et.id = ?");
    $s->execute([$etudiant_id]);
    $r = $s->fetch();
    return $r ? trim($r['prenom'] . ' ' . $r['nom']) . ' (' . $r['matricule'] . ')' : '—';
}

function em_nom_equipe(PDO $db, $equipe_id): string {
    $s = $db->prepare("SELECT nom FROM equipes WHERE id = ?");
    $s->execute([$equipe_id]);
    return (string)$s->fetchColumn();
}

/** Le chef est le créateur du groupe et ne change pas : on ne répare que le cas d'un chef absent. */
function em_maj_chef(PDO $db, $equipe_id): void {
    $s = $db->prepare("SELECT COUNT(*) FROM equipes e JOIN membres_equipe me ON me.etudiant_id = e.chef_equipe_id AND me.equipe_id = e.id WHERE e.id = ?");
    $s->execute([$equipe_id]);
    if ($s->fetchColumn()) return;
    $s = $db->prepare("SELECT etudiant_id FROM membres_equipe WHERE equipe_id = ? ORDER BY date_ajout ASC, id ASC LIMIT 1");
    $s->execute([$equipe_id]);
    if ($c = $s->fetchColumn()) $db->prepare("UPDATE equipes SET chef_equipe_id = ? WHERE id = ?")->execute([$c, $equipe_id]);
}

/** Effectue l'échange. Retourne [true,''] ou [false,'raison']. */
function em_executer(PDO $db, array $d): array {
    $v = $db->prepare("SELECT COUNT(*) FROM membres_equipe WHERE equipe_id = ? AND etudiant_id = ?");
    $v->execute([$d['equipe_demandeur_id'], $d['etudiant_demandeur_id']]);
    $a = $v->fetchColumn();
    $v->execute([$d['equipe_receveur_id'], $d['etudiant_receveur_id']]);
    $b = $v->fetchColumn();
    if (!$a || !$b) return [false, "Un des deux étudiants a changé de groupe entre-temps : l'échange n'est plus possible."];
    $u = $db->prepare("UPDATE membres_equipe SET equipe_id = ? WHERE equipe_id = ? AND etudiant_id = ?");
    $u->execute([$d['equipe_receveur_id'], $d['equipe_demandeur_id'], $d['etudiant_demandeur_id']]);
    $u->execute([$d['equipe_demandeur_id'], $d['equipe_receveur_id'], $d['etudiant_receveur_id']]);
    em_maj_chef($db, $d['equipe_demandeur_id']);
    em_maj_chef($db, $d['equipe_receveur_id']);
    // les invitations en attente des deux étudiants n'ont plus de sens
    return [true, ''];
}

/** Prévient les deux étudiants et les deux chefs que l'échange a eu lieu. */
function em_notifier_fin(PDO $db, array $d, string $qui): void {
    $a = em_nom_etudiant($db, $d['etudiant_demandeur_id']); $b = em_nom_etudiant($db, $d['etudiant_receveur_id']);
    $ga = em_nom_equipe($db, $d['equipe_demandeur_id']);    $gb = em_nom_equipe($db, $d['equipe_receveur_id']);
    $msg = "Échange effectué ($qui) : $a passe de $ga à $gb, et $b passe de $gb à $ga.";
    foreach ([em_user_etudiant($db, $d['etudiant_demandeur_id']), em_user_etudiant($db, $d['etudiant_receveur_id']),
              em_user_chef($db, $d['equipe_demandeur_id']), em_user_chef($db, $d['equipe_receveur_id'])] as $uid)
        em_notifier($db, $uid, 'Échange de membres', $msg);
}
