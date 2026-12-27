<?php
require_once __DIR__ . '/_layout.php';
$db = part_guard();
require_once __DIR__ . '/../config/convention_stage.php';
require_once __DIR__ . '/../config/signature_perso.php';
cs_installer($db);
$user_id = (int)$_SESSION['user_id'];
$message = $_GET['msg'] ?? '';
$error = '';
$statuts = cs_statuts();
$fmt = fn($d) => date('d/m/Y', strtotime($d));

// Même circuit que les entreprises : le partenaire signe les conventions des stages qu'il accueille
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'signer') {
    $c0 = cs_get($db, (int)($_POST['id'] ?? 0));
    if (!$c0 || (int)$c0['ent_uid'] !== $user_id) $error = "Convention introuvable.";
    else {
        $error = cs_signer_ent($db, $c0, $_POST['nom_signataire'] ?? '', !empty($_POST['accepte']), $_FILES);
        if ($error === '') { header('Location: conventions_stage.php?msg=' . urlencode("✅ Merci ! Vous avez signé la convention de stage.")); exit; }
    }
}
$q = $db->prepare("SELECT cs.id FROM conventions_stage cs JOIN stages_admin sa ON sa.id = cs.stage_admin_id JOIN entreprises en ON en.id = sa.entreprise_id
                   WHERE en.utilisateur_id = ? ORDER BY (cs.statut = 'en_attente' AND cs.sig_ent_date IS NULL) DESC, cs.id DESC");
$q->execute([$user_id]);
$conventions = [];
foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $__id) $conventions[] = cs_get($db, (int)$__id);
part_head('Conventions de stage', 'conventions_stage.php');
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
.cv-actions input[type=text] { padding:5px 9px; border:1.5px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); font-size:12px; font-family:inherit; min-width:180px; }
.cv-meta { font-size:12px; color:var(--text-muted); }
.cv-sg { display:flex; gap:8px; flex-wrap:wrap; margin-top:8px; }
.cv-chip { display:inline-flex; align-items:center; gap:5px; border-radius:999px; padding:3px 11px; font-size:11px; font-weight:700; }
.cv-chip.ok { background:#d1fae5; color:#065f46; border:1px solid #a7f3d0; } .cv-chip.wait { background:#fef3c7; color:#92400e; border:1px solid #fde68a; }
.cv-gen summary { cursor:pointer; font-weight:700; color:var(--text); padding:6px 0; }
.cv-form { display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:10px; margin-top:10px; }
.cv-form label { font-size:12px; font-weight:600; color:var(--text); display:flex; flex-direction:column; gap:4px; }
.cv-form input, .cv-form textarea { padding:8px 10px; border:1.5px solid var(--border); border-radius:8px; background:var(--bg); color:var(--text); font-family:inherit; }
.cv-sign { background:var(--blue-light); border:1.5px solid var(--border); border-radius:12px; padding:14px 16px; margin-top:12px; width:100%; }
.cv-sign h4 { font-size:14px; margin-bottom:8px; color:var(--text); }
.cv-sign label.chk { display:flex; gap:8px; align-items:flex-start; font-size:13px; color:var(--text); margin-bottom:8px; }
.cv-sign input[type=text] { padding:8px 12px; border:1.5px solid var(--border); border-radius:8px; background:var(--surface); color:var(--text); font-family:inherit; min-width:240px; }
.cv-aide { background:var(--blue-light); border:1px solid var(--border); border-radius:12px; padding:12px 16px; font-size:13px; margin-bottom:6px; color:var(--text); }
.badge-purple { background:#ede9fe; color:#5b21b6; }
</style>

        <div class="page-title">Conventions de stage</div>
        <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
        <div class="cv-aide"><strong>Comment ça marche ?</strong> Pour chaque étudiant qui effectue son stage chez vous (par exemple à la suite d'un projet partenaire), SUPNUM prépare une convention. Lisez-la, puis signez-la ici : une fois signée par SUPNUM et par vous, elle est remise à l'étudiant, qui l'imprime et la signe.</div>
        <div class="card">
            <div class="card-header"><span class="card-title">Mes conventions de stage</span></div>
            <?php if (empty($conventions)): ?><p style="color:var(--text-muted);">Aucune convention de stage pour le moment.</p><?php endif; ?>
            <?php foreach ($conventions as $c): [$lib, $cls] = $statuts[$c['statut']]; ?>
            <div class="cv-card">
                <div class="cv-head">
                    <div><strong><?= cs_ref((int)$c['id']) ?></strong> — <?= htmlspecialchars($c['etu_prenom'] . ' ' . $c['etu_nom']) ?> (<?= htmlspecialchars($c['matricule']) ?>)<br>
                        <span class="cv-meta">Stage <?= htmlspecialchars($c['type_stage']) ?> · <?= $c['date_debut'] ? $fmt($c['date_debut']) : '?' ?> → <?= $c['date_fin'] ? $fmt($c['date_fin']) : '?' ?></span></div>
                    <span class="badge <?= $cls ?>"><?= $lib ?></span>
                </div>
                <div class="cv-sg">
                    <span class="cv-chip <?= $c['sig_admin_date'] ? 'ok' : 'wait' ?>"><?= $c['sig_admin_date'] ? '✔ SUPNUM a signé' : '⏳ SUPNUM : à signer' ?></span>
                    <span class="cv-chip <?= $c['sig_ent_date'] ? 'ok' : 'wait' ?>"><?= $c['sig_ent_date'] ? '✔ Vous avez signé le ' . date('d/m/Y H:i', strtotime($c['sig_ent_date'])) : '⏳ Votre signature' ?></span>
                </div>
                <div class="cv-actions">
                    <a class="btn btn-primary btn-sm" href="convention_stage_doc.php?id=<?= (int)$c['id'] ?>" target="_blank"><i class="fas fa-print"></i> Ouvrir la convention</a>
                    <?php if ($c['sig_ent_date']): ?><a class="btn btn-primary btn-sm" href="convention_stage_doc.php?id=<?= (int)$c['id'] ?>&pdf=1" target="_blank"><i class="fas fa-file-pdf"></i> PDF</a><?php endif; ?>
                    <?php if ($c['statut'] === 'en_attente' && !$c['sig_ent_date']): ?>
                    <div class="cv-sign"><h4><i class="fas fa-signature"></i> Signer électroniquement</h4>
                        <form method="POST" enctype="multipart/form-data"><input type="hidden" name="action" value="signer"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                            <label class="chk"><input type="checkbox" name="accepte" value="1" required> J'ai lu la convention de stage et j'en accepte les termes au nom de l'organisation.</label>
                            <input type="text" name="nom_signataire" required minlength="3" placeholder="Tapez votre nom complet" value="<?= htmlspecialchars(sp_nom_get($user_id) ?: ($c['ent_responsable'] ?? '')) ?>">
                            <?= sp_bloc_form($user_id, 'partenariat') ?>
                            <button class="btn btn-green btn-sm" type="submit"><i class="fas fa-pen-nib"></i> Signer la convention</button></form>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
<?php part_foot(); ?>
