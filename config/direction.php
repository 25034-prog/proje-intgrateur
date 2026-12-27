<?php
// ============================================================
// config/direction.php — Rôle « Direction » : consultation de toute la plateforme, sans rien modifier.
// Ajoute la valeur 'direction' à la colonne utilisateurs.role si elle manque (à appeler avant toute transaction).
// ============================================================
function dir_installer(PDO $db): void {
    static $fait = false;
    if ($fait) return;
    $fait = true;
    try {
        $col = $db->query("SHOW COLUMNS FROM utilisateurs LIKE 'role'")->fetch(PDO::FETCH_ASSOC);
        if (!$col || stripos($col['Type'], 'enum(') !== 0 || stripos($col['Type'], "'direction'") !== false) return;
        preg_match_all("/'([^']*)'/", $col['Type'], $m);
        $valeurs = array_unique(array_merge($m[1], ['partenariat', 'direction']));
        $liste = implode(',', array_map(fn($v) => $db->quote($v), $valeurs));
        $db->exec("ALTER TABLE utilisateurs MODIFY role ENUM($liste) NOT NULL");
    } catch (Throwable $e) { /* sans droit ALTER : l'admin exécute migration_direction.sql */ }
}
