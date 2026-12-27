<?php
// ============================================================
// config/devlab.php — Pilotage et reporting des projets partenaires
// Données du tableau de bord global, vue par organisation, chronogramme, exports.
// ============================================================
require_once __DIR__ . '/fiche_demande.php';
require_once __DIR__ . '/selection.php';
require_once __DIR__ . '/equipe_partenariat.php';
require_once __DIR__ . '/evaluation.php';
require_once __DIR__ . '/offres_stage.php';
require_once __DIR__ . '/suivi.php';
require_once __DIR__ . '/domaines.php';
require_once __DIR__ . '/carte_projet.php';
require_once __DIR__ . '/invitations_partenariat.php';

function dl_installer(PDO $db): void {
    fd_installer($db); sel_installer($db); ep_installer($db); ev_installer($db); os_installer($db);
    sout_installer($db); suivi_installer($db);
    dp_installer($db); conv_installer($db); iv_installer($db); cp_installer($db);
}

/** Année universitaire d'une date : septembre -> août (« 2026-2027 »). */
function dl_annee(?string $date): string {
    if (!$date) return '—';
    $t = strtotime($date); $y = (int)date('Y', $t);
    if ((int)date('n', $t) < 9) $y--;
    return $y . '-' . ($y + 1);
}
function dl_annee_courante(): string { return dl_annee(date('Y-m-d')); }

function dl_etapes(): array {
    return [
        'a_analyser' => ['À analyser', 'badge-info'],
        'retenu'     => ['Retenu (étudiants à inviter)', 'badge-warning'],
        'en_cours'   => ['En cours', 'badge-success'],
        'termine'    => ['Terminé', 'badge-purple'],
        'refuse'     => ['Non retenu', 'badge-danger'],
    ];
}

/** Étape d'un projet d'après son statut et ses équipes ($nb équipes, dont $clos clôturées). */
function dl_etape(array $p, int $nb, int $clos): string {
    if ($p['statut'] === 'rejete') return 'refuse';
    if ($p['statut'] === 'termine' || ($nb && $clos === $nb)) return 'termine';
    if ($p['statut'] === 'approuve') return 'en_cours';
    return sel_evalue($p) && $p['decision'] === 'retenu' ? 'retenu' : 'a_analyser';
}

/** Tous les projets partenaires enrichis ($id : un seul projet). Les équipes sont lues en une seule fois, pour rester rapide avec des centaines de projets. */
function dl_charger(PDO $db, int $id = 0): array {
    $un = $id ? " = $id" : ' > 0';
    $rows = $db->query("SELECT p.*, u.nom AS u_nom, u.prenom AS u_prenom, u.email AS u_email, u.telephone AS u_tel, c.statut AS convention,
                               (SELECT COUNT(*) FROM offres_stage_partenaires o WHERE o.projet_id = p.id AND o.statut = 'validee') AS nb_stages
                        FROM projets_partenariat p JOIN utilisateurs u ON u.id = p.utilisateur_id
                        LEFT JOIN conventions c ON c.projet_partenariat_id = p.id
                        WHERE p.id$un ORDER BY p.date_proposition DESC, p.id DESC")->fetchAll(PDO::FETCH_ASSOC);
    $groupes = []; $etudiants = [];
    foreach ($db->query("SELECT g.id, g.nom, g.projet_id, g.enseignant_id, g.date_creation, g.date_cloture, TRIM(CONCAT(COALESCE(u.prenom,''), ' ', COALESCE(u.nom,''))) AS encadrant
                         FROM groupes_partenariat g LEFT JOIN enseignants en ON en.id = g.enseignant_id LEFT JOIN utilisateurs u ON u.id = en.utilisateur_id
                         WHERE g.projet_id$un ORDER BY g.id")->fetchAll(PDO::FETCH_ASSOC) as $g) $groupes[$g['projet_id']][] = $g;
    foreach ($db->query("SELECT g.projet_id, COUNT(DISTINCT m.etudiant_id) AS n FROM groupes_partenariat g JOIN groupes_partenariat_membres m ON m.groupe_id = g.id JOIN etudiants e ON e.id = m.etudiant_id
                         WHERE g.projet_id$un GROUP BY g.projet_id")->fetchAll(PDO::FETCH_ASSOC) as $x) $etudiants[$x['projet_id']] = (int)$x['n'];
    $jours = suivi_jours_inactivite($db);
    $ordre = ['bloque' => 3, 'en_retard' => 2, 'sans_fiche' => 1, 'a_jour' => 0];
    foreach ($rows as &$p) {
        $p['organisation_nom'] = trim((string)$p['organisation']) !== '' ? trim($p['organisation']) : trim($p['u_prenom'] . ' ' . $p['u_nom']);
        $p['annee'] = dl_annee($p['date_debut'] ?: $p['date_proposition']);
        $p['domaine_classe'] = dm_classe($p['domaine']) ?? 'Non classé';
        $gr = $groupes[$p['id']] ?? [];
        $etats = []; $pire = null; $p['equipes'] = [];   // équipes non clôturées, avec leur état
        foreach ($gr as $g) {
            if ($g['date_cloture']) continue;
            $etats[] = $e = suivi_etat($db, ['type' => 'partenaire'] + $g, $jours);
            $p['equipes'][] = ['id' => (int)$g['id'], 'nom' => $g['nom'], 'etat' => $e];
            if ($pire === null || $ordre[$e['statut']] > $ordre[$pire]) $pire = $e['statut'];
        }
        $p['nb_groupes'] = count($gr);
        $p['nb_clos'] = count($gr) - count($etats);
        $p['nb_etudiants'] = $etudiants[$p['id']] ?? 0;
        $p['nb_stages'] = (int)$p['nb_stages'];
        $p['suivi'] = $pire;
        $p['encadrants'] = implode(', ', array_unique(array_filter(array_column($gr, 'encadrant'))));
        $p['etape'] = dl_etape($p, $p['nb_groupes'], $p['nb_clos']);
        $p['situation'] = cp_situation($p, $p['etape'], $etats, count(array_filter($gr, fn($g) => !$g['date_cloture'] && !$g['enseignant_id'])));
    }
    return $rows;
}

/** Un seul projet, avec les mêmes informations que la liste. */
function dl_projet(PDO $db, int $id): ?array { return $id > 0 ? (dl_charger($db, $id)[0] ?? null) : null; }

/** Projets filtrés. $annee : « 2026-2027 ». Un filtre vide ne filtre pas. */
function dl_projets(PDO $db, string $annee = '', string $org = '', string $domaine = ''): array {
    static $tous = null;   // la page lit la liste une seule fois, puis la filtre
    $tous ??= dl_charger($db);
    return array_values(array_filter($tous, fn($p) => ($annee === '' || $p['annee'] === $annee)
        && ($org === '' || mb_strtolower($p['organisation_nom']) === mb_strtolower($org))
        && ($domaine === '' || $p['domaine_classe'] === $domaine)));
}

/** Années universitaires présentes (pour le filtre). */
function dl_annees(PDO $db): array {
    $a = [dl_annee_courante() => true];
    foreach ($db->query("SELECT COALESCE(date_debut, date_proposition) FROM projets_partenariat")->fetchAll(PDO::FETCH_COLUMN) as $d) $a[dl_annee($d)] = true;
    $a = array_keys($a); rsort($a);
    return $a;
}

/** Comptages pour le tableau de bord. */
function dl_stats(array $projets): array {
    $s = ['total' => count($projets), 'etapes' => array_fill_keys(array_keys(dl_etapes()), 0), 'domaines' => [], 'organisations' => [],
          'periodes' => ['S1' => 0, 'S2' => 0, 'annuel' => 0, '—' => 0], 'suivi' => ['a_jour' => 0, 'en_retard' => 0, 'bloque' => 0, 'sans_fiche' => 0],
          'groupes' => 0, 'etudiants' => 0, 'stages' => 0, 'avec_stage' => 0, 'critiques' => 0, 'maturite' => [0 => 0, 1 => 0, 2 => 0, 3 => 0]];
    foreach ($projets as $p) {
        $s['etapes'][$p['etape']]++;
        $s['domaines'][$p['domaine_classe']] = ($s['domaines'][$p['domaine_classe']] ?? 0) + 1;
        $s['organisations'][$p['organisation_nom']] = ($s['organisations'][$p['organisation_nom']] ?? 0) + 1;
        if ($p['etape'] !== 'refuse') $s['periodes'][$p['periode'] ?: '—']++;
        if ($p['suivi']) $s['suivi'][$p['suivi']]++;
        $s['groupes'] += $p['nb_groupes']; $s['etudiants'] += $p['nb_etudiants']; $s['stages'] += $p['nb_stages'];
        if ($p['nb_stages']) $s['avec_stage']++;
        if ($p['situation']['code'] === 'critique') $s['critiques']++;
        if ($p['maturite'] !== null && $p['maturite'] !== '') $s['maturite'][(int)$p['maturite']]++;
    }
    arsort($s['domaines']); arsort($s['organisations']);
    $realises = $s['etapes']['en_cours'] + $s['etapes']['termine'];
    $s['taux_stage'] = $realises ? round(100 * $s['avec_stage'] / $realises) : 0;
    $decides = $realises + $s['etapes']['retenu'] + $s['etapes']['refuse'];
    $s['taux_selection'] = $decides ? round(100 * ($decides - $s['etapes']['refuse']) / $decides) : 0;
    return $s;
}

/** Barres horizontales simples (HTML/CSS, sans bibliothèque). */
function dl_barres(array $valeurs, string $couleur = '#1a3a8f', array $libelles = []): string {
    if (!$valeurs || !array_sum($valeurs)) return '<p style="color:var(--text-muted);font-size:13px;">Aucune donnée.</p>';
    $max = max($valeurs);
    $o = '<div style="display:grid;gap:7px;">';
    foreach ($valeurs as $k => $v) {
        $lib = $libelles[$k] ?? $k;
        $o .= '<div style="display:grid;grid-template-columns:minmax(110px,40%) 1fr 34px;gap:8px;align-items:center;font-size:13px;">'
            . '<span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="' . ev_h($lib) . '">' . ev_h($lib) . '</span>'
            . '<span style="background:var(--bg);border-radius:6px;height:14px;overflow:hidden;"><span style="display:block;height:100%;width:' . ($max ? round(100 * $v / $max) : 0) . '%;background:' . $couleur . ';border-radius:6px;"></span></span>'
            . '<b style="text-align:right;">' . (int)$v . '</b></div>';
    }
    return $o . '</div>';
}

/** Vue par organisation : agrégats. */
function dl_organisations(array $projets): array {
    $o = [];
    foreach ($projets as $p) {
        $k = $p['organisation_nom'];
        $o[$k] ??= ['nom' => $k, 'projets' => 0, 'retenus' => 0, 'termines' => 0, 'groupes' => 0, 'etudiants' => 0, 'stages' => 0, 'dernier' => null, 'domaines' => []];
        $o[$k]['projets']++;
        if (in_array($p['etape'], ['retenu', 'en_cours', 'termine'], true)) $o[$k]['retenus']++;
        if ($p['etape'] === 'termine') $o[$k]['termines']++;
        $o[$k]['groupes'] += $p['nb_groupes']; $o[$k]['etudiants'] += $p['nb_etudiants']; $o[$k]['stages'] += $p['nb_stages'];
        $o[$k]['domaines'][$p['domaine_classe']] = true;
        if (!$o[$k]['dernier'] || $p['date_proposition'] > $o[$k]['dernier']) $o[$k]['dernier'] = $p['date_proposition'];
    }
    uasort($o, fn($a, $b) => [$b['projets'], $a['nom']] <=> [$a['projets'], $b['nom']]);
    return $o;
}

/** Export Excel (CSV ; UTF-8 avec BOM, séparateur « ; », comme l'export des notes). */
function dl_export_csv(array $projets, string $nom): void {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $nom . '"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    $etapes = dl_etapes(); $suivi = suivi_statuts(); $fais = sel_faisabilites(); $conv = ['en_attente' => 'En attente', 'envoyee' => 'Envoyée', 'signee' => 'Signée', 'archivee' => 'Archivée'];
    fputcsv($out, ['Nom du projet', 'Titre', 'Partenaire', 'Domaine', 'Début', 'Fin', 'Étudiants', 'Année universitaire', 'Étape', 'Situation', 'Date de proposition', 'Faisabilité', 'Maturité (0-3)',
                   'Durée (semestres)', 'Période', 'Convention', 'Équipes', 'Encadrant(s)', 'Suivi', 'Équipes clôturées', 'Stages obtenus', 'Point focal', 'E-mail'], ';');
    foreach ($projets as $p) {
        $ligne = [$p['reference'], $p['titre'], $p['organisation_nom'], $p['domaine_classe'], $p['date_debut'] ? cp_date($p['date_debut']) : '', $p['date_fin'] ? cp_date($p['date_fin']) : '',
                       $p['nb_etudiants'], $p['annee'], $etapes[$p['etape']][0], cp_situations()[$p['situation']['code']][0], date('d/m/Y', strtotime($p['date_proposition'])),
                       $fais[$p['faisabilite']][0] ?? '', $p['maturite'] ?? '', $p['duree_semestres'] ?? '', $p['periode'] ? (sel_periodes()[$p['periode']] ?? $p['periode']) : '',
                       $conv[$p['convention']] ?? '', $p['nb_groupes'], $p['encadrants'], $p['suivi'] ? $suivi[$p['suivi']][0] : '',
                       $p['nb_clos'], $p['nb_stages'], $p['contact_nom'] ?: trim($p['u_prenom'] . ' ' . $p['u_nom']), $p['contact_email'] ?: $p['u_email']];
        // un texte commençant par = + - @ serait lu comme une formule par Excel
        fputcsv($out, array_map(fn($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, $ligne), ';');
    }
    fclose($out);
    exit;
}
