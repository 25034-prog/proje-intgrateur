<?php
// Rapport des projets partenaires imprimable (PDF) — pour la direction, les bailleurs, l'ambassade
session_start();
require_once '../config/database.php';
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['user_role'], ['administrateur', 'direction'], true)) { header('Location: ../login.php'); exit; }
$db = getDB();
require_once '../config/liste_projets.php';
dl_installer($db);
$f = lp_filtres($db);
['annee' => $annee, 'org' => $org] = $f;
$projets = dl_projets($db, $annee, $org, $f['domaine']);
$s = dl_stats($projets);
$orgs = dl_organisations($projets);
$etapes = dl_etapes();
$h = 'ev_h';
$tab = function (array $v, array $lib = []) use ($h) {
    $t = array_sum($v); $o = '<table><tr><th>Catégorie</th><th style="width:80px;">Nombre</th><th style="width:80px;">%</th></tr>';
    foreach ($v as $k => $n) $o .= '<tr><td>' . $h($lib[$k] ?? $k) . '</td><td>' . (int)$n . '</td><td>' . ($t ? round(100 * $n / $t) : 0) . ' %</td></tr>';
    return $o . '</table>';
};
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Rapport partenariat <?= $h($annee ?: 'toutes années') ?></title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;800&display=swap" rel="stylesheet">
<?= ev_css_document() ?>
<style>.ev-kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-top:8px}.ev-kpis div{border:1px solid #c8d4f0;border-radius:8px;padding:10px;text-align:center}.ev-kpis b{display:block;font-size:22px}.ev-kpis span{font-size:11px;color:#5a74b5}
.ev-2col{display:grid;grid-template-columns:1fr 1fr;gap:16px}@media print{.ev-doc h2{break-after:avoid}table{break-inside:avoid}}</style>
    <link rel="stylesheet" href="../assets/theme.css">
<link rel="manifest" href="../manifest.json">
<meta name="theme-color" content="#0d2461">
<link rel="icon" type="image/png" href="../assets/icons/favicon-32.png">
<link rel="apple-touch-icon" href="../assets/icons/apple-touch-icon.png">
<script src="../assets/pwa.js" defer></script>
</head>
<body style="background:#f0f4fb;padding:20px;">
<div class="ev-actions"><button onclick="window.print()">🖨 Imprimer / Enregistrer en PDF</button><a href="<?= $_SESSION['user_role'] === 'direction' ? '../direction/partenariat.php' : 'devlab.php' ?>">← Tableau de bord</a></div>
<div class="ev-doc">
    <div class="ev-entete"><div class="ev-logo">Sup<span>Num</span><div class="ev-muted" style="font-weight:400;">Institut Supérieur du Numérique</div></div>
        <div class="ev-muted" style="text-align:right;">Édité le <?= date('d/m/Y') ?></div></div>
    <h1>Rapport d'activité des projets partenaires</h1>
    <div style="text-align:center;" class="ev-muted">Année universitaire : <b><?= $h($annee ?: 'toutes les années') ?></b><?= $org ? ' · Organisation : <b>' . $h($org) . '</b>' : '' ?><?= $f['domaine'] ? ' · Domaine : <b>' . $h($f['domaine']) . '</b>' : '' ?></div>

    <h2>1. Chiffres clés</h2>
    <div class="ev-kpis">
        <div><b><?= $s['total'] ?></b><span>projets proposés</span></div>
        <div><b><?= $s['etapes']['en_cours'] + $s['etapes']['termine'] ?></b><span>projets réalisés</span></div>
        <div><b><?= count($s['organisations']) ?></b><span>organisations partenaires</span></div>
        <div><b><?= $s['etudiants'] ?></b><span>étudiants impliqués</span></div>
        <div><b><?= $s['groupes'] ?></b><span>équipes</span></div>
        <div><b><?= $s['taux_selection'] ?> %</b><span>taux de sélection</span></div>
        <div><b><?= $s['stages'] ?></b><span>stages obtenus</span></div>
        <div><b><?= $s['taux_stage'] ?> %</b><span>projets ayant donné un stage</span></div>
    </div>

    <div class="ev-2col">
        <div><h2>2. Projets par étape</h2><?= $tab($s['etapes'], array_map(fn($e) => $e[0], $etapes)) ?></div>
        <div><h2>3. Projets par domaine</h2><?= $tab($s['domaines']) ?></div>
        <div><h2>4. Projets par semestre</h2><?= $tab($s['periodes'], ['S1' => 'Semestre 1 (S1, S3, S5)', 'S2' => 'Semestre 2 (S2, S4, S6)', 'annuel' => 'Annuel', '—' => 'Non défini']) ?></div>
        <div><h2>5. Suivi des équipes en cours</h2><?= $tab($s['suivi'], array_map(fn($x) => $x[0], suivi_statuts())) ?></div>
    </div>

    <h2>6. Organisations partenaires</h2>
    <table><tr><th>Organisation</th><th>Projets</th><th>Réalisés/retenus</th><th>Équipes</th><th>Étudiants</th><th>Stages</th></tr>
    <?php foreach ($orgs as $o): ?><tr><td><?= $h($o['nom']) ?></td><td><?= $o['projets'] ?></td><td><?= $o['retenus'] ?></td><td><?= $o['groupes'] ?></td><td><?= $o['etudiants'] ?></td><td><?= $o['stages'] ?></td></tr><?php endforeach; ?>
    <?php if (!$orgs): ?><tr><td colspan="6">Aucune organisation.</td></tr><?php endif; ?>
    </table>

    <h2>7. Liste des projets</h2>
    <table><tr><th>Projet</th><th>Organisation</th><th>Domaine</th><th>Étape</th><th>Période</th><th>Étudiants</th><th>Stages</th></tr>
    <?php foreach ($projets as $p): ?><tr><td><?= $h($p['titre']) ?></td><td><?= $h($p['organisation_nom']) ?></td><td><?= $h($p['domaine_classe']) ?></td>
        <td><?= $h($etapes[$p['etape']][0]) ?></td><td><?= $h($p['periode'] ?: '—') ?></td><td><?= $p['nb_etudiants'] ?></td><td><?= $p['nb_stages'] ?></td></tr><?php endforeach; ?>
    <?php if (!$projets): ?><tr><td colspan="7">Aucun projet.</td></tr><?php endif; ?>
    </table>
    <p class="ev-muted" style="margin-top:20px;">Document généré automatiquement par la plateforme SupNum (projets partenaires).</p>
</div>
</body>
</html>
