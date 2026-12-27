<?php
// ============================================================
// config/niveaux.php — Niveaux d'études (licence S1–S6, master S7–S10) et passage de semestre
// Un étudiant garde le MÊME compte (même e-mail, même matricule) pendant toute sa scolarité :
// seul son niveau change. Chaque changement est gardé dans etudiants_niveaux (historique).
// ============================================================

function niveaux_liste(): array { return ['S1', 'S2', 'S3', 'S4', 'S5', 'S6', 'S7', 'S8', 'S9', 'S10']; }

function niveau_libelle(string $n): string {
    $c = ['S1' => 'L1', 'S2' => 'L1', 'S3' => 'L2', 'S4' => 'L2', 'S5' => 'L3', 'S6' => 'L3', 'S7' => 'M1', 'S8' => 'M1', 'S9' => 'M2', 'S10' => 'M2'];
    return isset($c[$n]) ? "$n ({$c[$n]})" : $n;
}
/** Niveau suivant, ou null en fin de master (S10). */
function niveau_suivant(string $n): ?string {
    $l = niveaux_liste(); $i = array_search($n, $l, true);
    return ($i === false || $i === count($l) - 1) ? null : $l[$i + 1];
}

function niveaux_installer(PDO $db): void {
    static $fait = false;
    if ($fait) return;
    $fait = true;
    $db->exec("CREATE TABLE IF NOT EXISTS etudiants_niveaux (
        id INT AUTO_INCREMENT PRIMARY KEY,
        etudiant_id INT NOT NULL,
        ancien_niveau VARCHAR(10) NULL,
        nouveau_niveau VARCHAR(10) NOT NULL,
        source VARCHAR(60) NULL,          -- « Passage de semestre », « Import Excel »…
        date_changement DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_etu (etudiant_id)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
}

/** Change le niveau d'un étudiant et garde la trace. */
function niveau_changer(PDO $db, int $etudiant_id, string $nouveau, string $source = ''): bool {
    if (!in_array($nouveau, niveaux_liste(), true)) return false;
    niveaux_installer($db);
    $st = $db->prepare("SELECT niveau FROM etudiants WHERE id = ?");
    $st->execute([$etudiant_id]);
    $ancien = $st->fetchColumn();
    if ($ancien === false || $ancien === $nouveau) return false;
    $db->prepare("UPDATE etudiants SET niveau = ? WHERE id = ?")->execute([$nouveau, $etudiant_id]);
    $db->prepare("INSERT INTO etudiants_niveaux (etudiant_id, ancien_niveau, nouveau_niveau, source) VALUES (?, ?, ?, ?)")
       ->execute([$etudiant_id, $ancien ?: null, $nouveau, $source ?: null]);
    return true;
}

/** Libellé proposé pour le semestre qui se termine : « 2026-2027 — Semestre 1 » (sept.–janv.) ou « Semestre 2 ». */
function semestre_courant_libelle(): string {
    $m = (int)date('n'); $y = (int)date('Y');
    $debut = $m >= 9 ? $y : $y - 1;
    $sem = ($m >= 9 || $m <= 1) ? 'Semestre 1' : 'Semestre 2';
    return $debut . '-' . ($debut + 1) . ' — ' . $sem;
}
