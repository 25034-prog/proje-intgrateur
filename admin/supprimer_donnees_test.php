<?php
// ============================================================
// admin/supprimer_donnees_test.php — Supprimer les données de test importées (donnees_test.sql ou fichiers CSV)
// Sont supprimés : les comptes 91001@exemple.test à 95xxx@exemple.test et enseignant1 à enseignant10@exemple.test,
//   leurs projets, leurs groupes et tout ce qui en dépend.
// Ne sont jamais supprimés : les autres comptes, leurs projets et les groupes qui ont au moins un membre réel.
// Une fois le nettoyage fait, ce fichier peut être effacé.
// ============================================================
session_start();
require_once '../config/database.php';
if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') { header('Location: ../login.php'); exit; }
$db = getDB();
require_once '../config/page_admin.php';
require_once '../config/nettoyage.php';
if (empty($_SESSION['dt_jeton'])) $_SESSION['dt_jeton'] = bin2hex(random_bytes(16));

/** Vrai si la table et la colonne existent dans cette base (certaines tables ne sont créées qu'à la première utilisation). */
function dt_existe(PDO $db, string $table, string $colonne): bool {
    static $cols = null;
    if ($cols === null) {
        $cols = [];
        foreach ($db->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()")->fetchAll(PDO::FETCH_NUM) as [$t, $c]) $cols[strtolower($t)][strtolower($c)] = true;
    }
    return isset($cols[$table][$colonne]);
}
/** Première colonne d'une requête, en entiers. */
function dt_ids(PDO $db, string $sql): array { return array_map('intval', $db->query($sql)->fetchAll(PDO::FETCH_COLUMN)); }
function dt_in(array $ids): string { return $ids ? implode(',', $ids) : '0'; }

/** Identifiants de tout ce qui fait partie des données de test. */
function dt_reperer(PDO $db): array {
    $r = [];
    $r['comptes'] = dt_ids($db, "SELECT id FROM utilisateurs WHERE (role = 'etudiant' AND email REGEXP '^9[1-5][0-9][0-9][0-9]@exemple[.]test$')
                                 OR (role = 'enseignant' AND email REGEXP '^enseignant([1-9]|10)@exemple[.]test$')");
    $u = dt_in($r['comptes']);
    $r['etudiants'] = dt_ids($db, "SELECT id FROM etudiants WHERE utilisateur_id IN ($u)");
    $r['enseignants'] = dt_ids($db, "SELECT id FROM enseignants WHERE utilisateur_id IN ($u)");
    $e = dt_in($r['etudiants']);
    $r['projets'] = dt_ids($db, "SELECT id FROM projets WHERE enseignant_id IN (" . dt_in($r['enseignants']) . ")");
    // groupe de test : il a des membres et tous sont des étudiants de test (ou il est vide et son chef est un étudiant de test)
    $r['equipes'] = dt_ids($db, "SELECT q.id FROM equipes q LEFT JOIN membres_equipe m ON m.equipe_id = q.id GROUP BY q.id, q.chef_equipe_id
                                 HAVING (COUNT(m.id) > 0 AND SUM(m.etudiant_id NOT IN ($e)) = 0) OR (COUNT(m.id) = 0 AND q.chef_equipe_id IN ($e))");
    $r['groupes'] = dt_existe($db, 'groupes_partenariat_membres', 'groupe_id')
        ? dt_ids($db, "SELECT groupe_id FROM groupes_partenariat_membres GROUP BY groupe_id HAVING SUM(etudiant_id NOT IN ($e)) = 0") : [];
    $r['stages'] = dt_existe($db, 'stages_admin', 'etudiant_id') ? dt_ids($db, "SELECT id FROM stages_admin WHERE etudiant_id IN ($e)") : [];
    $r['stages_hors'] = dt_existe($db, 'stages_hors_admin', 'etudiant_id') ? dt_ids($db, "SELECT id FROM stages_hors_admin WHERE etudiant_id IN ($e)") : [];
    return $r;
}

/** Supprime les données repérées. Les comptes partent en dernier : si la page est interrompue, il suffit de recommencer. */
function dt_supprimer(PDO $db, array $r): void {
    $suppr = function (string $table, array $colonnes, array $ids, string $condition = '') use ($db) {
        if (!$ids) return;
        foreach ($colonnes as $c) if (dt_existe($db, $table, $c)) $db->exec("DELETE FROM `$table` WHERE `$c` IN (" . dt_in($ids) . ")$condition");
    };
    $detacher = function (string $table, string $colonne, array $ids) use ($db) {
        if ($ids && dt_existe($db, $table, $colonne)) $db->exec("UPDATE `$table` SET `$colonne` = NULL WHERE `$colonne` IN (" . dt_in($ids) . ")");
    };
    $fichiers = function (string $table, string $condition, string $dossier) use ($db) {
        if (!dt_existe($db, $table, 'fichier')) return;
        foreach ($db->query("SELECT fichier FROM `$table` WHERE $condition")->fetchAll(PDO::FETCH_COLUMN) as $f) if ((string)$f !== '') @unlink(__DIR__ . "/../uploads/$dossier/" . basename($f));
    };
    $q = dt_in($r['equipes']); $g = dt_in($r['groupes']);
    if (dt_existe($db, 'suivi_livrables', 'fichier')) $fichiers('suivi_livrables', "(type_equipe = 'interne' AND equipe_id IN ($q)) OR (type_equipe = 'partenaire' AND equipe_id IN ($g))", 'livrables');
    $fichiers('rapports_projet', "equipe_id IN ($q)", 'rapports_projets');

    // Suivi, notes, soutenances et demandes des groupes de test
    foreach (['suivi_alertes', 'suivi_fiches', 'suivi_jalons', 'suivi_livrables', 'suivi_messages', 'suivi_reunions'] as $t) {
        $suppr($t, ['equipe_id'], $r['equipes'], " AND type_equipe = 'interne'");
        $suppr($t, ['equipe_id'], $r['groupes'], " AND type_equipe = 'partenaire'");
    }
    foreach (['avancement_projets', 'demandes_integration_equipe', 'demandes_modification_projet', 'demandes_projet', 'historique_changements_projets', 'invitations_equipe_etudiant',
              'jury_groupes', 'notes_groupes', 'notes_individuelles', 'rapports_projet', 'soutenance_creneaux', 'soutenance_exclusions', 'soutenance_pret', 'soutenances', 'membres_equipe'] as $t) $suppr($t, ['equipe_id'], $r['equipes']);
    $suppr('demandes_changement_equipe', ['ancienne_equipe_id', 'nouvelle_equipe_id'], $r['equipes']);
    foreach (['demandes_echange_membres', 'demandes_echange_projets'] as $t) $suppr($t, ['equipe_demandeur_id', 'equipe_receveur_id'], $r['equipes']);
    $suppr('offres_stage_partenaires', ['groupe_id'], $r['groupes']);
    $suppr('groupes_partenariat', ['id'], $r['groupes']);
    $suppr('equipes', ['id'], $r['equipes']);

    // Projets de test : un groupe réel qui en avait un le perd, mais le groupe reste
    $detacher('equipes', 'projet_id', $r['projets']);
    $suppr('demandes_projet', ['projet_id'], $r['projets']);
    $suppr('demandes_echange_projets', ['projet_demandeur_id', 'projet_receveur_id'], $r['projets']);
    foreach (['demandes_modification_projet', 'historique_changements_projets'] as $t) $suppr($t, ['ancien_projet_id', 'nouveau_projet_id'], $r['projets']);
    $suppr('projets_co_encadrants', ['projet_id'], $r['projets']);
    $suppr('projets', ['id'], $r['projets']);

    // Stages des étudiants de test
    foreach (['conventions_stage', 'demandes_encadrement', 'jury_stage_stages', 'notes_jury_stage', 'notes_stage', 'rapports_stage'] as $t) $suppr($t, ['stage_admin_id'], $r['stages']);
    foreach (['notes_stage', 'publications_stages', 'rapports_stage'] as $t) $suppr($t, ['stage_hors_admin_id'], $r['stages_hors']);
    $suppr('stages_admin', ['id'], $r['stages']);
    $suppr('stages_hors_admin', ['id'], $r['stages_hors']);

    // Traces des étudiants, des enseignants et des comptes de test
    foreach (['demandes_changement_equipe', 'demandes_projet', 'destinataires_partenariat', 'donnees_partenariat_notifs', 'etudiants_niveaux', 'groupes_partenariat_membres', 'interets_partenariat',
              'membres_equipe', 'notes_individuelles', 'offres_stage_partenaires', 'rapports_stage', 'soutenance_exclusions'] as $t) $suppr($t, ['etudiant_id'], $r['etudiants']);
    $suppr('demandes_echange_membres', ['etudiant_demandeur_id', 'etudiant_receveur_id'], $r['etudiants']);
    foreach (['demandes_integration_equipe', 'invitations_equipe_etudiant'] as $t) $suppr($t, ['expediteur_id', 'destinataire_id'], $r['etudiants']);
    foreach (['groupes_partenariat', 'stages_admin'] as $t) $detacher($t, 'enseignant_id', $r['enseignants']);
    foreach (['avancement_projets', 'demandes_encadrement', 'jury_groupes', 'jury_membres', 'jury_stage_membres', 'notes_groupes', 'notes_individuelles', 'notes_jury_stage', 'projets_co_encadrants', 'soutenance_pret'] as $t) $suppr($t, ['enseignant_id'], $r['enseignants']);
    if (dt_existe($db, 'mail_file', 'destinataire') && $r['comptes']) $db->exec("DELETE f FROM mail_file f JOIN utilisateurs u ON u.email = f.destinataire WHERE u.id IN (" . dt_in($r['comptes']) . ")");
    foreach (['documents', 'historique_connexions', 'notifications', 'preferences'] as $t) $suppr($t, ['utilisateur_id'], $r['comptes']);
    $suppr('messages', ['expediteur_id', 'destinataire_id'], $r['comptes']);
    $suppr('suivi_messages', ['auteur_id'], $r['comptes']);
    $suppr('etudiants', ['id'], $r['etudiants']);
    $suppr('enseignants', ['id'], $r['enseignants']);
    $suppr('utilisateurs', ['id'], $r['comptes']);
    nettoyer_orphelins($db);   // redonne un chef aux groupes réels dont le chef était un compte de test
}

$r = dt_reperer($db);
$message = ''; $error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['dt_jeton'], (string)($_POST['jeton'] ?? ''))) $error = "La page a expiré. Recommencez.";
    elseif (empty($_POST['sauvegarde'])) $error = "Cochez la case qui confirme que vous avez une sauvegarde.";
    elseif (!$r['comptes']) $error = "Il n'y a plus de données de test dans la base.";
    else {
        dt_supprimer($db, $r);
        $message = "✅ Données de test supprimées : " . count($r['etudiants']) . " étudiants, " . count($r['enseignants']) . " enseignants, " . count($r['projets']) . " projets, " . count($r['equipes']) . " groupes.";
        $r = dt_reperer($db);
    }
}
$restants = $db->query("SELECT email, role FROM utilisateurs WHERE id NOT IN (" . dt_in($r['comptes']) . ") ORDER BY role, email LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
pa_debut('Supprimer les données de test', '');
?>
<div class="page-title">Supprimer les données de test</div>
<?php if ($message): ?><div class="alert alert-success"><?= $h($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-error"><?= $h($error) ?></div><?php endif; ?>

<div class="card">
    <div class="card-header"><span class="card-title">Ce qui sera supprimé</span></div>
    <?php if (!$r['comptes']): ?>
        <p>Il n'y a aucune donnée de test dans la base.</p>
    <?php else: ?>
    <table style="max-width:560px;margin-bottom:16px;"><tbody>
        <?php foreach (['etudiants' => 'Étudiants de test (91xxx à 95xxx@exemple.test)', 'enseignants' => 'Enseignants de test (enseignant1 à 10@exemple.test)', 'projets' => 'Projets de ces enseignants',
                        'equipes' => 'Groupes formés seulement d\'étudiants de test', 'groupes' => 'Équipes partenaires formées seulement d\'étudiants de test'] as $k => $lib): ?>
        <tr><td><?= $h($lib) ?></td><td style="text-align:right;"><b><?= count($r[$k]) ?></b></td></tr>
        <?php endforeach; ?>
    </tbody></table>
    <p style="margin-bottom:14px;">Leurs choix de projets, notes, stages, messages et notifications sont supprimés aussi. <b>Cette action ne peut pas être annulée.</b></p>
    <form method="POST" onsubmit="return confirm('Supprimer définitivement les données de test ?')">
        <input type="hidden" name="jeton" value="<?= $h($_SESSION['dt_jeton']) ?>">
        <label style="display:flex;gap:8px;align-items:center;margin-bottom:14px;"><input type="checkbox" name="sauvegarde" value="1" required> J'ai une sauvegarde de la base (phpMyAdmin → Exporter)</label>
        <button type="submit" class="btn btn-danger">Supprimer les données de test</button>
    </form>
    <?php endif; ?>
</div>

<div class="card">
    <div class="card-header"><span class="card-title"><?= $r['comptes'] ? 'Comptes qui ne seront pas touchés' : 'Comptes présents dans la base' ?></span><span class="badge badge-info"><?= count($restants) ?></span></div>
    <div class="table-wrap"><table><thead><tr><th>E-mail</th><th>Rôle</th></tr></thead><tbody>
        <?php foreach ($restants as $x): ?><tr><td><?= $h($x['email']) ?></td><td><?= $h($x['role']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
</div>
<?php pa_fin();
