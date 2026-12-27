<?php
// ============================================================
// config/fiche_demande.php — « Fiche de demande » des projets partenaires (étape 1 DevLab)
// 4 informations : besoin métier, données disponibles, confidentialité/RGPD, date d'accès aux données.
// ============================================================

/** Niveaux de confidentialité des données (clé => [libellé, classe du badge]). */
function fd_niveaux(): array {
    return [
        'publiques'       => ['Publiques (aucune restriction)', 'badge-success'],
        'internes'        => ['Internes (usage limité au projet)', 'badge-info'],
        'confidentielles' => ['Confidentielles (accord de confidentialité)', 'badge-warning'],
        'personnelles'    => ['Données personnelles (anonymisation obligatoire)', 'badge-danger'],
    ];
}

/** Ajoute les colonnes à projets_partenariat si elles n'existent pas (compatible MySQL et MariaDB). */
function fd_installer(PDO $db): void {
    static $fait = false;
    if ($fait) return;
    $fait = true;
    try {
        $existantes = $db->query("SHOW COLUMNS FROM projets_partenariat")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {
        return; // table absente
    }
    $colonnes = [
        'besoin_metier'       => "TEXT NULL AFTER description",
        'donnees_disponibles' => "TEXT NULL AFTER besoin_metier",
        'confidentialite'     => "VARCHAR(20) NULL AFTER donnees_disponibles",
        'conditions_donnees'  => "TEXT NULL AFTER confidentialite",
        'date_acces_donnees'  => "DATE NULL AFTER conditions_donnees",
    ];
    foreach ($colonnes as $nom => $def) {
        if (!in_array($nom, $existantes, true)) {
            $db->exec("ALTER TABLE projets_partenariat ADD COLUMN $nom $def");
            $existantes[] = $nom;
        }
    }
}

/**
 * Lit et vérifie les 4 champs envoyés par le formulaire.
 * Retourne [donnees, erreur] — erreur = '' si tout est correct.
 */
function fd_lire_post(array $p): array {
    $d = [
        'besoin_metier'       => trim($p['besoin_metier'] ?? ''),
        'donnees_disponibles' => trim($p['donnees_disponibles'] ?? ''),
        'confidentialite'     => $p['confidentialite'] ?? '',
        'conditions_donnees'  => trim($p['conditions_donnees'] ?? ''),
        'date_acces_donnees'  => trim($p['date_acces_donnees'] ?? ''),
    ];
    if ($d['besoin_metier'] === '')       return [$d, "Veuillez décrire le besoin métier."];
    if ($d['donnees_disponibles'] === '') return [$d, "Veuillez indiquer les données disponibles (ou « aucune donnée »)."];
    if (!array_key_exists($d['confidentialite'], fd_niveaux())) return [$d, "Veuillez choisir le niveau de confidentialité des données."];
    if (in_array($d['confidentialite'], ['confidentielles', 'personnelles'], true) && $d['conditions_donnees'] === '')
        return [$d, "Pour des données confidentielles ou personnelles, précisez les conditions d'utilisation."];
    $date = DateTime::createFromFormat('Y-m-d', $d['date_acces_donnees']);
    if (!$date || $date->format('Y-m-d') !== $d['date_acces_donnees']) return [$d, "Veuillez indiquer une date d'accès aux données valide."];
    return [$d, ''];
}

/** Affiche la fiche de demande d'un projet (utilisée côté partenaire, admin et étudiant). */
function fd_bloc(array $p): string {
    $e = fn($s) => nl2br(htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'));
    $vide = '<em style="color:var(--text-muted);">Non renseigné</em>';
    $niv = fd_niveaux()[$p['confidentialite'] ?? ''] ?? null;
    $date = !empty($p['date_acces_donnees']) ? date('d/m/Y', strtotime($p['date_acces_donnees'])) : null;
    $retard = $date && strtotime($p['date_acces_donnees']) > time();

    $ligne = fn($ico, $lib, $val) => '<div style="margin-bottom:8px;"><div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--text-muted);">'
        . '<i class="fas ' . $ico . '" style="width:16px;"></i> ' . $lib . '</div><div style="font-size:13px;margin-top:2px;">' . $val . '</div></div>';

    $html  = '<div style="border:1px solid var(--border);border-left:4px solid var(--green-main);border-radius:10px;padding:12px 14px;margin:8px 0;background:var(--bg);">';
    $html .= '<div style="font-weight:700;font-size:13px;margin-bottom:8px;"><i class="fas fa-clipboard-list"></i> Fiche de demande</div>';
    $html .= $ligne('fa-bullseye', 'Besoin métier', !empty($p['besoin_metier']) ? $e($p['besoin_metier']) : $vide);
    $html .= $ligne('fa-database', 'Données disponibles', !empty($p['donnees_disponibles']) ? $e($p['donnees_disponibles']) : $vide);
    $html .= $ligne('fa-user-shield', 'Confidentialité / RGPD',
        ($niv ? '<span class="badge ' . $niv[1] . '">' . htmlspecialchars($niv[0]) . '</span>' : $vide)
        . (!empty($p['conditions_donnees']) ? '<div style="margin-top:4px;">' . $e($p['conditions_donnees']) . '</div>' : ''));
    $html .= $ligne('fa-calendar-check', "Date d'accès aux données",
        $date ? $date . ($retard ? ' <span class="badge badge-warning">pas encore disponibles</span>' : ' <span class="badge badge-success">disponibles</span>') : $vide);
    $html .= '</div>';
    return $html;
}
