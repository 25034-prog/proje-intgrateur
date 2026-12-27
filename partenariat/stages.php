<?php
require_once __DIR__ . '/_layout.php';
$db = part_guard();
require_once __DIR__ . '/../config/offres_stage.php';
require_once __DIR__ . '/../config/niveau_utilisateur.php';
require_once __DIR__ . '/../config/equipe_partenariat.php';
require_once __DIR__ . '/../config/evaluation.php';
ep_installer($db); ev_installer($db); os_installer($db);
$uid = (int)$_SESSION['user_id'];
$message = ''; $error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'proposer') {
    [$n, $error] = os_proposer($db, $uid, (int)($_POST['groupe_id'] ?? 0), $_POST['etudiants'] ?? [], $_POST['sujet'] ?? '', $_POST['date_debut'] ?? '', $_POST['date_fin'] ?? '');
    if ($n) $message = "✅ $n offre(s) de stage envoyée(s). Les étudiants vont répondre, puis SupNum validera.";
}
if (isset($_GET['annuler'])) {
    $message = os_annuler($db, (int)$_GET['annuler'], $uid) ? "Offre annulée." : '';
}

// Groupes de mes projets, avec leurs membres
$st = $db->prepare("SELECT g.id, g.nom, g.date_cloture, p.id AS projet_id, p.titre FROM groupes_partenariat g JOIN projets_partenariat p ON p.id = g.projet_id WHERE p.utilisateur_id = ? ORDER BY p.titre, g.nom");
$st->execute([$uid]);
$groupes = $st->fetchAll(PDO::FETCH_ASSOC);
$qm = $db->prepare("SELECT e.id, e.matricule, e.niveau, u.nom, u.prenom FROM groupes_partenariat_membres m JOIN etudiants e ON e.id = m.etudiant_id JOIN utilisateurs u ON u.id = e.utilisateur_id WHERE m.groupe_id = ? ORDER BY u.nom");
$offres = os_liste($db, 'o.partenaire_uid = ?', [$uid]);
$offre_active = [];   // [projet_id][etudiant_id] => offre en cours
foreach ($offres as $o) if (in_array($o['statut'], ['proposee', 'acceptee', 'validee'], true)) $offre_active[$o['projet_id']][$o['etudiant_id']] = $o;

part_head('Offres de stage', 'stages.php');
?>
    <div class="page-title">Proposer des stages aux étudiants de mes projets</div>
    <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <p style="font-size:13px;color:var(--text-muted);margin-bottom:14px;">
        À la suite d'un projet, vous pouvez proposer un stage aux étudiants qui ont travaillé avec vous.
        L'étudiant accepte ou refuse, puis SupNum valide le stage. Vous signerez ensuite la convention de stage dans « Conventions de stage ».
    </p>

    <?php if (!$groupes): ?><div class="card" style="text-align:center;color:var(--text-muted);padding:30px;">Aucune équipe n'a encore travaillé sur vos projets.</div><?php endif; ?>
    <?php foreach ($groupes as $g): $qm->execute([$g['id']]); $membres = $qm->fetchAll(PDO::FETCH_ASSOC); ?>
    <div class="card">
        <div class="card-header"><span class="card-title"><?= htmlspecialchars($g['titre']) ?> — <?= htmlspecialchars($g['nom']) ?></span>
            <?= $g['date_cloture'] ? '<span class="badge badge-success">Projet terminé</span>' : '<span class="badge badge-info">Projet en cours</span>' ?></div>
        <form method="POST">
            <input type="hidden" name="action" value="proposer"><input type="hidden" name="groupe_id" value="<?= (int)$g['id'] ?>">
            <div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:10px;">
            <?php foreach ($membres as $m): $oa = $offre_active[$g['projet_id']][$m['id']] ?? null; ?>
                <label style="display:flex;gap:6px;align-items:center;border:1px solid var(--border);border-radius:10px;padding:6px 10px;font-size:13px;<?= $oa ? 'opacity:.75;' : '' ?>">
                    <input type="checkbox" name="etudiants[]" value="<?= (int)$m['id'] ?>" <?= $oa ? 'disabled' : '' ?>>
                    <?= htmlspecialchars($m['prenom'] . ' ' . $m['nom']) ?> <small style="color:var(--text-muted);"><?= htmlspecialchars($m['matricule']) ?> · <?= htmlspecialchars(nu_libelle($m['niveau'])) ?></small>
                    <?= $oa ? os_badge($oa['statut']) : '' ?>
                </label>
            <?php endforeach; ?>
            </div>
            <div class="form-group"><label>Sujet / missions du stage *</label><textarea name="sujet" rows="2" required placeholder="Ex : Mettre en production l'application développée pendant le projet."></textarea></div>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;">
                <div class="form-group"><label>Début prévu</label><input type="date" name="date_debut"></div>
                <div class="form-group"><label>Fin prévue</label><input type="date" name="date_fin"></div>
            </div>
            <button type="submit" class="btn btn-green btn-sm"><i class="fas fa-briefcase"></i> Proposer le stage aux étudiants cochés</button>
        </form>
    </div>
    <?php endforeach; ?>

    <?php if ($offres): ?>
    <div class="card">
        <div class="card-header"><span class="card-title">Mes offres de stage</span><span class="badge badge-info"><?= count($offres) ?></span></div>
        <div class="table-wrap"><table>
            <thead><tr><th>Étudiant</th><th>Projet</th><th>Sujet</th><th>Période</th><th>Statut</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($offres as $o): ?>
                <tr><td><strong><?= htmlspecialchars($o['etu_prenom'] . ' ' . $o['etu_nom']) ?></strong><br><small><?= htmlspecialchars($o['matricule']) ?></small></td>
                    <td><?= htmlspecialchars($o['titre']) ?></td><td style="font-size:12px;"><?= nl2br(htmlspecialchars($o['sujet'])) ?></td>
                    <td style="font-size:12px;"><?= $o['date_debut'] ? date('d/m/Y', strtotime($o['date_debut'])) : '?' ?> → <?= $o['date_fin'] ? date('d/m/Y', strtotime($o['date_fin'])) : '?' ?></td>
                    <td><?= os_badge($o['statut']) ?><?= $o['motif'] ? '<br><small>' . htmlspecialchars($o['motif']) . '</small>' : '' ?></td>
                    <td><?php if (in_array($o['statut'], ['proposee', 'acceptee'], true)): ?><a href="?annuler=<?= (int)$o['id'] ?>" class="btn btn-danger btn-sm" onclick="return confirm('Annuler cette offre ?')">Annuler</a><?php endif; ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </div>
    <?php endif; ?>
<?php part_foot(); ?>
