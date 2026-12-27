<?php
require_once __DIR__ . '/_layout.php';
$db = part_guard();
require_once __DIR__ . '/../config/devlab.php';
dl_installer($db);
dp_notifier($db);
$uid = $_SESSION['user_id'];
$message = '';
$error = '';
$rouvrir = false;
$val = fn($k) => htmlspecialchars($_POST[$k] ?? '', ENT_QUOTES, 'UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ajouter') {
    $titre = trim($_POST['titre'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $domaine = trim($_POST['domaine'] ?? '');
    $organisation = trim($_POST['organisation'] ?? '');
    [$fiche, $err_fiche] = fd_lire_post($_POST);
    [$contact, $err_contact] = cp_lire_contact($_POST);
    $domaine = dm_classe($domaine) ?? '';
    if ($titre === '' || $description === '' || $organisation === '') {
        $error = "Veuillez remplir le titre, la description et le nom de votre organisation.";
    } elseif ($domaine === '') {
        $error = "Choisissez le domaine du projet dans la liste.";
    } elseif ($err_fiche !== '') {
        $error = $err_fiche;
    } elseif ($err_contact !== '') {
        $error = $err_contact;
    } else {
        $st = $db->prepare("INSERT INTO projets_partenariat
            (utilisateur_id, organisation, titre, description, besoin_metier, donnees_disponibles, confidentialite, conditions_donnees, date_acces_donnees, domaine, niveau, statut)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'en_attente')");
        $st->execute([$uid, $organisation, $titre, $description,
            $fiche['besoin_metier'], $fiche['donnees_disponibles'], $fiche['confidentialite'],
            $fiche['conditions_donnees'] ?: null, $fiche['date_acces_donnees'], $domaine, '']);
        $db->prepare("UPDATE projets_partenariat SET contact_nom = ?, contact_fonction = ?, contact_email = ?, contact_tel = ?, contact_autre = ? WHERE id = ?")
           ->execute([...array_values(array_map(fn($v) => $v !== '' ? $v : null, $contact)), (int)$db->lastInsertId()]);
        cp_completer_references($db);
        $message = "Projet proposé avec succès ! En attente de validation par l'administrateur.";
        // Prévenir les administrateurs (notification + e-mail)
        $notif = $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu, lien) VALUES (?, 'projet', 'Nouveau projet proposé', ?, 0, 'projets_partenariat.php')");
        foreach ($db->query("SELECT id FROM utilisateurs WHERE role = 'administrateur'")->fetchAll(PDO::FETCH_COLUMN) as $aid) {
            $notif->execute([$aid, $organisation . ' propose le projet « ' . $titre . ' » (' . $domaine . '). À analyser dans « Projets partenariat ».']);
        }
        // Accusé de réception au partenaire (notification + e-mail automatique)
        $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu, lien) VALUES (?, 'projet', ?, ?, 0, 'projets.php')")
           ->execute([$uid, 'Proposition reçue : ' . $titre,
               "Nous avons bien reçu votre proposition de projet « $titre ». Elle va être étudiée par l'équipe SupNum (faisabilité, maturité des données, durée). "
             . "Vous serez informé de la décision : projet retenu ou refusé. Vous pouvez suivre son état dans votre espace partenaire, rubrique « Mes projets »."]);
        require_once __DIR__ . '/../config/mailer.php';
        mail_traiter($db, 5, true);   // envoi immédiat (accusé de réception + alerte aux admins)
    }
    $rouvrir = $error !== '';   // en cas d'erreur, on rouvre le formulaire avec les valeurs saisies
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'supprimer') {
    $p = cp_projet($db, (int)($_POST['projet_id'] ?? 0));
    if (!$p || (int)$p['utilisateur_id'] !== (int)$uid) $error = "Projet introuvable.";
    elseif (in_array($p['statut'], ['approuve', 'termine'], true)) $error = "Ce projet est déjà proposé aux étudiants : il reste dans les archives. Contactez l'administration pour le supprimer.";
    else { cp_supprimer_projet($db, (int)$p['id']); $message = "Projet supprimé."; }
}

$st = $db->prepare("
    SELECT p.*,
      (SELECT COUNT(*) FROM interets_partenariat i WHERE i.projet_id = p.id AND i.interet = 'interesse') AS nb_interesses,
      (SELECT COUNT(*) FROM groupes_partenariat g WHERE g.projet_id = p.id) AS nb_groupes
    FROM projets_partenariat p WHERE p.utilisateur_id = ? ORDER BY p.date_proposition DESC");
$st->execute([$uid]);
$projets = $st->fetchAll();
$compte = $db->prepare("SELECT prenom, nom, email, telephone FROM utilisateurs WHERE id = ?");
$compte->execute([$uid]);
$compte = $compte->fetch();
$contact_defaut = ['contact_nom' => $_POST['contact_nom'] ?? trim($compte['prenom'] . ' ' . $compte['nom']), 'contact_email' => $_POST['contact_email'] ?? $compte['email'],
                   'contact_tel' => $_POST['contact_tel'] ?? $compte['telephone'], 'contact_fonction' => $_POST['contact_fonction'] ?? '', 'contact_autre' => $_POST['contact_autre'] ?? ''];

part_head('Mes projets', 'projets.php', '<button class="btn btn-green" onclick="openModal()"><i class="fas fa-plus"></i> Proposer un projet</button>');
?>
    <?= cp_css() ?>
    <div class="page-title">Mes projets</div>
    <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <div class="card">
      <div class="card-header">
        <span class="card-title">Liste de mes projets</span>
        <span class="badge badge-info"><?= count($projets) ?> projet(s)</span>
      </div>
      <div class="table-wrap">
        <table>
          <thead><tr><th>Projet</th><th>Entreprise</th><th>Domaine</th><th>Statut</th><th>Invitations acceptées</th><th>Équipes</th><th>Fin</th><th>Actions</th></tr></thead>
          <tbody>
          <?php foreach ($projets as $p):
              $cls = $p['statut'] === 'approuve' ? 'badge-success' : ($p['statut'] === 'rejete' ? 'badge-danger' : 'badge-warning'); ?>
            <tr>
              <td><a class="cp-lien" href="projet.php?id=<?= (int)$p['id'] ?>"><?= htmlspecialchars($p['reference']) ?></a><br><small style="color:var(--text-muted);"><?= htmlspecialchars($p['titre']) ?></small></td>
              <td><?= htmlspecialchars($p['organisation'] ?: '—') ?></td>
              <td><?= htmlspecialchars($p['domaine'] ?: '—') ?></td>
              <td><?php
                $lib = ['en_attente' => (sel_evalue($p) ? 'Retenu — invitations en cours' : 'En cours d\'analyse'), 'approuve' => 'Proposé aux étudiants', 'rejete' => 'Non retenu', 'termine' => 'Terminé'][$p['statut']] ?? $p['statut'];
                if ($p['statut'] === 'en_attente' && sel_evalue($p)) $cls = 'badge-info'; ?>
                <span class="badge <?= $cls ?>"><?= htmlspecialchars($lib) ?></span>
                <?php if (sel_resume($p)): ?><br><small style="color:var(--text-muted);"><?= htmlspecialchars(sel_resume($p)) ?></small><?php endif; ?></td>
              <td><?= (int)$p['nb_interesses'] ?></td>
              <td><?= (int)$p['nb_groupes'] ?></td>
              <td><?= cp_date($p['date_fin']) ?></td>
              <td><div style="display:flex;gap:6px;"><a class="btn btn-primary btn-sm" href="projet.php?id=<?= (int)$p['id'] ?>">Ouvrir</a>
                <?php if (!in_array($p['statut'], ['approuve', 'termine'], true)): ?><form method="POST" onsubmit="return confirm('Supprimer ce projet ?')"><input type="hidden" name="action" value="supprimer"><input type="hidden" name="projet_id" value="<?= (int)$p['id'] ?>"><button class="btn btn-danger btn-sm" type="submit" aria-label="Supprimer"><i class="fas fa-trash"></i></button></form><?php endif; ?></div></td>
            </tr>
          <?php endforeach; ?>
          <?php if (empty($projets)): ?>
            <tr><td colspan="8" style="text-align:center;padding:30px;color:var(--text-muted);">Aucun projet proposé</td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

<div class="modal" id="modal">
  <div class="modal-box">
    <div class="modal-header">
      <h3 class="modal-title"><i class="fas fa-plus-circle"></i> Proposer un projet</h3>
      <button class="modal-close" onclick="closeModal()">&times;</button>
    </div>
    <div class="modal-body">
      <form method="POST">
        <input type="hidden" name="action" value="ajouter">
        <div class="form-group"><label>Titre *</label><input type="text" name="titre" value="<?= $val('titre') ?>" required></div>
        <div class="form-group"><label>Description *</label><textarea name="description" rows="3" required><?= $val('description') ?></textarea></div>
        <div class="form-group"><label>Nom de votre organisation *</label><input type="text" name="organisation" value="<?= $val('organisation') ?>" required></div>
        <div class="form-group"><label>Domaine *</label><?= dm_select('domaine', $_POST['domaine'] ?? '') ?></div>

        <div style="font-weight:700;margin:16px 0 8px;padding-top:12px;border-top:1px solid var(--border);"><i class="fas fa-address-card"></i> Point focal du projet</div>
        <div class="cp-form" style="margin-bottom:14px;"><?= cp_champs_contact($contact_defaut) ?></div>

        <div style="font-weight:700;margin:16px 0 8px;padding-top:12px;border-top:1px solid var(--border);"><i class="fas fa-clipboard-list"></i> Fiche de demande</div>
        <div class="form-group"><label>Besoin métier *</label>
          <textarea name="besoin_metier" rows="3" required placeholder="Quel problème concret voulez-vous résoudre ? Ex : réduire le temps d'attente aux urgences en prévoyant l'affluence."><?= $val('besoin_metier') ?></textarea></div>
        <div class="form-group"><label>Données disponibles *</label>
          <textarea name="donnees_disponibles" rows="3" required placeholder="Nature, format et volume. Ex : fichier Excel des admissions 2022-2025, environ 80 000 lignes. Écrivez « aucune » s'il n'y en a pas."><?= $val('donnees_disponibles') ?></textarea></div>
        <div class="form-group"><label>Confidentialité / RGPD *</label>
          <select name="confidentialite" id="confidentialite" required>
            <option value="">Choisir le niveau…</option>
            <?php foreach (fd_niveaux() as $k => [$lib, $cls]): ?>
              <option value="<?= $k ?>" <?= ($_POST['confidentialite'] ?? '') === $k ? 'selected' : '' ?>><?= htmlspecialchars($lib) ?></option>
            <?php endforeach; ?>
          </select></div>
        <div class="form-group"><label id="labelConditions">Conditions d'utilisation des données</label>
          <textarea name="conditions_donnees" id="conditions_donnees" rows="2" placeholder="Ex : données anonymisées, utilisation uniquement dans les locaux de SupNum, accord de confidentialité à signer."><?= $val('conditions_donnees') ?></textarea></div>
        <div class="form-group"><label>Date d'accès aux données *</label>
          <input type="date" name="date_acces_donnees" value="<?= $val('date_acces_donnees') ?>" required>
          <small style="font-size:11px;color:var(--text-muted);">Date à partir de laquelle les étudiants pourront recevoir les données.</small></div>
        <button type="submit" class="btn btn-green" style="width:100%;"><i class="fas fa-paper-plane"></i> Proposer le projet</button>
      </form>
    </div>
  </div>
</div>
<?php part_foot("
function openModal(){document.getElementById('modal').classList.add('show');}
function closeModal(){document.getElementById('modal').classList.remove('show');}
document.getElementById('modal').addEventListener('click',function(e){if(e.target===this)closeModal();});
(function(){var c=document.getElementById('confidentialite'),t=document.getElementById('conditions_donnees'),l=document.getElementById('labelConditions');
function maj(){var o=(c.value==='confidentielles'||c.value==='personnelles');t.required=o;l.textContent=\"Conditions d'utilisation des données\"+(o?' *':'');}
c.addEventListener('change',maj);maj();})();
" . ($rouvrir ? "openModal();" : "")); ?>
