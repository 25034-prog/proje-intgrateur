<?php
require_once __DIR__ . '/_layout.php';
$db = part_guard();
require_once __DIR__ . '/../config/convention.php';
require_once __DIR__ . '/../config/signature_perso.php';
conv_installer($db);
$uid = (int)$_SESSION['user_id'];
$message = $_GET['msg'] ?? '';
$error = '';
$statuts = conv_statuts();
$fmt = fn($d) => date('d/m/Y', strtotime($d));

function conv_part_get(PDO $db, int $id, int $uid): ?array {
    $c = conv_get($db, $id);
    return ($c && (int)$c['org_uid'] === $uid) ? $c : null;
}
if (isset($_GET['telecharger'])) {
    $c = conv_part_get($db, (int)$_GET['telecharger'], $uid);
    if ($c) conv_telecharger($c);
    http_response_code(404); exit('Introuvable.');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'signer_elec') {
    $c = conv_part_get($db, (int)($_POST['id'] ?? 0), $uid);
    $error = $c ? conv_signer_part($db, $c, $_POST['nom_signataire'] ?? '', !empty($_POST['accepte']), $_FILES) : "Convention introuvable.";
    if ($error === '') { header('Location: conventions.php?msg=' . urlencode("✅ Merci ! Vous avez signé la convention. SUPNUM en est informé.")); exit; }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'signee') {
    $c = conv_part_get($db, (int)($_POST['id'] ?? 0), $uid);
    if (!$c) $error = "Convention introuvable.";
    elseif ($c['statut'] !== 'envoyee') $error = "Cette convention ne peut plus recevoir de document signé.";
    else {
        $error = conv_enregistrer_signe($db, (int)$c['id'], $_FILES['signe'] ?? []);
        if ($error === '') {
            conv_notifier_admins($db, 'Convention signée', "L'organisation « " . $c['organisation'] . " » a déposé la convention signée du projet « " . $c['titre'] . " ».");
            header('Location: conventions.php?msg=' . urlencode("✅ Merci ! Votre document signé a été transmis à SUPNUM.")); exit;
        }
    }
}
$q = $db->prepare("SELECT c.*, p.titre, p.organisation FROM conventions c JOIN projets_partenariat p ON p.id = c.projet_partenariat_id WHERE p.utilisateur_id = ? ORDER BY c.id DESC");
$q->execute([$uid]);
$conventions = $q->fetchAll();

part_head('Conventions', 'conventions.php');
?>
<style>
.cv-card { border:1.5px solid var(--border); border-left:5px solid #1a3a8f; border-radius:12px; padding:16px 18px; margin-top:14px; background:var(--surface); color:var(--text); }
.cv-head { display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:6px; }
.cv-steps { display:flex; gap:6px; margin:12px 0; flex-wrap:wrap; }
.cv-step { flex:1; min-width:90px; text-align:center; padding:7px 4px; border-radius:8px; font-size:12px; font-weight:700; background:var(--bg); border:1px solid var(--border); color:var(--text-muted); }
.cv-step.ok { background:#d1fae5; color:#065f46; border-color:#a7f3d0; } .cv-step.now { background:#1a3a8f; color:#fff; border-color:#1a3a8f; }
.cv-actions { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-top:10px; }
.cv-actions form { display:inline-flex; gap:6px; align-items:center; flex-wrap:wrap; }
.cv-actions input[type=file] { font-size:12px; max-width:230px; }
.cv-meta { font-size:12px; color:var(--text-muted); }
.cv-sign { background:var(--blue-light); border:1.5px solid var(--border); border-radius:12px; padding:14px 16px; margin-top:12px; width:100%; }
.cv-sign h4 { font-size:14px; margin-bottom:8px; color:var(--text); }
.cv-sign label.chk { display:flex; gap:8px; align-items:flex-start; font-size:13px; color:var(--text); margin-bottom:8px; }
.cv-sign input[type=text] { padding:8px 12px; border:1.5px solid var(--border); border-radius:8px; background:var(--surface); color:var(--text); font-family:inherit; min-width:240px; }
.cv-esign { display:inline-flex; align-items:center; gap:5px; background:#d1fae5; color:#065f46; border:1px solid #a7f3d0; border-radius:999px; padding:2px 10px; font-size:11px; font-weight:700; margin-top:6px; }
.cv-ou { font-size:12px; color:var(--text-muted); margin-top:10px; width:100%; }
.badge-purple { background:#ede9fe; color:#5b21b6; }
.cv-aide { background:var(--blue-light); border:1px solid var(--border); border-radius:12px; padding:12px 16px; font-size:13px; margin-bottom:6px; color:var(--text); }
</style>
    <div class="page-title">Conventions de partenariat</div>
    <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <div class="cv-aide"><strong>Comment ça marche ?</strong> 1) SUPNUM prépare la convention de votre projet. 2) Quand elle vous est envoyée, ouvrez-la et lisez-la. 3) Signez-la directement ici (signature électronique), ou, si vous préférez le papier, imprimez-la, signez-la et déposez le scan. SUPNUM l'archive ensuite.</div>

    <div class="card">
        <div class="card-header"><span class="card-title">Mes conventions</span></div>
        <?php if (empty($conventions)): ?>
            <p style="color:var(--text-muted);">Aucune convention pour le moment. Elle est préparée par SUPNUM une fois votre projet validé.</p>
        <?php endif; ?>
        <?php foreach ($conventions as $c): [$lib, $cls] = $statuts[$c['statut']]; ?>
        <div class="cv-card">
            <div class="cv-head">
                <div><strong><?= conv_ref((int)$c['id']) ?></strong> — <?= htmlspecialchars($c['titre']) ?><br>
                    <span class="cv-meta"><?= (int)$c['duree_semestres'] ?> semestre(s) · Référent : <?= htmlspecialchars($c['referent_nom']) ?></span></div>
                <span class="badge <?= $cls ?>"><?= $lib ?></span>
            </div>
            <div class="cv-steps"><?php $ordre = ['en_attente' => 0, 'envoyee' => 1, 'signee' => 2, 'archivee' => 3]; $i = $ordre[$c['statut']];
                foreach (['En préparation', 'À signer', 'Signée', 'Archivée'] as $k => $l): ?><div class="cv-step <?= $k < $i ? 'ok' : ($k === $i ? 'now' : '') ?>"><?= $l ?></div><?php endforeach; ?></div>
            <?php if (!empty($c['sig_admin_date'])): ?><span class="cv-esign"><i class="fas fa-check"></i> Signée par SUPNUM le <?= date('d/m/Y H:i', strtotime($c['sig_admin_date'])) ?></span><?php endif; ?>
            <?php if (!empty($c['sig_part_date'])): ?><span class="cv-esign"><i class="fas fa-check"></i> Vous l'avez signée le <?= date('d/m/Y H:i', strtotime($c['sig_part_date'])) ?></span><?php endif; ?>
            <div class="cv-meta"><?= $c['date_envoi'] ? 'Envoyée le ' . $fmt($c['date_envoi']) : 'En cours de préparation par SUPNUM' ?><?= $c['date_signature'] ? ' · signée le ' . $fmt($c['date_signature']) : '' ?></div>
            <div class="cv-actions">
                <?php if ($c['statut'] !== 'en_attente'): ?>
                    <a class="btn btn-primary btn-sm" href="convention_doc.php?id=<?= (int)$c['id'] ?>" target="_blank"><i class="fas fa-print"></i> Ouvrir / télécharger la convention</a>
                <?php endif; ?>
                <?php if (!empty($c['sig_part_date'])): ?>
                    <a class="btn btn-primary btn-sm" href="convention_doc.php?id=<?= (int)$c['id'] ?>&pdf=1" target="_blank"><i class="fas fa-file-pdf"></i> Télécharger le PDF final signé</a>
                <?php endif; ?>
                <?php if ($c['statut'] === 'envoyee' && !empty($c['sig_admin_date'])): ?>
                    <div class="cv-sign"><h4><i class="fas fa-signature"></i> Signer électroniquement</h4>
                        <form method="POST" enctype="multipart/form-data"><input type="hidden" name="action" value="signer_elec"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                            <label class="chk"><input type="checkbox" name="accepte" value="1" required> J'ai lu la convention et j'en accepte les termes.</label>
                            <input type="text" name="nom_signataire" required minlength="3" placeholder="Tapez votre nom complet" value="<?= htmlspecialchars(sp_nom_get($uid) ?: $c['referent_nom']) ?>">
                            <?= sp_bloc_form($uid, 'partenariat') ?>
                            <button class="btn btn-green btn-sm" type="submit"><i class="fas fa-pen-nib"></i> Signer la convention</button></form>
                        <div class="cv-ou">Vous préférez le papier ? Imprimez la convention, signez-la, puis déposez le scan :</div>
                        <form method="POST" enctype="multipart/form-data" style="margin-top:6px;"><input type="hidden" name="action" value="signee"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                            <input type="file" name="signe" accept=".pdf,.jpg,.jpeg,.png" required><button class="btn btn-primary btn-sm" type="submit"><i class="fas fa-upload"></i> Déposer le scan signé</button></form>
                    </div>
                <?php elseif ($c['statut'] === 'envoyee'): ?>
                    <form method="POST" enctype="multipart/form-data"><input type="hidden" name="action" value="signee"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                        <input type="file" name="signe" accept=".pdf,.jpg,.jpeg,.png" required><button class="btn btn-green btn-sm" type="submit"><i class="fas fa-upload"></i> Déposer le document signé</button></form>
                <?php endif; ?>
                <?php if ($c['fichier_signe']): ?>
                    <a class="btn btn-primary btn-sm" href="?telecharger=<?= (int)$c['id'] ?>"><i class="fas fa-download"></i> Mon document signé</a>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
<?php part_foot(); ?>
