<?php
// ============================================================
// config/identite_etudiant.php — Matricule de l'étudiant connecté, affiché avec son nom sur toutes ses pages
// ============================================================

/** Matricule d'un compte étudiant ('' pour les autres comptes). */
function ie_matricule(PDO $db, int $utilisateur_id): string {
    static $lus = [];
    if (!isset($lus[$utilisateur_id])) {
        $st = $db->prepare("SELECT matricule FROM etudiants WHERE utilisateur_id = ? LIMIT 1");
        $st->execute([$utilisateur_id]);
        $lus[$utilisateur_id] = (string)$st->fetchColumn();
    }
    return $lus[$utilisateur_id];
}

/** Ligne « Matricule 25003 » sous le nom, dans le menu de gauche. */
function ie_ligne(PDO $db): string {
    $m = ie_matricule($db, (int)$_SESSION['user_id']);
    return $m === '' ? '' : '<div class="profile-role"><b>Matricule ' . htmlspecialchars($m, ENT_QUOTES, 'UTF-8') . '</b></div>';
}

/** Nom et matricule, pour la barre du haut : « Nom · 12345 » (texte brut, à échapper). */
function ie_nom(PDO $db): string {
    $nom = trim((string)($_SESSION['user_nom'] ?? '')) ?: 'Étudiant';
    $m = ie_matricule($db, (int)$_SESSION['user_id']);
    return $m === '' || $m === $nom ? $nom : "$nom · $m";
}

/** Nom complet et matricule : « Prénom Nom (12345) » (texte brut, à échapper). */
function ie_complet(PDO $db): string {
    $nom = trim(($_SESSION['user_prenom'] ?? '') . ' ' . ($_SESSION['user_nom'] ?? '')) ?: 'Un étudiant';
    $m = ie_matricule($db, (int)$_SESSION['user_id']);
    return $m === '' ? $nom : "$nom ($m)";
}
