<?php
// ============================================================
// admin/statistiques.php — Statistiques de tous les projets : internes et partenaires
// ============================================================
session_start();
require_once '../config/database.php';
if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') { header('Location: ../login.php'); exit; }
$db = getDB();
require_once '../config/page_admin.php';
require_once '../config/statistiques_projets.php';
dl_installer($db);

$tous = array_merge(sp_internes($db), sp_partenaires($db));
$annees = array_unique(array_column($tous, 'annee'));
rsort($annees);
$types = ['interne' => 'Projets internes', 'partenaire' => 'Projets partenaires'];
$annee = in_array($_GET['annee'] ?? '', $annees, true) ? $_GET['annee'] : '';
$type = is_string($_GET['type'] ?? '') && isset($types[$_GET['type'] ?? '']) ? $_GET['type'] : '';
$projets = array_filter($tous, fn($p) => ($annee === '' || $p['annee'] === $annee) && ($type === '' || $p['type'] === $type));

$choix = function (string $nom, string $libelle, string $aucun, array $options, string $actuel) {
    $o = '<label>' . $libelle . '<select name="' . $nom . '" onchange="this.form.submit()"><option value="">' . $aucun . '</option>';
    foreach ($options as $v => $l) $o .= '<option value="' . ev_h($v) . '"' . ((string)$v === $actuel ? ' selected' : '') . '>' . ev_h($l) . '</option>';
    return $o . '</select></label>';
};

pa_debut('Statistiques des projets', 'statistiques.php', '', sp_css());
?>
<h1 class="page-title">Statistiques des projets</h1>
<form method="GET" class="sp-filtres">
    <?= $choix('type', 'Projets', 'Tous', $types, $type) ?>
    <?= $choix('annee', 'Année universitaire', 'Toutes', array_combine($annees, $annees), $annee) ?>
</form>
<?= sp_synthese($db, $projets, $annee !== '' || $type !== '') ?>
<?php pa_fin();
