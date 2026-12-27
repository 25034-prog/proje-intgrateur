<?php
// Carte d'un projet du partenaire : état, point focal, équipe, documents et liens, suivi, journal
require_once __DIR__ . '/_layout.php';
$db = part_guard();
require_once __DIR__ . '/../config/devlab.php';
dl_installer($db);
$uid = (int)$_SESSION['user_id'];
$id = (int)($_GET['id'] ?? 0);
$ici = 'projet.php?id=' . $id;
$p = cp_projet($db, $id);
if (!$p || cp_role($db, $p, $uid, 'partenariat') === '') { http_response_code(404); exit('Projet introuvable.'); }
suivi_controleur($db, $uid, 'partenariat', $ici);
cp_controleur($db, $p, $uid, 'partenariat', $ici);
$p = dl_projet($db, $id);
[$message, $error] = cp_flash();
[$ok_suivi, $err_suivi] = suivi_flash();
$groupes = ep_groupes_projet($db, $id);
$equipes = suivi_equipes($db, ['projet' => $id]);

part_head($p['reference'], 'projets.php');
echo cp_css() . suivi_css();
?>
    <div style="margin-bottom:14px;"><a href="projets.php" class="btn btn-primary btn-sm">Mes projets</a></div>
    <?php foreach ([$message, $ok_suivi] as $m) if ($m): ?><div class="alert alert-success"><?= cp_h($m) ?></div><?php endif; ?>
    <?php foreach ([$error, $err_suivi] as $m) if ($m): ?><div class="alert alert-error"><?= cp_h($m) ?></div><?php endif; ?>
    <?= cp_entete($p) ?>
    <div class="cp-grille"><?= cp_bloc_contact($p, true) ?><?= cp_bloc_equipes($p, $groupes) ?></div>
    <div class="card">
        <div class="card-header"><span class="card-title">Votre besoin</span></div>
        <p style="font-size:14px;margin-bottom:10px;"><?= nl2br(cp_h($p['description'])) ?></p>
        <?= fd_bloc($p) ?><?= sel_bloc($p) ?>
    </div>
    <?= cp_bloc_documents($db, $p, $groupes, 'partenaire', $uid) ?>
    <h2 style="font-size:18px;margin:6px 0 12px;">Suivi : rapports d'avancement, jalons, livrables et messages</h2>
    <?php if (!$equipes): ?><div class="card"><p class="cp-vide">Le suivi commence quand l'équipe est créée.</p></div><?php endif; ?>
    <?php foreach ($equipes as $eq): $c = suivi_cle($eq); ?>
        <?= suivi_panneau($db, $eq, $uid, 'partenariat', $ici, count($equipes) === 1 || ($_GET['eq'] ?? '') === $c, (string)($_GET['onglet'] ?? '')) ?>
    <?php endforeach; ?>
    <?= cp_bloc_journal($db, $p, true) ?>
<?php part_foot(str_replace(['<script>', '</script>'], '', suivi_js()));
