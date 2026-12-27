<?php
// ============================================================
// attestation_devlab.php — Attestation de participation à un projet partenaire DevLab (imprimable / PDF)
// Accès : l'étudiant concerné, l'encadrant du groupe, le partenaire du projet, l'administration.
// ============================================================
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/selection.php';
require_once __DIR__ . '/config/equipe_partenariat.php';
require_once __DIR__ . '/config/evaluation.php';
if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }

$db = getDB();
sel_installer($db); ep_installer($db); ev_installer($db);
$uid = (int)$_SESSION['user_id'];
$role = $_SESSION['user_role'] ?? '';
$gid = (int)($_GET['groupe'] ?? 0);
$eid = (int)($_GET['etudiant'] ?? 0);

if ($role === 'etudiant') {   // un étudiant ne voit que SA propre attestation
    $st = $db->prepare("SELECT id FROM etudiants WHERE utilisateur_id = ?");
    $st->execute([$uid]);
    $eid = (int)$st->fetchColumn();
}
$d = ev_attestation_donnees($db, $gid, $eid);
if (!$d) { http_response_code(404); exit("Attestation indisponible : le projet n'est pas encore clôturé, ou cet étudiant ne fait pas partie du groupe."); }

$ok = $role === 'administrateur' || $role === 'direction' || $role === 'etudiant';
if ($role === 'enseignant') {
    $st = $db->prepare("SELECT 1 FROM enseignants WHERE id = ? AND utilisateur_id = ?");
    $st->execute([(int)$d['g']['enseignant_id'], $uid]);
    $ok = (bool)$st->fetchColumn();
}
if ($role === 'partenariat') {
    $st = $db->prepare("SELECT 1 FROM projets_partenariat WHERE id = ? AND utilisateur_id = ?");
    $st->execute([(int)$d['g']['projet_id'], $uid]);
    $ok = (bool)$st->fetchColumn();
}
if (!$ok) { http_response_code(403); exit('Accès refusé.'); }

// Signature et tampon de SupNum (enregistrés une fois dans « Signature et tampon »)
$sig = $tam = '';
try {
    require_once __DIR__ . '/config/convention.php';
    if (function_exists('conv_img_data')) { $sig = conv_img_data(conv_reglage_img('signature')); $tam = conv_img_data(conv_reglage_img('tampon')); }
} catch (Throwable $e) {}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Attestation — <?= ev_h($d['etu']['prenom'] . ' ' . $d['etu']['nom']) ?></title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;800&display=swap" rel="stylesheet">
<?= ev_css_document() ?>
    <link rel="stylesheet" href="assets/theme.css">
<link rel="manifest" href="manifest.json">
<meta name="theme-color" content="#0d2461">
<link rel="icon" type="image/png" href="assets/icons/favicon-32.png">
<link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">
<script src="assets/pwa.js" defer></script>
</head>
<body style="background:#f0f4fb;padding:20px;">
<div class="ev-actions"><button onclick="window.print()">🖨 Imprimer / Enregistrer en PDF</button><a href="javascript:history.back()">← Retour</a></div>
<?= ev_attestation_html($d, $sig, $tam) ?>
</body>
</html>
