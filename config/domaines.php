<?php
// ============================================================
// config/domaines.php — Liste fixe des domaines / secteurs des projets partenaires (statistiques fiables)
// Pour ajouter un domaine : l'ajouter dans la liste ci-dessous.
// ============================================================
function dm_liste(): array {
    return ['EdTech', 'IA & Data', 'Santé', 'Sécurité', 'Finance', 'Agriculture', 'Administration publique',
            'Environnement & Énergie', 'Commerce & Services', 'Transport & Logistique', 'Autre'];
}
/** Valeur classée (dans la liste) ou null pour un ancien texte libre « à classer ». */
function dm_classe(?string $v): ?string {
    $v = trim((string)$v);
    foreach (dm_liste() as $d) if (mb_strtolower($d) === mb_strtolower($v)) return $d;
    return null;
}
function dm_select(string $name, ?string $actuel, bool $requis = true, string $style = ''): string {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $cl = dm_classe($actuel);
    $o = '<select name="' . $h($name) . '"' . ($requis ? ' required' : '') . ($style ? ' style="' . $h($style) . '"' : '') . '><option value="">Choisir le domaine…</option>';
    foreach (dm_liste() as $d) $o .= '<option value="' . $h($d) . '"' . ($cl === $d ? ' selected' : '') . '>' . $h($d) . '</option>';
    if ($actuel && !$cl) $o .= '<option value="" disabled>(ancien texte : ' . $h($actuel) . ')</option>';
    return $o . '</select>';
}
