<?php
// ============================================================
// config/statistiques_projets.php — Statistiques de tous les projets de la plateforme (admin/statistiques.php)
//   Projets internes (proposés par les enseignants) et projets des partenaires, ramenés à une même forme :
//   type, titre, étape, organisation, encadrants, domaine, semestres, maturité, convention, équipes en cours.
//   Les stages ne sont pas comptés. Tout est calculé à partir de la base : aucun chiffre n'est saisi à la main.
// ============================================================
require_once __DIR__ . '/devlab.php';
require_once __DIR__ . '/co_encadrants.php';
require_once __DIR__ . '/numero_projet.php';
require_once __DIR__ . '/niveau_utilisateur.php';

const SP_INTERNE = 'SupNum (projets internes)';
const SP_JOURS_JALON = 7;    // « Jalon proche » : échéance dans 7 jours ou moins
const SP_MAX_LIGNES = 10;    // équipes affichées ; les autres sont dans « Suivi des équipes »

function sp_etapes(): array {
    return ['propose' => 'Proposé', 'accepte' => 'Accepté', 'equipe' => 'Équipe', 'en_cours' => 'En cours', 'termine' => 'Terminé'];
}

/** Étape d'un projet approuvé d'après ses équipes en cours. Le travail commence avec la première fiche de réunion. */
function sp_avancee(array $equipes): string {
    if (!$equipes) return 'accepte';
    foreach ($equipes as $e) if ($e['etat']['fiche']) return 'en_cours';
    return 'equipe';
}

/** Semestre d'un projet interne : S1 à S6, ou Master. */
function sp_semestre_interne(?string $niveau): array {
    $n = nu_niveau($niveau);
    if ($n !== '' && $n[0] === 'M') return ['Master'];
    return isset(nu_niveaux()[$n][$niveau]) ? [$niveau] : [];
}

/** Semestres visés par un projet partenaire, d'après ses niveaux et sa période (L2 + semestre 1 = S3). */
function sp_semestres_partenaire(array $p): array {
    $positions = ['S1' => [0], 'S2' => [1], 'annuel' => [0, 1]][$p['periode'] ?? ''] ?? [];
    $res = [];
    foreach (sel_niveaux($p) as $n) {
        if ($n[0] === 'M') { $res['Master'] = true; continue; }
        foreach ($positions as $i) $res[array_keys(nu_niveaux()[$n])[$i]] = true;
    }
    return array_keys($res);
}

function sp_internes(PDO $db): array {
    np_installer($db); suivi_installer($db);
    $jours = suivi_jours_inactivite($db);
    $equipes = []; $archives = [];
    foreach (suivi_equipes($db) as $e) if ($e['type'] === 'interne') $equipes[$e['projet_id']][] = ['id' => (int)$e['id'], 'nom' => $e['nom'], 'etat' => suivi_etat($db, $e, $jours)];
    foreach ($db->query("SELECT DISTINCT projet_id FROM equipes WHERE archivee = 1 AND projet_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $id) $archives[$id] = true;
    $res = [];
    foreach ($db->query("SELECT p.*, " . ce_noms_sql($db) . " AS encadrants FROM projets p ORDER BY p.id")->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $eq = $equipes[$p['id']] ?? [];
        // un projet dont toutes les équipes appartiennent à un semestre clôturé est compté comme terminé
        $etape = ['rejete' => '', 'termine' => 'termine', 'approuve' => !$eq && isset($archives[$p['id']]) ? 'termine' : sp_avancee($eq)][$p['statut']] ?? 'propose';
        $domaine = trim((string)$p['domaine']);
        $res[] = ['type' => 'interne', 'id' => (int)$p['id'], 'titre' => np_titre($p['numero'], $p['titre']), 'annee' => dl_annee($p['date_debut'] ?: $p['date_proposition']), 'etape' => $etape,
                  'organisation' => SP_INTERNE, 'encadrants' => array_filter(explode(', ', (string)$p['encadrants'])), 'domaine' => dm_classe($domaine) ?? ($domaine !== '' ? $domaine : 'Non renseigné'),
                  'semestres' => sp_semestre_interne($p['niveau']), 'maturite' => null, 'convention' => null, 'equipes' => $eq];
    }
    return $res;
}

function sp_partenaires(PDO $db): array {
    $res = [];
    foreach (dl_projets($db) as $p) {
        $etape = ['refuse' => '', 'a_analyser' => 'propose', 'retenu' => 'accepte', 'termine' => 'termine'][$p['etape']] ?? sp_avancee($p['equipes']);
        $res[] = ['type' => 'partenaire', 'id' => (int)$p['id'], 'titre' => $p['titre'], 'annee' => $p['annee'], 'etape' => $etape,
                  'organisation' => $p['organisation_nom'], 'encadrants' => array_filter(explode(', ', $p['encadrants'])), 'domaine' => $p['domaine_classe'] === 'Non classé' ? 'Non renseigné' : $p['domaine_classe'],
                  'semestres' => sp_semestres_partenaire($p), 'maturite' => (string)($p['maturite'] ?? '') === '' ? null : (int)$p['maturite'],
                  'convention' => $p['etape'] === 'en_cours' ? in_array($p['convention'], ['signee', 'archivee'], true) : null, 'equipes' => $p['etape'] === 'en_cours' ? $p['equipes'] : []];
    }
    return $res;
}

/** Nombre d'étudiants différents dans les équipes de ces projets (un étudiant présent deux fois est compté une fois). */
function sp_nb_etudiants(PDO $db, array $projets): int {
    $ids = ['interne' => [0], 'partenaire' => [0]];
    foreach ($projets as $p) if ($p['etape'] !== '') $ids[$p['type']][] = $p['id'];
    return (int)$db->query("SELECT COUNT(*) FROM (
        SELECT m.etudiant_id FROM membres_equipe m JOIN equipes e ON e.id = m.equipe_id WHERE e.projet_id IN (" . implode(',', $ids['interne']) . ")
        UNION SELECT m.etudiant_id FROM groupes_partenariat_membres m JOIN groupes_partenariat g ON g.id = m.groupe_id WHERE g.projet_id IN (" . implode(',', $ids['partenaire']) . ")) x")->fetchColumn();
}

/** État d'une équipe : [libellé, couleur, icône, rang de gravité]. */
function sp_etat(array $e): array {
    if ($e['statut'] === 'bloque') return ['Bloquée', 'rouge', 'fa-ban', 0];
    if ($e['statut'] === 'en_retard') return ['En retard', 'rouge', 'fa-clock', 1];
    $j = $e['prochain_jalon'];
    if ($j && strtotime($j['date_cible']) <= strtotime('today +' . SP_JOURS_JALON . ' days')) return ['Jalon proche', 'orange', 'fa-flag', 2];
    if ($e['statut'] === 'sans_fiche') return ['Pas encore de fiche', 'gris', 'fa-hourglass-start', 3];
    return ['Dans les temps', 'vert', 'fa-check-circle', 4];
}

function sp_donnees(array $projets): array {
    $d = ['total' => 0, 'types' => ['interne' => 0, 'partenaire' => 0], 'etapes' => array_fill_keys(array_keys(sp_etapes()), 0), 'refuses' => 0, 'organisations' => [], 'encadrants' => [], 'domaines' => [],
          'semestres' => array_fill_keys(['S1', 'S2', 'S3', 'S4', 'S5', 'S6', 'Master'], 0), 'sans_semestre' => 0, 'plusieurs' => false,
          'maturite' => array_fill_keys(array_keys(sel_maturites()), 0), 'non_evalues' => 0, 'equipes' => [], 'bloquees' => 0, 'en_retard' => 0, 'conventions' => 0];
    foreach ($projets as $p) {
        if ($p['etape'] === '') { $d['refuses']++; continue; }   // les statistiques ne comptent pas les projets refusés
        $d['total']++; $d['types'][$p['type']]++; $d['etapes'][$p['etape']]++;
        $d['organisations'][$p['organisation']] = ($d['organisations'][$p['organisation']] ?? 0) + 1;
        $d['domaines'][$p['domaine']] = ($d['domaines'][$p['domaine']] ?? 0) + 1;
        foreach (array_unique($p['encadrants']) as $e) $d['encadrants'][$e] = ($d['encadrants'][$e] ?? 0) + 1;
        foreach ($p['semestres'] as $x) $d['semestres'][$x]++;
        if (!$p['semestres']) $d['sans_semestre']++;
        if (count($p['semestres']) > 1) $d['plusieurs'] = true;
        if ($p['type'] === 'partenaire') { if ($p['maturite'] === null) $d['non_evalues']++; else $d['maturite'][$p['maturite']]++; }
        if ($p['convention'] === false) $d['conventions']++;
        foreach ($p['equipes'] as $e) {
            $etat = sp_etat($e['etat']);
            if ($etat[3] === 0) $d['bloquees']++;
            if ($etat[3] === 1) $d['en_retard']++;
            $d['equipes'][] = ['id' => $e['id'], 'nom' => $e['nom'], 'type' => $p['type'], 'projet_id' => $p['id'], 'projet' => $p['titre'], 'taux' => $e['etat']['taux'], 'etat' => $etat, 'raisons' => $e['etat']['raisons'], 'jalon' => $e['etat']['prochain_jalon']];
        }
    }
    foreach (['S1', 'S6'] as $x) if (!$d['semestres'][$x]) unset($d['semestres'][$x]);   // pas de projet dans ces semestres en temps normal
    foreach (['organisations', 'encadrants', 'domaines'] as $k) uksort($d[$k], fn($a, $b) => [$d[$k][$b], (string)$a] <=> [$d[$k][$a], (string)$b]);
    usort($d['equipes'], fn($a, $b) => [$a['etat'][3], $a['taux'], $a['projet']] <=> [$b['etat'][3], $b['taux'], $b['projet']]);
    return $d;
}

function sp_nb(int $n): string { return $n . ' projet' . ($n > 1 ? 's' : ''); }

/** Colonnes verticales, dans l'ordre donné. */
function sp_colonnes(array $valeurs, array $libelles = []): string {
    if (!array_sum($valeurs)) return '<p class="sp-vide">Aucun projet à afficher ici.</p>';
    $max = max($valeurs);
    $o = '<div class="sp-cols" role="list">';
    foreach ($valeurs as $k => $n) {
        $lib = $libelles[$k] ?? $k;
        $o .= '<div role="listitem" title="' . ev_h($lib . ' : ' . sp_nb($n)) . '"><span class="sp-zone"><b>' . $n . '</b><i style="height:' . round(110 * $n / $max) . 'px"></i></span><small>' . ev_h($lib) . '</small></div>';
    }
    return $o . '</div>';
}

/** Barres horizontales, de la plus grande à la plus petite. Au-delà de $max lignes, le reste est regroupé. */
function sp_barres(array $valeurs, int $max = 8): string {
    if (!$valeurs) return '<p class="sp-vide">Aucun projet à afficher ici.</p>';
    $reste = array_slice($valeurs, $max, null, true);
    $valeurs = array_slice($valeurs, 0, $max, true);
    $haut = max($valeurs);
    $o = '<div class="sp-barres">';
    foreach ($valeurs as $k => $n) {
        $o .= '<div title="' . ev_h($k . ' : ' . sp_nb($n)) . '"><span>' . ev_h($k) . '</span><em><i style="width:' . round(100 * $n / $haut, 1) . '%"></i></em><b>' . $n . '</b></div>';
    }
    if ($reste) $o .= '<p class="sp-note">+ ' . count($reste) . ' autre' . (count($reste) > 1 ? 's' : '') . '</p>';
    return $o . '</div>';
}

/** Une seule barre découpée : clair = idée, foncé = prêt à démarrer. */
function sp_maturite(array $valeurs, int $non_evalues): string {
    $total = array_sum($valeurs);
    $note = $non_evalues ? '<p class="sp-note">' . sp_nb($non_evalues) . ' pas encore évalué' . ($non_evalues > 1 ? 's' : '') . '</p>' : '';
    if (!$total) return '<p class="sp-vide">Aucun projet évalué pour le moment.</p>' . $note;
    $barre = ''; $legende = '';
    foreach (sel_maturites() as $k => [$lib]) {
        $n = $valeurs[$k];
        if ($n) $barre .= '<i class="sp-m' . $k . '" style="flex:' . $n . '" title="' . ev_h($lib . ' : ' . sp_nb($n) . ' (' . round(100 * $n / $total) . ' %)') . '"></i>';
        $legende .= '<span><i class="sp-m' . $k . '"></i>' . ev_h($lib) . ' : <b>' . $n . '</b></span>';
    }
    return '<div class="sp-seg" aria-hidden="true">' . $barre . '</div><div class="sp-legende">' . $legende . '</div>' . $note;
}

function sp_equipes(array $equipes): string {
    if (!$equipes) return '<p class="sp-vide">Aucune équipe en cours.</p>';
    $o = '<div class="table-wrap"><table class="sp-table"><thead><tr><th>Projet</th><th>Avancement</th><th><span class="sp-lu">Pourcentage</span></th><th>État</th></tr></thead><tbody>';
    foreach (array_slice($equipes, 0, SP_MAX_LIGNES) as $e) {
        [$lib, $couleur, $icone] = $e['etat'];
        $detail = $e['raisons'] ? implode(' · ', $e['raisons']) : ($lib === 'Jalon proche' ? $e['jalon']['titre'] . ' : ' . cp_date($e['jalon']['date_cible']) : '');
        $o .= '<tr><td><a href="' . ($e['type'] === 'partenaire' ? 'fiche_projet.php?id=' . (int)$e['projet_id'] : 'avancement.php?type=interne&amp;search=' . urlencode($e['nom'])) . '">' . ev_h($e['projet']) . '</a><small>' . ev_h($e['nom']) . ' · ' . ($e['type'] === 'partenaire' ? 'partenaire' : 'interne') . '</small></td>'
            . '<td><div class="sp-jauge"><i style="width:' . max(0, min(100, $e['taux'])) . '%"></i></div></td><td class="sp-pc">' . $e['taux'] . ' %</td>'
            . '<td><span class="sp-etat sp-' . $couleur . '"><i class="fas ' . $icone . '"></i> ' . $lib . '</span>' . ($detail !== '' ? '<small>' . ev_h($detail) . '</small>' : '') . '</td></tr>';
    }
    $n = count($equipes);
    return $o . '</tbody></table></div><a class="sp-lien" href="avancement.php">' . ($n > SP_MAX_LIGNES ? "Voir les $n équipes" : 'Ouvrir le suivi des équipes') . ' →</a>';
}

/** Conclusion en quelques phrases, déduite des mêmes chiffres. */
function sp_conclusion(array $d): array {
    $pct = fn(int $n) => round(100 * $n / $d['total']) . ' %';
    $x = [];
    $x[] = '<b>' . sp_nb($d['total']) . '</b> : ' . $d['types']['interne'] . ' interne' . ($d['types']['interne'] > 1 ? 's' : '') . ' et ' . $d['types']['partenaire'] . ' avec des partenaires.';
    $avec = $d['etapes']['equipe'] + $d['etapes']['en_cours'] + $d['etapes']['termine'];
    $x[] = '<b>' . $pct($avec) . '</b> ont déjà une équipe ou sont terminés (' . $avec . ' sur ' . $d['total'] . ').';
    if ($n = $d['etapes']['accepte']) $x[] = '<b>' . sp_nb($n) . '</b> accepté' . ($n > 1 ? 's' : '') . ($n > 1 ? ' attendent' : ' attend') . ' encore une équipe.';
    if ($d['equipes']) {
        $moy = round(array_sum(array_column($d['equipes'], 'taux')) / count($d['equipes']));
        $pb = $d['bloquees'] + $d['en_retard'];
        $x[] = 'Avancement moyen des équipes : <b>' . $moy . ' %</b>. ' . ($pb ? $pb . ' équipe' . ($pb > 1 ? 's demandent' : ' demande') . ' une intervention (bloquée ou en retard).' : 'Aucune équipe bloquée ou en retard.');
    }
    return $x;
}

/** Toute la page. $filtre : un filtre est actif. */
function sp_synthese(PDO $db, array $projets, bool $filtre): string {
    $d = sp_donnees($projets);
    if (!$d['total']) {
        return '<div class="card sp-rien"><i class="fas fa-chart-bar"></i><h3>' . ($filtre ? 'Aucun projet avec ces filtres' : 'Aucun projet pour le moment') . '</h3>'
            . '<p>' . ($filtre ? 'Changez les filtres ou effacez-les pour revoir tous les projets.' : 'Les statistiques apparaîtront dès le premier projet ajouté.') . '</p>'
            . ($filtre ? '<a class="btn btn-primary" href="statistiques.php">Effacer les filtres</a>' : '<a class="btn btn-primary" href="projets.php">Ouvrir les projets</a>') . '</div>';
    }
    $chiffre = fn(int $n, string $un, string $plusieurs, string $lien, string $alerte, string $aide) => '<a class="sp-chiffre" href="' . ev_h($lien) . '" title="' . ev_h($aide) . '"><b class="' . ($n ? $alerte : '') . '">' . $n . '</b><span>' . ($n > 1 ? $plusieurs : $un) . '</span></a>';
    $carte = fn(string $titre, string $contenu) => '<section class="card"><h3>' . $titre . '</h3>' . $contenu . '</section>';
    $note = fn(string $t) => $t === '' ? '' : '<p class="sp-note">' . $t . '</p>';
    $note_sem = implode(' · ', array_filter([$d['plusieurs'] ? 'Un projet ouvert à plusieurs semestres est compté dans chacun' : '',
        $d['sans_semestre'] ? sp_nb($d['sans_semestre']) . ' sans semestre défini' : '']));
    $partenaires = $d['types']['partenaire'] > 0;
    $domaines = $carte('Projets par domaine', sp_barres($d['domaines']));
    return '<div class="sp"><div class="sp-chiffres">'
        . $chiffre($d['total'], 'projet géré', 'projets gérés', 'projets.php', '', 'Tous les projets, sauf ceux qui ont été refusés')
        . $chiffre($d['etapes']['en_cours'], 'projet en cours', 'projets en cours', 'avancement.php', '', 'Projets dont une équipe a déjà une fiche de réunion')
        . $chiffre($d['etapes']['termine'], 'projet terminé', 'projets terminés', 'projets.php', '', 'Projets clôturés, ou dont le semestre est clôturé')
        . $chiffre(sp_nb_etudiants($db, $projets), 'étudiant dans une équipe', 'étudiants dans une équipe', 'etudiants_par_niveau.php', '', 'Étudiants membres d\'une équipe qui a un projet')
        . $chiffre($d['etapes']['propose'], 'proposition à étudier', 'propositions à étudier', 'projets.php', 'sp-orange', 'Projets en attente de votre décision')
        . $chiffre($d['etapes']['accepte'], 'projet sans équipe', 'projets sans équipe', 'attribuer_projets.php', 'sp-orange', 'Projets acceptés qui n\'ont pas encore d\'équipe')
        . $chiffre($d['bloquees'], 'équipe bloquée', 'équipes bloquées', 'avancement.php?statut=bloque', 'sp-rouge', 'L\'encadrant a signalé un blocage')
        . $chiffre($d['conventions'], 'convention non signée', 'conventions non signées', 'conventions.php', 'sp-orange', 'Projets partenaires en cours dont la convention n\'est pas signée')
        . '</div>' . $carte('Conclusion', '<ul class="sp-conclusion"><li>' . implode('</li><li>', sp_conclusion($d)) . '</li></ul>')
        . '<div class="sp-deux">'
        . $carte('Projets par étape', sp_colonnes($d['etapes'], sp_etapes()) . $note($d['refuses'] ? sp_nb($d['refuses']) . ' refusé' . ($d['refuses'] > 1 ? 's' : '') . ', hors des statistiques' : ''))
        . $carte('Projets par organisation', sp_barres($d['organisations']))
        . '</div>' . $carte('Suivi des équipes en cours', sp_equipes($d['equipes']))
        . '<div class="sp-deux">'
        . $carte('Projets par semestre', sp_colonnes($d['semestres']) . $note($note_sem))
        . $carte('Projets par encadrant', sp_barres($d['encadrants']) . $note($d['encadrants'] ? 'Un projet qui a plusieurs encadrants est compté pour chacun' : ''))
        . '</div>' . ($partenaires ? '<div class="sp-deux">' . $domaines . $carte('Maturité des projets partenaires', sp_maturite($d['maturite'], $d['non_evalues'])) . '</div>' : $domaines) . '</div>';
}

function sp_css(): string {
    return '<style>
.sp,.sp-rien{--sp-1:#9db4e8;--sp-2:#6886d3;--sp-3:#3d5fb8;--sp-4:#1a3a8f;--sp-trait:#1a3a8f;--sp-fond:#e3e9f7;--sp-orange:#b45309;--sp-rouge:#b91c1c;--sp-vert:#15803d}
[data-theme="dark"] .sp{--sp-1:#3f5fae;--sp-2:#6384d2;--sp-3:#8faaeb;--sp-4:#c5d4fa;--sp-trait:#6384d2;--sp-fond:#26324a;--sp-orange:#fbbf24;--sp-rouge:#f87171;--sp-vert:#4ade80}
.sp{display:grid;gap:16px}.sp .card{margin:0;min-width:0}.sp h3{font-size:16px;font-weight:700;margin-bottom:16px}
.sp-chiffres{display:grid;gap:16px;grid-template-columns:repeat(4,minmax(0,1fr))}
.sp-chiffre{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:16px 18px;text-decoration:none;color:var(--text)}.sp-chiffre:hover{border-color:var(--sp-trait)}
.sp-chiffre b{display:block;font-size:34px;font-weight:800;line-height:1.15}.sp-chiffre span{font-size:13px;color:var(--text-muted)}
.sp-orange{color:var(--sp-orange)}.sp-rouge{color:var(--sp-rouge)}.sp-vert{color:var(--sp-vert)}.sp-gris{color:var(--text-muted)}
.sp-deux{display:grid;gap:16px;grid-template-columns:repeat(2,minmax(0,1fr))}
.sp-cols{display:flex}.sp-cols>div{flex:1;text-align:center;min-width:0}
.sp-zone{display:flex;flex-direction:column;justify-content:flex-end;align-items:center;height:140px;border-bottom:1px solid var(--border)}
.sp-zone b{font-size:14px;margin-bottom:4px}.sp-zone i{display:block;width:24px;border-radius:4px 4px 0 0;background:var(--sp-trait)}
.sp-cols small{display:block;margin-top:8px;font-size:12px;color:var(--text-muted);overflow-wrap:anywhere}
.sp-barres{display:grid;gap:4px}.sp-barres div{display:grid;grid-template-columns:minmax(90px,36%) 1fr 28px;gap:10px;align-items:center;padding:5px 0;font-size:13px;color:var(--text);text-decoration:none}
.sp-barres span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.sp-barres i{display:block;height:14px;min-width:3px;border-radius:0 4px 4px 0;background:var(--sp-trait)}.sp-barres b{text-align:right}
.sp-table td{vertical-align:middle}.sp-table td:first-child{min-width:190px}.sp-table td a{color:var(--text);font-weight:600;text-decoration:none}.sp-table td a:hover{text-decoration:underline}
.sp-table small{display:block;font-size:12px;color:var(--text-muted);margin-top:2px}.sp-table .sp-pc{white-space:nowrap;text-align:right;font-variant-numeric:tabular-nums}
.sp-jauge{height:8px;min-width:110px;border-radius:4px;background:var(--sp-fond);overflow:hidden}.sp-jauge i{display:block;height:8px;border-radius:4px;background:var(--sp-trait)}
.sp-etat{font-weight:600;white-space:nowrap}.sp-lu{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}
.sp-lien{display:inline-block;margin-top:12px;font-size:13px;font-weight:600;color:var(--text-sec)}
.sp-seg{display:flex;gap:2px;height:24px}.sp-seg i{border-radius:4px;min-width:4px}.sp-m0{background:var(--sp-1)}.sp-m1{background:var(--sp-2)}.sp-m2{background:var(--sp-3)}.sp-m3{background:var(--sp-4)}
.sp-legende{display:flex;flex-wrap:wrap;gap:8px 20px;margin-top:12px;font-size:13px}.sp-legende i{display:inline-block;width:11px;height:11px;border-radius:3px;margin-right:7px}
.sp-conclusion{list-style:none;display:grid;gap:8px;font-size:14px;line-height:1.5}
.sp-filtres{display:flex;flex-wrap:wrap;gap:12px;align-items:center;margin-bottom:16px;font-size:13px;font-weight:600}.sp-filtres select{margin-left:6px;padding:8px 10px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:var(--text);font-family:inherit}
.sp-note{margin-top:12px;font-size:12px;color:var(--text-muted)}.sp-vide{font-size:13px;color:var(--text-muted)}
.sp-rien{text-align:center;padding:56px 20px}.sp-rien>i{font-size:34px;color:var(--text-muted);margin-bottom:14px}.sp-rien h3{font-size:19px;margin-bottom:8px}.sp-rien p{font-size:14px;color:var(--text-muted);margin-bottom:18px}
@media(max-width:900px){.sp-chiffres{grid-template-columns:repeat(2,minmax(0,1fr))}.sp-deux{grid-template-columns:minmax(0,1fr)}}
</style>';
}
