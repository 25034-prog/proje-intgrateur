<?php
require_once __DIR__ . '/_layout.php';
$db = part_guard();
require_once __DIR__ . '/../config/suivi.php';
sout_installer($db);
suivi_installer($db);
$uid = (int)$_SESSION['user_id'];

suivi_controleur($db, $uid, 'partenariat', 'suivi.php');
suivi_taches($db);
[$message, $error] = suivi_flash();

$equipes = suivi_equipes($db, ['partenaire_uid' => $uid]);
$ouvert = $_GET['eq'] ?? ((count($equipes) === 1) ? suivi_cle($equipes[0]) : '');
$onglet = $_GET['onglet'] ?? '';

part_head('Suivi des équipes', 'suivi.php');
echo suivi_css();
?>
    <div class="page-title">Suivi des équipes de mes projets</div>
    <?php if ($message): ?><div class="alert alert-success"><?= htmlspecialchars($message) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <p style="font-size:13px;color:var(--text-muted);margin-bottom:14px;">
        Suivez l'avancement des équipes d'étudiants qui travaillent sur vos projets : comptes rendus de réunion, jalons, livrables et réunions prévues.
        Vous pouvez échanger directement avec l'équipe et son encadrant.
    </p>
    <?php if (!$equipes): ?>
        <div class="card" style="text-align:center;color:var(--text-muted);padding:30px;">Aucune équipe n'a encore été formée pour vos projets.</div>
    <?php endif; ?>
    <?php foreach ($equipes as $eq): $c = suivi_cle($eq); ?>
        <?= suivi_panneau($db, $eq, $uid, 'partenariat', 'suivi.php', $ouvert === $c, $ouvert === $c ? $onglet : '') ?>
    <?php endforeach; ?>
<?php part_foot(str_replace(["<script>", "</script>"], "", suivi_js())); ?>
