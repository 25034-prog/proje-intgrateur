<?php
// Invitations, réponses des étudiants et équipe d'un projet partenaire
session_start();
require_once '../config/database.php';
if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') { header('Location: ../login.php'); exit; }
$db = getDB();
require_once '../config/devlab.php';
require_once '../config/page_admin.php';
dl_installer($db);
$id = (int)($_GET['id'] ?? 0);
$uid = (int)$_SESSION['user_id'];
$p = dl_projet($db, $id);
if (!$p) { http_response_code(404); exit('Projet introuvable.'); }
$h = 'cp_h';

// ---------- Actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ok = ''; $err = '';
    $act = $_POST['action'] ?? '';
    $gid = (int)($_POST['groupe_id'] ?? 0);
    $groupe = array_values(array_filter(ep_groupes_projet($db, $id), fn($g) => (int)$g['id'] === $gid))[0] ?? null;
    $enc = (int)($_POST['enseignant_id'] ?? 0);
    if ($enc && !in_array($enc, array_map(fn($e) => (int)$e['id'], ep_enseignants($db)), true)) $enc = 0;
    $prevenir_enc = function (?int $enseignant, string $titre, string $texte) use ($db) {
        foreach (suivi_encadrants_uid($db, ['type' => 'partenaire', 'enseignant_id' => $enseignant]) as $u) suivi_notifier($db, [$u => 'projets_partenaires.php'], $titre, $texte);
    };

    if ($act === 'inviter') {
        [$n, $err] = iv_inviter($db, $p, $_POST);
        if ($n) {
            $ok = "✅ Invitation envoyée à $n étudiant" . ($n > 1 ? 's' : '') . '.';
            cp_journal($db, $id, "Invitation envoyée à $n étudiant(s) (" . mb_strtolower(iv_types()[$_POST['type_partenariat']][0]) . ').');
            if ($p['statut'] !== 'approuve') suivi_notifier($db, [(int)$p['utilisateur_id'] => 'projet.php?id=' . $id], 'Projet validé', 'Votre projet « ' . $p['titre'] . ' » est proposé aux étudiants.');
        }
    } elseif ($act === 'relancer') {
        $n = iv_relancer($db, $p);
        $ok = $n ? "✅ Rappel envoyé à $n étudiant" . ($n > 1 ? 's' : '') . '.' : "Aucun rappel à envoyer : tous les étudiants sans réponse ont déjà reçu un rappel aujourd'hui.";
    } elseif ($act === 'retirer_invitation') {
        $err = iv_retirer($db, $id, (int)($_POST['etudiant_id'] ?? 0));
        if ($err === '') $ok = "Invitation retirée.";
    } elseif ($act === 'creer_equipe') {
        $ids = array_map('intval', (array)($_POST['membres'] ?? []));
        $membres = array_filter(iv_invites($db, $id), fn($e) => in_array((int)$e['id'], $ids, true) && $e['reponse'] === 'acceptee' && !$e['groupe_nom']);
        $nom = mb_substr(trim((string)($_POST['nom'] ?? '')), 0, 150);
        if ($p['statut'] !== 'approuve') $err = "Envoyez d'abord les invitations.";
        elseif (!$membres) $err = "Cochez au moins un étudiant qui a accepté l'invitation.";
        elseif ($nom === '') $err = "Donnez un nom à l'équipe.";
        elseif (!$enc) $err = "Choisissez l'encadrant : l'équipe est créée une fois l'encadrant affecté.";
        elseif (!$p['date_fin']) [, $err] = cp_changer_dates($db, $p, (string)($_POST['date_debut'] ?? ''), (string)($_POST['date_fin'] ?? ''));
        if ($err === '') {
            $db->prepare("INSERT INTO groupes_partenariat (projet_id, nom, enseignant_id, date_encadrant) VALUES (?, ?, ?, NOW())")->execute([$id, $nom, $enc]);
            $gid = (int)$db->lastInsertId();
            $ins = $db->prepare("INSERT INTO groupes_partenariat_membres (groupe_id, etudiant_id) VALUES (?, ?)");
            foreach ($membres as $m) {
                $ins->execute([$gid, $m['id']]);
                iv_notifier($db, (int)$m['utilisateur_id'], 'Équipe partenaire créée', 'Vous faites partie de l\'équipe « ' . $nom . ' » du projet partenaire « ' . $p['titre'] . ' ».');
            }
            $prevenir_enc($enc, 'Nouvelle équipe à encadrer', 'Vous encadrez l\'équipe « ' . $nom . ' » du projet partenaire « ' . $p['titre'] . ' ».');
            suivi_notifier($db, [(int)$p['utilisateur_id'] => 'projet.php?id=' . $id], 'Équipe créée', 'L\'équipe « ' . $nom . ' » est créée pour votre projet « ' . $p['titre'] . ' ».');
            cp_journal($db, $id, 'Équipe « ' . $nom . ' » créée avec ' . count($membres) . ' étudiant(s) : ' . implode(', ', array_map(fn($m) => $m['prenom'] . ' ' . $m['nom'] . ' (' . $m['matricule'] . ')', $membres)) . '.');
            $ok = "✅ Équipe « $nom » créée avec " . count($membres) . " étudiant(s).";
            if ($al = ep_alerte_taille(count($membres), (int)$p['nb_requis'])) $ok .= " ⚠ $al";
        }
    } elseif (!$groupe) {
        $err = "Équipe introuvable.";
    } elseif ($act === 'encadrant') {
        if (!$enc) $err = "Choisissez un encadrant.";
        elseif ($enc !== (int)$groupe['enseignant_id']) {
            $db->prepare("UPDATE groupes_partenariat SET enseignant_id = ?, date_encadrant = NOW() WHERE id = ?")->execute([$enc, $gid]);
            $prevenir_enc($enc, 'Nouvelle équipe à encadrer', 'Vous encadrez l\'équipe « ' . $groupe['nom'] . ' » du projet partenaire « ' . $p['titre'] . ' ».');
            if ($groupe['enseignant_id']) $prevenir_enc((int)$groupe['enseignant_id'], 'Encadrement retiré', 'Vous n\'encadrez plus l\'équipe « ' . $groupe['nom'] . ' » (projet « ' . $p['titre'] . ' »).');
            cp_journal($db, $id, 'Encadrant de l\'équipe « ' . $groupe['nom'] . ' » changé.');
        }
        if ($err === '') $ok = "✅ Encadrant enregistré.";
    } elseif ($act === 'retirer_membre') {
        $db->prepare("DELETE FROM groupes_partenariat_membres WHERE groupe_id = ? AND etudiant_id = ?")->execute([$gid, (int)($_POST['etudiant_id'] ?? 0)]);
        $ok = "Étudiant retiré de l'équipe.";
        if ($al = ep_alerte_taille(count($groupe['membres']) - 1, (int)$p['nb_requis'])) $ok .= " ⚠ $al";
    } elseif ($act === 'supprimer_equipe') {
        $db->prepare("DELETE FROM groupes_partenariat_membres WHERE groupe_id = ?")->execute([$gid]);
        $db->prepare("DELETE FROM groupes_partenariat WHERE id = ?")->execute([$gid]);
        cp_journal($db, $id, 'Équipe « ' . $groupe['nom'] . ' » supprimée.');
        $ok = "Équipe supprimée : ses étudiants redeviennent disponibles.";
    } elseif ($act === 'cloturer') {
        if (ev_cloturer($db, $gid, $uid, trim((string)($_POST['bilan'] ?? '')))) { $ok = "✅ Équipe clôturée : les attestations sont disponibles."; cp_journal($db, $id, 'Équipe « ' . $groupe['nom'] . ' » clôturée.'); }
        else $err = "Cette équipe est déjà clôturée.";
    } elseif ($act === 'rouvrir') {
        ev_rouvrir($db, $gid); $ok = "Équipe rouverte."; cp_journal($db, $id, 'Équipe « ' . $groupe['nom'] . ' » rouverte.');
    } else $err = "Action inconnue.";
    $_SESSION['cp_flash'] = [$ok, $err];
    header('Location: equipe_projet.php?id=' . $id . (in_array($act, ['inviter', 'relancer', 'retirer_invitation'], true) || $err ? '' : '#equipes'));
    exit;
}

// ---------- Affichage ----------
[$message, $error] = cp_flash();
$invites = iv_invites($db, $id);
$compte = array_count_values(array_column($invites, 'reponse')) + ['acceptee' => 0, 'attente' => 0, 'refusee' => 0];
$libres = array_filter($invites, fn($e) => $e['reponse'] === 'acceptee' && !$e['groupe_nom']);
$groupes = ep_groupes_projet($db, $id);
$enseignants = ep_enseignants($db);
$peut_inviter = $p['statut'] === 'approuve' || ($p['etape'] === 'retenu');
$nom_defaut = $p['titre'] . ($groupes ? ' — équipe ' . (count($groupes) + 1) : '');
pa_debut('Invitations et équipe', 'projets_partenariat.php', 'Projets partenariat', cp_css());
?>
<div style="display:flex;gap:8px;margin-bottom:14px;flex-wrap:wrap;">
    <a href="projets_partenariat.php" class="btn btn-primary btn-sm">Projets partenariat</a>
    <a href="fiche_projet.php?id=<?= $id ?>" class="btn btn-primary btn-sm">Carte du projet</a>
</div>
<?php if ($message): ?><div class="alert alert-success"><?= $h($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-error"><?= $h($error) ?></div><?php endif; ?>
<?= cp_entete($p) ?>

<div class="card">
    <div class="card-header"><span class="card-title">1. Inviter des étudiants</span><span class="badge badge-info"><?= $h(sel_equipe($p) ?: 'équipe non précisée') ?></span></div>
    <?php if (!$peut_inviter): ?><p class="cp-vide">Étudiez d'abord le projet et retenez-le dans <a class="cp-lien" href="projets_partenariat.php">Projets partenariat</a>.</p>
    <?php elseif ($invites): ?><details><summary style="cursor:pointer;font-weight:600;">Inviter d'autres étudiants</summary><div style="margin-top:12px;"><?= iv_formulaire($db, $p) ?></div></details>
    <?php else: ?><?= iv_formulaire($db, $p) ?><?php endif; ?>
</div>

<?php if ($invites): ?>
<div class="card">
    <div class="card-header"><span class="card-title">2. Réponses des étudiants</span>
        <?php if ($compte['attente']): ?><form method="POST"><input type="hidden" name="action" value="relancer"><button class="btn btn-primary btn-sm" type="submit">Rappeler les étudiants sans réponse</button></form><?php endif; ?></div>
    <div class="se-ligne" id="filtreReponses">
        <?php foreach (['' => ['Toutes', count($invites)], 'acceptee' => ['Acceptées', $compte['acceptee']], 'attente' => ['Sans réponse', $compte['attente']], 'refusee' => ['Refusées', $compte['refusee']]] as $k => [$l, $n]): ?>
            <button type="button" class="tab-btn<?= $k === '' ? ' active' : '' ?>" data-r="<?= $k ?>"><?= $l ?> (<?= $n ?>)</button>
        <?php endforeach; ?>
    </div>
    <div class="se-cadre"><table class="tri" id="reponses">
        <thead><tr><th class="no-tri" aria-label="Choisir"></th><th>Matricule</th><th>Étudiant</th><th>Niveau</th><th>Filière</th><th>Moyenne prise en compte</th><th>Réponse</th><th>Date de réponse</th><th>Équipe</th><th class="no-tri"></th></tr></thead>
        <tbody>
        <?php foreach ($invites as $e): [$rl, $rc] = iv_reponses()[$e['reponse']]; ?>
            <tr data-r="<?= $e['reponse'] ?>">
                <td><?php if ($e['reponse'] === 'acceptee' && !$e['groupe_nom']): ?><input type="checkbox" name="membres[]" value="<?= (int)$e['id'] ?>" form="creerEquipe" aria-label="<?= $h($e['prenom'] . ' ' . $e['nom'] . ' ' . $e['matricule']) ?>"><?php endif; ?></td>
                <td><?= $h($e['matricule']) ?></td><td><b><?= $h($e['prenom'] . ' ' . $e['nom']) ?></b></td>
                <td data-v="<?= $e['niveau'] === 'M2' ? 9 : (int)substr($e['niveau'], 1) ?>"><?= $h(nu_libelle($e['niveau'])) ?></td><td><?= $h($e['filiere'] ?: '—') ?></td>
                <td data-v="<?= (float)$e['moyenne_bac'] ?>"><?= mr_html($e) ?></td>
                <td><span class="badge <?= $rc ?>"><?= $rl ?></span></td>
                <td data-v="<?= $h($e['date_reponse']) ?>"><?= cp_date($e['date_reponse']) ?></td>
                <td><?= $h($e['groupe_nom'] ?: '—') ?></td>
                <td><?php if (!$e['groupe_nom']): ?><form method="POST" onsubmit="return confirm('Retirer cette invitation ?')"><input type="hidden" name="action" value="retirer_invitation"><input type="hidden" name="etudiant_id" value="<?= (int)$e['id'] ?>"><button class="btn btn-danger btn-sm" type="submit">Retirer</button></form><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>

<div class="card" id="equipes">
    <div class="card-header"><span class="card-title">3. Créer l'équipe</span></div>
    <?php if (!$libres): ?><p class="cp-vide">L'équipe se crée avec les étudiants qui ont accepté l'invitation. Aucun n'est disponible pour le moment.</p>
    <?php else: ?>
    <form method="POST" id="creerEquipe" class="cp-form">
        <input type="hidden" name="action" value="creer_equipe">
        <p style="font-size:13px;"><b id="nbMembres"></b> Cochez les étudiants dans le tableau des réponses.</p>
        <div class="cp-ligne">
            <label>Nom de l'équipe *<input type="text" name="nom" required maxlength="150" value="<?= $h($nom_defaut) ?>"></label>
            <label>Encadrant *<?= str_replace(['<select ', '— Aucun encadrant —'], ['<select required ', 'Choisir…'], ep_select_encadrant($enseignants)) ?></label>
        </div>
        <?php if (!$p['date_fin']): ?><div class="cp-ligne">
            <label>Début du projet *<input type="date" name="date_debut" required value="<?= $h($p['date_debut']) ?>"></label>
            <label>Fin du projet *<input type="date" name="date_fin" required></label>
        </div><?php endif; ?>
        <div><button type="submit" class="btn btn-green">Créer l'équipe</button></div>
    </form>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php foreach ($groupes as $g): ?>
<div class="card">
    <div class="card-header"><span class="card-title"><?= $h($g['nom']) ?></span><span class="cp-badges"><?= ep_badge_taille(count($g['membres']), (int)$p['nb_requis']) ?> <?= $g['date_cloture'] ? '<span class="badge badge-success">Clôturée le ' . cp_date($g['date_cloture']) . '</span>' : '' ?></span></div>
    <form method="POST" class="se-ligne">
        <input type="hidden" name="action" value="encadrant"><input type="hidden" name="groupe_id" value="<?= (int)$g['id'] ?>">
        <span>Encadrant : <b><?= $h(trim($g['enc_prenom'] . ' ' . $g['enc_nom']) ?: 'aucun') ?></b></span>
        <?= ep_select_encadrant($enseignants, $g['enseignant_id']) ?>
        <button type="submit" class="btn btn-green btn-sm">Enregistrer</button>
    </form>
    <div class="table-wrap"><table class="cp-table"><thead><tr><th>Matricule</th><th>Étudiant</th><th>Niveau</th><th></th></tr></thead><tbody>
        <?php foreach ($g['membres'] as $m): ?><tr><td><?= $h($m['matricule']) ?></td><td><b><?= $h($m['prenom'] . ' ' . $m['nom']) ?></b></td><td><?= $h(nu_libelle($m['niveau'])) ?></td><td>
            <?php if ($g['date_cloture']): ?><a class="cp-lien" target="_blank" href="../attestation_devlab.php?groupe=<?= (int)$g['id'] ?>&etudiant=<?= (int)$m['id'] ?>">Attestation</a>
            <?php else: ?><form method="POST" onsubmit="return confirm('Retirer cet étudiant de l\'équipe ?')"><input type="hidden" name="action" value="retirer_membre"><input type="hidden" name="groupe_id" value="<?= (int)$g['id'] ?>"><input type="hidden" name="etudiant_id" value="<?= (int)$m['id'] ?>"><button class="btn btn-danger btn-sm" type="submit">Retirer</button></form><?php endif; ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <form method="POST" class="se-ligne">
        <input type="hidden" name="groupe_id" value="<?= (int)$g['id'] ?>">
        <?php if ($g['date_cloture']): ?><button type="submit" name="action" value="rouvrir" class="btn btn-primary btn-sm" onclick="return confirm('Rouvrir cette équipe ? Les attestations ne seront plus disponibles.')">Rouvrir</button>
        <?php else: ?>
            <input type="text" class="se-q" name="bilan" placeholder="Appréciation (facultatif, écrite sur l'attestation)" aria-label="Appréciation">
            <button type="submit" name="action" value="cloturer" class="btn btn-primary btn-sm" onclick="return confirm('Clôturer cette équipe et délivrer les attestations ?')">Clôturer l'équipe</button>
            <button type="submit" name="action" value="supprimer_equipe" class="btn btn-danger btn-sm" onclick="return confirm('Supprimer cette équipe ?')">Supprimer l'équipe</button>
        <?php endif; ?>
    </form>
</div>
<?php endforeach; ?>
<?php pa_fin(se_script() . ($peut_inviter ? iv_script() : '') . <<<'HTML'
<script>
(function(){
  var barre=document.getElementById('filtreReponses');
  if(!barre)return;
  barre.querySelectorAll('button').forEach(function(b){b.addEventListener('click',function(){
    barre.querySelectorAll('button').forEach(function(x){x.classList.toggle('active',x===b);});
    document.querySelectorAll('#reponses tbody tr').forEach(function(r){r.hidden=b.dataset.r!==''&&r.dataset.r!==b.dataset.r;});
  });});
  var nb=document.getElementById('nbMembres');
  if(!nb)return;
  function compter(){var n=document.querySelectorAll('input[form=creerEquipe]:checked').length;nb.textContent=n?n+(n>1?' étudiants cochés.':' étudiant coché.'):'Aucun étudiant coché.';}
  document.getElementById('reponses').addEventListener('change',compter);compter();
})();
</script>
HTML);
