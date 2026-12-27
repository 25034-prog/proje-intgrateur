<?php
// ============================================================
// config/moyenne_reference.php — Moyenne prise en compte pour choisir les étudiants d'un projet
//   S1 et S6 : pas de projet.   S2 : S1 · S3 : L1 · S4 : L1 et S3 · S5 : L1 et L2
//   Master   S1 : licence · S2 : S1 · S3 : M1 · S4 : M1 et S3
// Avec deux moyennes, on prend leur moyenne : (première + deuxième) / 2.
// La valeur est etudiants.moyenne_bac (page « Importer moyennes ») ; etudiants.moyenne_niveau retient
// le semestre de l'étudiant au moment de la saisie, pour signaler une moyenne qui n'a pas été mise à jour.
// ============================================================

/** Semestre de l'étudiant (valeur de la base ; master = S7 à S10) => moyennes à prendre en compte (une ou deux). */
function mr_regles(): array {
    return ['S2' => ['S1'], 'S3' => ['L1'], 'S4' => ['L1', 'S3'], 'S5' => ['L1', 'L2'],
            'S7' => ['Licence'], 'S8' => ['S1'], 'S9' => ['M1'], 'S10' => ['M1', 'S3'], 'M2' => ['M1']];
}

/** « L1 + S3 » ('' s'il n'y a pas de projet dans ce semestre). */
function mr_libelle(?string $niveau): string { return implode(' + ', mr_regles()[$niveau ?? ''] ?? []); }

/** Vrai s'il y a des projets dans ce semestre : tous sauf S1 et S6. */
function mr_peut_projet(?string $niveau): bool { return !in_array($niveau, ['S1', 'S6'], true); }

function mr_installer(PDO $db): void {
    static $fait = false;
    if ($fait) return;
    $fait = true;
    if ($db->query("SHOW COLUMNS FROM etudiants LIKE 'moyenne_niveau'")->fetch()) return;
    $db->exec("ALTER TABLE etudiants ADD COLUMN moyenne_niveau VARCHAR(10) NULL AFTER moyenne_bac");
    $db->exec("UPDATE etudiants SET moyenne_niveau = niveau WHERE moyenne_bac > 0");   // moyennes déjà saisies : supposées à jour
}

/**
 * Enregistre la moyenne d'un étudiant avec son semestre actuel. $e : id, niveau.
 * $deuxieme : la deuxième moyenne, pour les semestres qui en demandent deux ; null si $moyenne est déjà le résultat.
 * Retourne un message d'erreur ou ''.
 */
function mr_enregistrer(PDO $db, array $e, float $moyenne, ?float $deuxieme = null): string {
    if ($deuxieme !== null) {
        if (count(mr_regles()[$e['niveau']] ?? []) !== 2) return "une seule moyenne est demandée en " . $e['niveau'];
        $moyenne = round(($moyenne + $deuxieme) / 2, 2);
    }
    $db->prepare("UPDATE etudiants SET moyenne_bac = ?, moyenne_niveau = niveau WHERE id = ?")->execute([$moyenne, $e['id']]);
    return '';
}

/** Moyenne d'un étudiant : [valeur ou null, libellé court, ancienne ?]. $e : niveau, moyenne_bac, moyenne_niveau. */
function mr_moyenne(array $e): array {
    $v = (float)($e['moyenne_bac'] ?? 0);
    $saisie = (string)($e['moyenne_niveau'] ?? '');
    $ancienne = $saisie !== '' && $saisie !== (string)$e['niveau'];
    return [$v > 0 ? $v : null, mr_libelle($ancienne ? $saisie : $e['niveau']), $ancienne];
}

/** Cellule de tableau : « 13,57 L1 + S3 ». */
function mr_html(array $e): string {
    [$v, $lib, $ancienne] = mr_moyenne($e);
    if ($v === null) return '<span style="color:var(--text-muted);">—</span>';
    return '<b>' . number_format($v, 2, ',', ' ') . '</b> <small style="color:var(--text-muted);">' . htmlspecialchars($lib) . '</small>'
         . ($ancienne ? ' <span class="badge badge-warning" title="' . htmlspecialchars('Attendue : ' . mr_libelle($e['niveau'])) . '">à mettre à jour</span>' : '');
}
