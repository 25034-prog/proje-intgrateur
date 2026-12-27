<?php
// Rapport d'évaluation d'une équipe interne (imprimable / PDF)
session_start();
require_once '../config/database.php';
if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'administrateur') { header('Location: ../login.php'); exit; }
$db = getDB();
require_once '../config/soutenance.php';
require_once '../config/evaluation.php';
sout_installer($db);
$d = ev_rapport_donnees($db, (int)($_GET['equipe'] ?? 0));
if (!$d) { http_response_code(404); exit('Équipe introuvable (ou sans projet).'); }
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Rapport d'évaluation — <?= ev_h($d['eq']['nom']) ?></title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;800&display=swap" rel="stylesheet">
<?= ev_css_document() ?>
</head>
<body style="background:#f0f4fb;padding:20px;">
<div class="ev-actions"><button onclick="window.print()">🖨 Imprimer / Enregistrer en PDF</button><a href="notes.php">← Retour aux notes</a></div>
<?= ev_rapport_html($d) ?>
</body>
</html>
