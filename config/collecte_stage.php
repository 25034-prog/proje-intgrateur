<?php
// ============================================================
// config/collecte_stage.php — Période de collecte des déclarations de stage
// L'admin fixe, pour S4 et pour S6, une date d'ouverture et une date de clôture (Paramètres).
// L'étudiant ne peut déclarer son stage (recherche, trouvé) que pendant la période de son niveau.
// Le rattrapage S4 suit la période S4.
// Aucune date enregistrée = déclaration ouverte (comme avant).
// ============================================================

function cs_types(): array { return ['S4' => 'Stage S4', 'S6' => 'Stage S6']; }

function cs_periode(PDO $db, string $type): array {
    $p = ['debut' => null, 'fin' => null];
    try {
        $st = $db->prepare("SELECT cle, valeur FROM config WHERE cle IN (?, ?)");
        $st->execute(["collecte_stage_{$type}_debut", "collecte_stage_{$type}_fin"]);
        foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) {
            if ($v !== '') $p[str_ends_with($k, '_debut') ? 'debut' : 'fin'] = $v;
        }
    } catch (Throwable $e) {}
    return $p;
}

/** 'ouverte' | 'pas_encore' | 'fermee' */
function cs_etat(PDO $db, string $type): string {
    $p = cs_periode($db, $type);
    $now = time();
    if ($p['debut'] && $now < strtotime($p['debut'])) return 'pas_encore';
    if ($p['fin'] && $now > strtotime($p['fin'])) return 'fermee';
    return 'ouverte';
}

function cs_texte_periode(PDO $db, string $type): string {
    $p = cs_periode($db, $type);
    $f = fn($d) => date('d/m/Y à H\hi', strtotime($d));
    if ($p['debut'] && $p['fin']) return 'du ' . $f($p['debut']) . ' au ' . $f($p['fin']);
    if ($p['debut']) return 'à partir du ' . $f($p['debut']);
    if ($p['fin']) return "jusqu'au " . $f($p['fin']);
    return 'sans limite de date';
}

/** Message affiché à l'étudiant quand la période n'est pas ouverte (null si ouverte). */
function cs_message(PDO $db, string $type): ?string {
    $p = cs_periode($db, $type);
    switch (cs_etat($db, $type)) {
        case 'pas_encore': return "La déclaration du stage $type ouvrira le " . date('d/m/Y à H\hi', strtotime($p['debut'])) . '.';
        case 'fermee':     return "La déclaration du stage $type est close depuis le " . date('d/m/Y à H\hi', strtotime($p['fin'])) . '. Contactez l\'administration.';
    }
    return null;
}

function cs_conv(string $v) {   // datetime-local → SQL ('' si vide, false si invalide)
    $v = trim($v);
    if ($v === '') return '';
    $dt = DateTime::createFromFormat('Y-m-d\TH:i', $v);
    return $dt ? $dt->format('Y-m-d H:i:s') : false;
}

/** Vérifie une période. Renvoie un message d'erreur ou null. */
function cs_verifier(string $debut, string $fin, string $type): ?string {
    $d = cs_conv($debut); $f = cs_conv($fin);
    if ($d === false || $f === false) return "Format de date invalide pour le stage $type.";
    if ($d !== '' && $f !== '' && strtotime($f) <= strtotime($d)) return "Stage $type : la clôture doit être après l'ouverture.";
    return null;
}

/** Enregistre la période (dates au format datetime-local, vides = pas de limite). Renvoie une erreur ou null. */
function cs_enregistrer(PDO $db, string $type, string $debut, string $fin): ?string {
    if ($e = cs_verifier($debut, $fin, $type)) return $e;
    $d = cs_conv($debut); $f = cs_conv($fin);
    $st = $db->prepare("INSERT INTO config (cle, valeur) VALUES (?, ?) ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)");
    $st->execute(["collecte_stage_{$type}_debut", $d]);
    $st->execute(["collecte_stage_{$type}_fin", $f]);
    return null;
}
