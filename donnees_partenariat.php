<?php
// ============================================================
// donnees_partenariat.php — Téléchargement sécurisé d'un fichier de données partenaire
// Droits :
//  - administrateur : tous les fichiers
//  - partenariat    : les fichiers de SES projets
//  - enseignant     : s'il encadre un groupe du projet
//  - etudiant       : seulement s'il est membre d'un groupe du projet ET que la date d'accès est atteinte
// ============================================================
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/fiche_demande.php';
require_once __DIR__ . '/config/donnees_partenariat.php';

if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }

$db = getDB();
fd_installer($db);
dp_installer($db);

$uid  = (int)$_SESSION['user_id'];
$role = $_SESSION['user_role'] ?? '';

$st = $db->prepare("SELECT d.*, p.utilisateur_id AS proprietaire, p.date_acces_donnees, p.statut
                    FROM donnees_partenariat d JOIN projets_partenariat p ON p.id = d.projet_id WHERE d.id = ?");
$st->execute([(int)($_GET['id'] ?? 0)]);
$f = $st->fetch(PDO::FETCH_ASSOC);
if (!$f) { http_response_code(404); exit('Fichier introuvable.'); }

$autorise = false;
if ($role === 'administrateur') {
    $autorise = true;
} elseif ($role === 'partenariat') {
    $autorise = ((int)$f['proprietaire'] === $uid);
} elseif ($role === 'enseignant') {
    // L'encadrant d'un groupe du projet peut toujours consulter les données
    require_once __DIR__ . '/config/equipe_partenariat.php';
    ep_installer($db);
    $q = $db->prepare("SELECT 1 FROM groupes_partenariat g JOIN enseignants en ON en.id = g.enseignant_id WHERE g.projet_id = ? AND en.utilisateur_id = ? LIMIT 1");
    $q->execute([(int)$f['projet_id'], $uid]);
    $autorise = (bool)$q->fetchColumn();
} elseif ($role === 'etudiant') {
    $q = $db->prepare("SELECT id FROM etudiants WHERE utilisateur_id = ?");
    $q->execute([$uid]);
    $etu_id = (int)$q->fetchColumn();
    if ($etu_id && dp_est_membre($db, (int)$f['projet_id'], $etu_id)) {
        if (!dp_disponible($f)) {
            http_response_code(403);
            exit("Ces données seront accessibles à partir du " . date('d/m/Y', strtotime($f['date_acces_donnees'])) . ".");
        }
        $autorise = true;
    }
}
if (!$autorise) { http_response_code(403); exit("Accès refusé : ces données sont réservées à l'équipe du projet."); }

$chemin = DP_DOSSIER . basename($f['fichier']);
if (!is_file($chemin)) { http_response_code(404); exit('Fichier absent du serveur.'); }

header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $f['nom_original']) . '"');
header('Content-Length: ' . filesize($chemin));
header('X-Content-Type-Options: nosniff');
readfile($chemin);
exit;
