<?php
// ============================================================
// config/niveau_utilisateur.php — Niveau (L1, L2, L3, M1, M2) dans la page « Utilisateurs »
//   Licence : L1 (S1, S2) · L2 (S3, S4) · L3 (S5, S6)      Master : M1 (S1, S2) · M2 (S3, S4)
// Dans la base, etudiants.niveau reste un semestre de S1 à S10 (master = S7 à S10).
// ============================================================

/** Niveau => [semestre dans la base => semestre affiché]. */
function nu_niveaux(): array {
    return ['L1' => ['S1' => 'S1', 'S2' => 'S2'], 'L2' => ['S3' => 'S3', 'S4' => 'S4'], 'L3' => ['S5' => 'S5', 'S6' => 'S6'],
            'M1' => ['S7' => 'S1', 'S8' => 'S2'], 'M2' => ['S9' => 'S3', 'S10' => 'S4']];
}

/** Valeurs de etudiants.niveau pour un niveau. Certains anciens comptes contiennent « M2 » au lieu d'un semestre. */
function nu_valeurs(string $niveau): array {
    return array_merge(array_keys(nu_niveaux()[$niveau]), [$niveau]);
}

/** Niveau (L1 … M2) d'une valeur de etudiants.niveau ('' si inconnue). */
function nu_niveau(?string $valeur): string {
    foreach (array_keys(nu_niveaux()) as $n) if (in_array($valeur, nu_valeurs($n), true)) return $n;
    return '';
}

/** « L2 (S4) », « M1 (S2) »… Une valeur qui n'est pas un semestre (« M2 ») est affichée telle quelle. */
function nu_libelle(?string $valeur): string {
    foreach (nu_niveaux() as $n => $semestres) if (isset($semestres[$valeur ?? ''])) return "$n ({$semestres[$valeur]})";
    return (string)$valeur !== '' ? (string)$valeur : '—';
}

/** <option> de tous les semestres, pour le formulaire « Ajouter un utilisateur ». */
function nu_options(): string {
    $o = '';
    foreach (nu_niveaux() as $semestres) foreach (array_keys($semestres) as $s) $o .= '<option value="' . $s . '">' . nu_libelle($s) . '</option>';
    return $o;
}

/** Niveau et semestre choisis dans l'adresse (?niveau=L1&semestre=S2). « semestre » est la valeur de la base. */
function nu_choix(): array {
    $n = $_GET['niveau'] ?? ''; $s = $_GET['semestre'] ?? '';
    if (!is_string($n) || !isset(nu_niveaux()[$n])) $n = '';
    if (!is_string($s)) $s = '';
    foreach (nu_niveaux() as $niv => $semestres) if ($n === '' && isset($semestres[$s])) $n = $niv;   // semestre seul : on retrouve son niveau
    return [$n, $n !== '' && isset(nu_niveaux()[$n][$s]) ? $s : ''];
}

/** Valeurs de la base correspondant au choix ([] = tout). */
function nu_valeurs_choix(string $niveau, string $semestre): array {
    return $semestre !== '' ? [$semestre] : ($niveau !== '' ? nu_valeurs($niveau) : []);
}

/**
 * Boutons de choix : d'abord le niveau (L1, L2, L3, M1, M2), puis les deux semestres du niveau choisi.
 * $effectifs : [valeur de la base => nombre], $garder : autres paramètres de l'adresse à conserver.
 */
function nu_barre(string $page, string $niveau, string $semestre, array $effectifs, int $total, array $garder = []): string {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $garder = array_filter($garder, fn($v) => (string)$v !== '');
    $btn = fn(string $texte, int $nb, array $p, bool $actif) => '<a class="nu-btn' . ($actif ? ' actif' : '') . '"' . ($actif ? ' aria-current="true"' : '')
        . ' href="' . $h($page . '?' . http_build_query($garder + $p)) . '">' . $h($texte) . ' <span>' . $nb . '</span></a>';
    $nb = fn(array $valeurs) => array_sum(array_map(fn($v) => (int)($effectifs[$v] ?? 0), $valeurs));
    $o = '<style>.nu-barre{margin-bottom:18px}.nu-ligne{display:flex;flex-wrap:wrap;gap:8px;align-items:center}.nu-ligne+.nu-ligne{margin-top:10px;padding:10px 12px;border-left:4px solid var(--green-main);background:var(--surface);border-radius:8px}'
        . '.nu-btn{display:inline-flex;align-items:center;gap:8px;padding:9px 16px;border:1.5px solid var(--border);border-radius:10px;background:var(--surface);color:var(--text);font-size:14px;font-weight:600;text-decoration:none}'
        . '.nu-btn:hover{border-color:var(--blue-main)}.nu-btn span{font-size:12px;font-weight:600;color:var(--text-muted)}.nu-btn.actif{background:var(--blue-main);border-color:var(--blue-main);color:#fff}.nu-btn.actif span{color:#fff}</style>'
        . '<div class="nu-barre"><div class="nu-ligne">' . $btn('Tous', $total, [], $niveau === '');
    foreach (array_keys(nu_niveaux()) as $n) $o .= $btn($n, $nb(nu_valeurs($n)), ['niveau' => $n], $n === $niveau);
    $o .= '</div>';
    if ($niveau !== '') {
        $o .= '<div class="nu-ligne">' . $btn("Tout $niveau", $nb(nu_valeurs($niveau)), ['niveau' => $niveau], $semestre === '');
        foreach (nu_niveaux()[$niveau] as $s => $aff) $o .= $btn($aff, $nb([$s]), ['niveau' => $niveau, 'semestre' => $s], $s === $semestre);
        $o .= '</div>';
    }
    return $o . '</div>';
}
