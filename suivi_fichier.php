<?php
// ============================================================
// suivi_fichier.php — Téléchargement sécurisé d'un livrable d'équipe
// Autorisé : admin, encadrant de l'équipe, membres de l'équipe, partenaire du projet (groupes partenaires).
// ============================================================
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/suivi.php';

if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }
$db = getDB();
suivi_installer($db);

$st = $db->prepare("SELECT * FROM suivi_livrables WHERE id = ?");
$st->execute([(int)($_GET['id'] ?? 0)]);
$l = $st->fetch(PDO::FETCH_ASSOC);
if (!$l) { http_response_code(404); exit('Livrable introuvable.'); }

$eq = suivi_equipe($db, $l['type_equipe'], (int)$l['equipe_id']);
if (!$eq || !suivi_droits($db, $eq, (int)$_SESSION['user_id'], $_SESSION['user_role'] ?? '')['voir']) {
    http_response_code(403);
    exit("Accès refusé : ce livrable est réservé à l'équipe, à son encadrant et à l'administration.");
}
$chemin = SUIVI_DOSSIER . basename($l['fichier']);
if (!is_file($chemin)) { http_response_code(404); exit('Fichier absent du serveur.'); }

header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $l['nom_original']) . '"');
header('Content-Length: ' . filesize($chemin));
header('X-Content-Type-Options: nosniff');
readfile($chemin);
exit;
