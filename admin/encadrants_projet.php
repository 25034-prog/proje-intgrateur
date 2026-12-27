<?php
// ============================================================
// admin/encadrants_projet.php?id=… — Choisir l'encadrant principal et les co-encadrants d'un projet
// ============================================================
session_start();
require_once '../config/database.php';
if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') { header('Location: ../login.php'); exit; }
$db = getDB();
require_once '../config/page_admin.php';
require_once '../config/co_encadrants.php';
require_once '../config/numero_projet.php';
np_installer($db);
if (empty($_SESSION['ce_jeton'])) $_SESSION['ce_jeton'] = bin2hex(random_bytes(16));

$id = (int)($_GET['id'] ?? 0);
$st = $db->prepare("SELECT id, titre, numero, niveau, enseignant_id FROM projets WHERE id = ?");
$st->execute([$id]);
$projet = $st->fetch(PDO::FETCH_ASSOC);
if (!$projet) { header('Location: projets.php'); exit; }
$enseignants = ce_enseignants($db);
$message = ''; $error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $principal = (int)($_POST['principal'] ?? 0);
    if (!hash_equals($_SESSION['ce_jeton'], (string)($_POST['jeton'] ?? ''))) $error = "La page a expiré. Recommencez.";
    elseif (!isset($enseignants[$principal])) $error = "Choisissez l'encadrant principal.";
    else {
        $co = array_map('intval', array_filter((array)($_POST['co_encadrants'] ?? []), 'is_scalar'));
        if ($principal !== (int)$projet['enseignant_id']) {
            $deja_encadrant = in_array($principal, ce_ids($db, $id), true);
            $db->prepare("UPDATE projets SET enseignant_id = ? WHERE id = ?")->execute([$principal, $id]);
            if (!$deja_encadrant) ce_prevenir($db, $principal, $projet['titre']);
            $projet['enseignant_id'] = $principal;
        }
        ce_enregistrer($db, $id, $co);
        $message = "✅ Encadrants enregistrés.";
    }
}
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
pa_debut('Encadrants du projet', 'projets.php', '', '<style>
    .form-group { margin-bottom:16px; }
    .form-group > label { display:block; margin-bottom:6px; font-size:13px; font-weight:600; color:var(--text-sec); }
    .form-group > select, .form-group > input { width:100%; padding:10px 12px; border:1.5px solid var(--border); border-radius:var(--radius-sm); background:var(--bg); color:var(--text); font-family:inherit; }
</style>');
?>
<div class="page-title">Encadrants du projet</div>
<?php if ($message): ?><div class="alert alert-success"><?= $h($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-error"><?= $h($error) ?></div><?php endif; ?>
<div class="card" style="max-width:640px;">
    <div class="card-header"><span class="card-title"><?= $h(np_titre($projet['numero'], $projet['titre'])) ?></span><span class="badge badge-info"><?= $h(nu_libelle($projet['niveau'])) ?></span></div>
    <form method="POST">
        <input type="hidden" name="jeton" value="<?= $h($_SESSION['ce_jeton']) ?>">
        <div class="form-group"><label for="principal">Encadrant principal *</label>
            <select name="principal" id="principal" required>
                <?php if (!isset($enseignants[$projet['enseignant_id']])): ?><option value="">— Choisir —</option><?php endif; ?>
                <?php foreach ($enseignants as $eid => $nom): ?><option value="<?= (int)$eid ?>" <?= (int)$eid === (int)$projet['enseignant_id'] ? 'selected' : '' ?>><?= $h($nom) ?></option><?php endforeach; ?>
            </select></div>
        <div class="form-group"><label>Autres encadrants</label>
            <?= ce_cases($db, ce_ids($db, $id)) ?></div>
        <p style="font-size:13px;color:var(--text-muted);margin-bottom:14px;">Tous les encadrants voient le projet et suivent ses équipes. Seul le principal peut supprimer le projet.</p>
        <button type="submit" class="btn btn-green">Enregistrer</button>
        <a href="projets.php?tab=enseignant" class="btn btn-primary">Retour aux projets</a>
    </form>
</div>
<?php pa_fin();
