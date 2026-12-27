<?php
// ============================================================
// config/evaluation.php — Étape 6 (jury) et 7 (suites) DevLab
//  - Rapport d'évaluation d'une équipe INTERNE (jury, soutenance, notes, note finale par étudiant)
//  - Parcours projet d'un étudiant sur toute sa scolarité (projets internes notés + projets partenaires)
//  - Projets PARTENAIRES : facultatifs, sans note -> clôture par l'encadrant + attestation de participation
// La note finale suit EXACTEMENT la règle de l'export Lauréat (admin/notes.php) :
//   note individuelle publiée si elle existe, sinon total de la note de groupe publiée (/20).
// ============================================================

function ev_installer(PDO $db): void {
    static $fait = false;
    if ($fait) return;
    $fait = true;
    try {
        $cols = $db->query("SHOW COLUMNS FROM groupes_partenariat")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('date_cloture', $cols, true)) $db->exec("ALTER TABLE groupes_partenariat ADD COLUMN date_cloture DATETIME NULL");
        if (!in_array('cloture_par', $cols, true))  $db->exec("ALTER TABLE groupes_partenariat ADD COLUMN cloture_par INT NULL");
        if (!in_array('bilan', $cols, true))        $db->exec("ALTER TABLE groupes_partenariat ADD COLUMN bilan TEXT NULL");
    } catch (Exception $e) { /* table absente */ }
}

/** Expression SQL du niveau du projet (colonne projets.niveau si elle existe). */
function ev_niveau_sql(PDO $db): string {
    static $x = null;
    if ($x === null) { try { $x = $db->query("SHOW COLUMNS FROM projets LIKE 'niveau'")->fetch() ? 'p.niveau' : 'NULL'; } catch (Exception $e) { $x = 'NULL'; } }
    return $x;
}

function ev_h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/** Total d'une note de groupe (null si aucune partie saisie). */
function ev_total_groupe(?array $ng): ?float {
    if (!$ng) return null;
    $parts = [$ng['note1'], $ng['note2'], $ng['note3'], $ng['note4']];
    if (count(array_filter($parts, fn($v) => $v !== null)) === 0) return null;
    return array_sum(array_map('floatval', $parts));
}

require_once __DIR__ . '/co_encadrants.php';

// ---------------------------------------------------------------- rapport d'évaluation (équipe interne)
function ev_rapport_donnees(PDO $db, int $equipe_id): ?array {
    $st = $db->prepare("SELECT eq.*, p.id AS projet_id, p.titre, p.description, p.domaine, " . ev_niveau_sql($db) . " AS projet_niveau,
                               " . ce_noms_sql($db) . " AS encadrant
                        FROM equipes eq JOIN projets p ON p.id = eq.projet_id
                        WHERE eq.id = ?");
    $st->execute([$equipe_id]);
    $eq = $st->fetch(PDO::FETCH_ASSOC);
    if (!$eq) return null;

    // Jury du groupe (enseignants qui notent ce groupe)
    $jury = [];
    try {
        $st = $db->prepare("SELECT TRIM(CONCAT(u.prenom,' ',u.nom)) FROM jury_groupes jg JOIN enseignants en ON en.id = jg.enseignant_id JOIN utilisateurs u ON u.id = en.utilisateur_id WHERE jg.equipe_id = ? ORDER BY u.nom");
        $st->execute([$equipe_id]);
        $jury = $st->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {}

    // Soutenance (créneau + salle)
    $soutenance = null;
    try {
        $st = $db->prepare("SELECT c.debut, (SELECT j.salle FROM jury_membres j WHERE COALESCE(j.communaute_id, j.id) = c.communaute_id LIMIT 1) AS salle FROM soutenance_creneaux c WHERE c.equipe_id = ?");
        $st->execute([$equipe_id]);
        $soutenance = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Exception $e) {}

    // Note de groupe (la plus avancée : publiée > soumise > brouillon)
    $st = $db->prepare("SELECT ng.*, TRIM(CONCAT(u.prenom,' ',u.nom)) AS correcteur FROM notes_groupes ng
                        LEFT JOIN enseignants en ON en.id = ng.enseignant_id LEFT JOIN utilisateurs u ON u.id = en.utilisateur_id
                        WHERE ng.equipe_id = ? ORDER BY FIELD(ng.statut,'publie','soumis','brouillon'), ng.id DESC LIMIT 1");
    $st->execute([$equipe_id]);
    $ng = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    $total_groupe = ev_total_groupe($ng);

    // Membres, exclusions et notes individuelles
    $st = $db->prepare("SELECT e.id, e.matricule, e.niveau, u.nom, u.prenom FROM membres_equipe me JOIN etudiants e ON e.id = me.etudiant_id JOIN utilisateurs u ON u.id = e.utilisateur_id WHERE me.equipe_id = ? ORDER BY u.nom");
    $st->execute([$equipe_id]);
    $membres = $st->fetchAll(PDO::FETCH_ASSOC);
    $q_ex = $db->prepare("SELECT motif FROM soutenance_exclusions WHERE equipe_id = ? AND etudiant_id = ?");
    $q_ni = $db->prepare("SELECT note_globale, statut FROM notes_individuelles WHERE equipe_id = ? AND etudiant_id = ? ORDER BY FIELD(statut,'publie','soumis','brouillon') LIMIT 1");
    foreach ($membres as &$m) {
        $m['exclu'] = false; $m['motif'] = null;
        try { $q_ex->execute([$equipe_id, $m['id']]); $r = $q_ex->fetch(PDO::FETCH_ASSOC); if ($r !== false) { $m['exclu'] = true; $m['motif'] = $r['motif']; } } catch (Exception $e) {}
        $ni = null;
        try { $q_ni->execute([$equipe_id, $m['id']]); $ni = $q_ni->fetch(PDO::FETCH_ASSOC) ?: null; } catch (Exception $e) {}
        $m['note_indiv'] = ($ni && $ni['note_globale'] !== null) ? (float)$ni['note_globale'] : null;
        $m['note_indiv_statut'] = $ni['statut'] ?? null;
        if ($m['exclu'])                      $m['finale'] = null;
        elseif ($m['note_indiv'] !== null)    $m['finale'] = $m['note_indiv'];
        else                                  $m['finale'] = $total_groupe;
    }
    unset($m);

    // Dernière fiche d'évolution (taux final)
    $taux = null;
    try {
        $st = $db->prepare("SELECT taux FROM suivi_fiches WHERE type_equipe = 'interne' AND equipe_id = ? ORDER BY date_reunion DESC, id DESC LIMIT 1");
        $st->execute([$equipe_id]);
        $v = $st->fetchColumn(); $taux = $v === false ? null : (int)$v;
    } catch (Exception $e) {}

    $publie = $ng && $ng['statut'] === 'publie';
    return compact('eq', 'jury', 'soutenance', 'ng', 'total_groupe', 'membres', 'taux', 'publie');
}

function ev_css_document(): string {
    return '<style>
.ev-doc{max-width:820px;margin:0 auto;background:#fff;color:#0d2461;padding:36px 42px;border:1px solid #c8d4f0;border-radius:12px;font-family:"Plus Jakarta Sans",Arial,sans-serif;font-size:14px;line-height:1.5}
.ev-doc h1{font-size:20px;text-align:center;margin:10px 0 4px}
.ev-doc h2{font-size:15px;margin:22px 0 8px;padding-bottom:4px;border-bottom:2px solid #2db34a}
.ev-doc .ev-entete{display:flex;justify-content:space-between;align-items:center;border-bottom:3px solid #0d2461;padding-bottom:10px}
.ev-doc .ev-logo{font-size:22px;font-weight:800}.ev-doc .ev-logo span{color:#2db34a}
.ev-doc table{width:100%;border-collapse:collapse;margin-top:6px}
.ev-doc th,.ev-doc td{border:1px solid #c8d4f0;padding:7px 9px;text-align:left;font-size:13px}
.ev-doc th{background:#eef2fb}
.ev-doc .ev-kv{display:grid;grid-template-columns:170px 1fr;gap:4px 12px}
.ev-doc .ev-kv b{color:#5a74b5;font-weight:600}
.ev-doc .ev-total{font-size:18px;font-weight:800}
.ev-doc .ev-signs{display:flex;justify-content:space-between;gap:30px;margin-top:40px}
.ev-doc .ev-signs div{flex:1;text-align:center;font-size:13px}
.ev-doc .ev-signs img{max-height:80px;max-width:160px}
.ev-doc .ev-muted{color:#5a74b5;font-size:12px}
.ev-actions{max-width:820px;margin:16px auto;display:flex;gap:8px}
.ev-actions a,.ev-actions button{padding:8px 16px;border-radius:8px;border:none;background:#1a3a8f;color:#fff;text-decoration:none;font-weight:600;cursor:pointer;font-family:inherit;font-size:13px}
@media print{.ev-actions,.no-print{display:none!important}body{background:#fff!important}.ev-doc{border:none;padding:0}}
</style>';
}

function ev_rapport_html(array $d): string {
    $h = 'ev_h';
    $eq = $d['eq']; $ng = $d['ng'];
    $n = fn($v, $max) => $v === null ? '—' : number_format((float)$v, 2, ',', ' ') . ' / ' . $max;
    $o = '<div class="ev-doc">';
    $o .= '<div class="ev-entete"><div class="ev-logo">Sup<span>Num</span><div class="ev-muted" style="font-weight:400;">Institut Supérieur du Numérique</div></div>'
        . '<div class="ev-muted" style="text-align:right;">Rapport n° EV-' . date('Y') . '-' . str_pad((string)(int)$eq['id'], 4, '0', STR_PAD_LEFT) . '<br>Édité le ' . date('d/m/Y') . '</div></div>';
    $o .= '<h1>Rapport d\'évaluation du projet</h1><div style="text-align:center;" class="ev-muted">' . ($d['publie'] ? 'Notes publiées' : '<b style="color:#b45309;">Document provisoire : notes non encore publiées</b>') . '</div>';

    $o .= '<h2>1. Projet et équipe</h2><div class="ev-kv">'
        . '<b>Projet</b><span>' . $h($eq['titre']) . '</span>'
        . '<b>Équipe</b><span>' . $h($eq['nom']) . '</span>'
        . ($eq['domaine'] ? '<b>Domaine</b><span>' . $h($eq['domaine']) . '</span>' : '')
        . ($eq['projet_niveau'] ? '<b>Niveau</b><span>' . $h($eq['projet_niveau']) . '</span>' : '')
        . '<b>Encadrant</b><span>' . $h($eq['encadrant'] ?: '—') . '</span>'
        . ($d['taux'] !== null ? '<b>Avancement final</b><span>' . (int)$d['taux'] . ' % (dernière fiche d\'évolution)</span>' : '')
        . '</div>';

    $o .= '<h2>2. Soutenance et jury</h2><div class="ev-kv">'
        . '<b>Date de soutenance</b><span>' . ($d['soutenance'] ? date('d/m/Y à H:i', strtotime($d['soutenance']['debut'])) : '—') . '</span>'
        . '<b>Salle</b><span>' . $h($d['soutenance']['salle'] ?? '—') . '</span>'
        . '<b>Membres du jury</b><span>' . ($d['jury'] ? $h(implode(', ', $d['jury'])) : '—') . '</span>'
        . '</div>';

    $o .= '<h2>3. Note du groupe</h2>';
    if ($ng) {
        $o .= '<table><tr><th>Critère</th><th>Note</th></tr>'
            . '<tr><td>Implémentation</td><td>' . $n($ng['note1'], 10) . '</td></tr>'
            . '<tr><td>Présentation</td><td>' . $n($ng['note2'], 4) . '</td></tr>'
            . '<tr><td>Réponses aux questions</td><td>' . $n($ng['note3'], 2) . '</td></tr>'
            . '<tr><td>Rapport</td><td>' . $n($ng['note4'], 4) . '</td></tr>'
            . '<tr><th>Total du groupe</th><th class="ev-total">' . $n($d['total_groupe'], 20) . '</th></tr></table>'
            . '<div class="ev-muted" style="margin-top:4px;">Saisie par ' . $h($ng['correcteur'] ?: '—') . ' — statut : ' . $h($ng['statut']) . '</div>';
    } else {
        $o .= '<p class="ev-muted">Aucune note de groupe saisie.</p>';
    }

    $o .= '<h2>4. Note finale par étudiant</h2><table><tr><th>Étudiant</th><th>Matricule</th><th>Niveau</th><th>Note individuelle</th><th>Note finale</th><th>Résultat</th></tr>';
    foreach ($d['membres'] as $m) {
        if ($m['exclu']) {
            $res = '<b style="color:#b91c1c;">Retiré de la soutenance</b>' . ($m['motif'] ? '<br><span class="ev-muted">' . $h($m['motif']) . '</span>' : '');
        } elseif ($m['finale'] === null) {
            $res = '<span class="ev-muted">En attente</span>';
        } else {
            $res = $m['finale'] >= 10 ? '<b style="color:#1a7a32;">Validé</b>' : '<b style="color:#b91c1c;">Non validé</b>';
        }
        $o .= '<tr><td>' . $h($m['prenom'] . ' ' . $m['nom']) . '</td><td>' . $h($m['matricule']) . '</td><td>' . $h($m['niveau']) . '</td>'
            . '<td>' . ($m['note_indiv'] !== null ? $n($m['note_indiv'], 20) : '—') . '</td>'
            . '<td><b>' . ($m['finale'] !== null ? $n($m['finale'], 20) : '—') . '</b></td><td>' . $res . '</td></tr>';
    }
    $o .= '</table><div class="ev-muted" style="margin-top:4px;">Note finale = note individuelle si elle existe, sinon note du groupe (même règle que l\'export Lauréat).</div>';

    $o .= '<div class="ev-signs"><div>Le jury<br><br><br>____________________</div><div>L\'encadrant<br>' . $h($eq['encadrant']) . '<br><br>____________________</div><div>La direction des études<br><br><br>____________________</div></div>';
    $o .= '</div>';
    return $o;
}

// ---------------------------------------------------------------- projets partenaires : clôture + attestation
/** Clôture la participation d'un groupe partenaire et prévient les membres. */
function ev_cloturer(PDO $db, int $groupe_id, int $uid, string $bilan): bool {
    $st = $db->prepare("SELECT g.*, p.titre FROM groupes_partenariat g JOIN projets_partenariat p ON p.id = g.projet_id WHERE g.id = ?");
    $st->execute([$groupe_id]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if (!$g || $g['date_cloture']) return false;
    $db->prepare("UPDATE groupes_partenariat SET date_cloture = NOW(), cloture_par = ?, bilan = ? WHERE id = ?")->execute([$uid, $bilan ?: null, $groupe_id]);
    $st = $db->prepare("SELECT e.utilisateur_id FROM groupes_partenariat_membres m JOIN etudiants e ON e.id = m.etudiant_id WHERE m.groupe_id = ?");
    $st->execute([$groupe_id]);
    $ins = $db->prepare("INSERT INTO notifications (utilisateur_id, type, titre, message, lu, lien) VALUES (?, 'projet', ?, ?, 0, 'parcours.php')");
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) {
        $ins->execute([$u, 'Attestation de participation disponible', 'Le projet partenaire « ' . $g['titre'] . ' » est clôturé. Vous pouvez imprimer votre attestation de participation.']);
    }
    return true;
}
function ev_rouvrir(PDO $db, int $groupe_id): void {
    $db->prepare("UPDATE groupes_partenariat SET date_cloture = NULL, cloture_par = NULL WHERE id = ?")->execute([$groupe_id]);
}

/** Données de l'attestation (null si le groupe n'est pas clôturé ou l'étudiant n'en fait pas partie). */
function ev_attestation_donnees(PDO $db, int $groupe_id, int $etudiant_id): ?array {
    $st = $db->prepare("SELECT g.*, p.titre, p.organisation, p.domaine, p.duree_semestres, p.periode,
                               TRIM(CONCAT(COALESCE(u.prenom,''),' ',COALESCE(u.nom,''))) AS encadrant
                        FROM groupes_partenariat g JOIN projets_partenariat p ON p.id = g.projet_id
                        LEFT JOIN enseignants en ON en.id = g.enseignant_id LEFT JOIN utilisateurs u ON u.id = en.utilisateur_id
                        WHERE g.id = ?");
    $st->execute([$groupe_id]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if (!$g || empty($g['date_cloture'])) return null;
    $st = $db->prepare("SELECT e.id, e.matricule, e.niveau, u.nom, u.prenom FROM groupes_partenariat_membres m JOIN etudiants e ON e.id = m.etudiant_id JOIN utilisateurs u ON u.id = e.utilisateur_id WHERE m.groupe_id = ? AND e.id = ?");
    $st->execute([$groupe_id, $etudiant_id]);
    $etu = $st->fetch(PDO::FETCH_ASSOC);
    return $etu ? ['g' => $g, 'etu' => $etu] : null;
}

function ev_attestation_html(array $d, string $signature = '', string $tampon = ''): string {
    $h = 'ev_h'; $g = $d['g']; $e = $d['etu'];
    $debut = $g['date_creation'] ? date('d/m/Y', strtotime($g['date_creation'])) : '—';
    $fin = date('d/m/Y', strtotime($g['date_cloture']));
    $o = '<div class="ev-doc" style="padding:50px 56px;">';
    $o .= '<div class="ev-entete"><div class="ev-logo">Sup<span>Num</span><div class="ev-muted" style="font-weight:400;">Institut Supérieur du Numérique</div></div>'
        . '<div class="ev-muted" style="text-align:right;">Réf. ATT-DL-' . date('Y', strtotime($g['date_cloture'])) . '-' . str_pad((string)(int)$g['id'], 4, '0', STR_PAD_LEFT) . '-' . (int)$e['id'] . '</div></div>';
    $o .= '<h1 style="margin-top:40px;font-size:24px;letter-spacing:.04em;">ATTESTATION DE PARTICIPATION</h1>';
    $o .= '<div style="text-align:center;" class="ev-muted">Projets avec les organisations partenaires</div>';
    $o .= '<p style="margin-top:40px;font-size:15px;line-height:1.9;">L\'Institut Supérieur du Numérique (SupNum) atteste que <b>' . $h($e['prenom'] . ' ' . $e['nom']) . '</b>, '
        . 'matricule <b>' . $h($e['matricule']) . '</b>, étudiant(e) en <b>' . $h($e['niveau']) . '</b>, '
        . 'a participé au projet partenaire <b>« ' . $h($g['titre']) . ' »</b>'
        . ($g['organisation'] ? ', proposé par l\'organisation partenaire <b>' . $h($g['organisation']) . '</b>' : '')
        . ', au sein de l\'équipe <b>' . $h($g['nom']) . '</b>'
        . ($g['encadrant'] ? ', sous l\'encadrement de <b>' . $h($g['encadrant']) . '</b>' : '')
        . ', du <b>' . $debut . '</b> au <b>' . $fin . '</b>.</p>';
    if (!empty($g['bilan'])) $o .= '<p style="font-size:14px;"><b>Appréciation de l\'encadrant :</b> ' . nl2br($h($g['bilan'])) . '</p>';
    $o .= '<p style="font-size:13px;" class="ev-muted">Cette participation est facultative et ne donne pas lieu à une note. La présente attestation est délivrée pour servir et valoir ce que de droit.</p>';
    $o .= '<div class="ev-signs" style="margin-top:60px;"><div></div><div>Fait à Nouakchott, le ' . date('d/m/Y') . '<br>Pour SupNum,<br>'
        . ($signature ? '<img src="' . $signature . '" alt="Signature">' : '<br><br>')
        . ($tampon ? '<img src="' . $tampon . '" alt="Tampon" style="margin-left:-30px;opacity:.9;">' : '')
        . '<br>____________________</div></div>';
    $o .= '</div>';
    return $o;
}

// ---------------------------------------------------------------- parcours projet d'un étudiant
function ev_parcours(PDO $db, int $etudiant_id): array {
    $internes = [];
    try {
        $st = $db->prepare("SELECT eq.id AS equipe_id, eq.nom AS equipe, eq.date_creation, eq.archivee, eq.semestre_archive, p.titre, " . ev_niveau_sql($db) . " AS projet_niveau,
                                   " . ce_noms_sql($db) . " AS encadrant
                            FROM membres_equipe me JOIN equipes eq ON eq.id = me.equipe_id JOIN projets p ON p.id = eq.projet_id
                            WHERE me.etudiant_id = ? ORDER BY eq.date_creation DESC");
        $st->execute([$etudiant_id]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = ev_rapport_donnees($db, (int)$r['equipe_id']);
            $moi = null;
            foreach ($d['membres'] ?? [] as $m) if ((int)$m['id'] === $etudiant_id) $moi = $m;
            // Seules les notes PUBLIÉES sont montrées dans le parcours
            $ni_pub = $moi && $moi['note_indiv'] !== null && $moi['note_indiv_statut'] === 'publie';
            $finale = null;
            if ($moi && !$moi['exclu']) $finale = $ni_pub ? $moi['note_indiv'] : ($d['publie'] ? $d['total_groupe'] : null);
            $r['finale'] = $finale;
            $r['exclu'] = $moi['exclu'] ?? false;
            $r['taux'] = $d['taux'] ?? null;
            $internes[] = $r;
        }
    } catch (Exception $e) {}
    $partenaires = [];
    try {
        $st = $db->prepare("SELECT g.id AS groupe_id, g.nom AS equipe, g.date_creation, g.date_cloture, p.titre, p.organisation,
                                   TRIM(CONCAT(COALESCE(u.prenom,''),' ',COALESCE(u.nom,''))) AS encadrant
                            FROM groupes_partenariat_membres m JOIN groupes_partenariat g ON g.id = m.groupe_id JOIN projets_partenariat p ON p.id = g.projet_id
                            LEFT JOIN enseignants en ON en.id = g.enseignant_id LEFT JOIN utilisateurs u ON u.id = en.utilisateur_id
                            WHERE m.etudiant_id = ? ORDER BY g.date_creation DESC");
        $st->execute([$etudiant_id]);
        $partenaires = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}
    $niveaux = [];
    try {
        $st = $db->prepare("SELECT ancien_niveau, nouveau_niveau, source, date_changement FROM etudiants_niveaux WHERE etudiant_id = ? ORDER BY date_changement");
        $st->execute([$etudiant_id]);
        $niveaux = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}
    return ['internes' => $internes, 'partenaires' => $partenaires, 'niveaux' => $niveaux];
}

/** Tableau HTML du parcours (utilisé côté admin et étudiant). $base = chemin vers la racine. */
function ev_parcours_html(array $p, int $etudiant_id, string $base = '../'): string {
    $h = 'ev_h';
    $o = '';
    if (!empty($p['niveaux'])) {
        $o .= '<h3 style="margin:10px 0 8px;font-size:16px;"><i class="fas fa-stairs"></i> Progression</h3><div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;font-size:13px;margin-bottom:10px;">';
        $o .= '<span class="badge badge-info">' . $h($p['niveaux'][0]['ancien_niveau'] ?: '?') . '</span>';
        foreach ($p['niveaux'] as $n) $o .= ' → <span class="badge badge-info" title="' . $h(($n['source'] ?: '') . ' le ' . date('d/m/Y', strtotime($n['date_changement']))) . '">' . $h($n['nouveau_niveau']) . '</span>';
        $o .= '</div>';
    }
    $o .= '<h3 style="margin:10px 0 8px;font-size:16px;"><i class="fas fa-project-diagram"></i> Projets SupNum (notés)</h3>';
    if (!$p['internes']) $o .= '<p style="color:var(--text-muted);font-size:13px;">Aucun projet interne.</p>';
    else {
        $o .= '<div class="table-wrap"><table><thead><tr><th>Semestre</th><th>Projet</th><th>Équipe</th><th>Encadrant</th><th>Avancement</th><th>Note finale</th></tr></thead><tbody>';
        foreach ($p['internes'] as $r) {
            $note = $r['exclu'] ? '<span class="badge badge-danger">Retiré de la soutenance</span>'
                  : ($r['finale'] === null ? '<span class="badge badge-warning">Non publiée</span>'
                  : '<b>' . number_format((float)$r['finale'], 2, ',', ' ') . ' / 20</b> ' . ($r['finale'] >= 10 ? '<span class="badge badge-success">Validé</span>' : '<span class="badge badge-danger">Non validé</span>'));
            $sem = !empty($r['archivee']) ? ($r['semestre_archive'] ?: 'Semestre clôturé') : '<span class="badge badge-info">En cours</span>';
            $o .= '<tr><td>' . (!empty($r['archivee']) ? $h($sem) : $sem) . '</td><td><strong>' . $h($r['titre']) . '</strong>' . ($r['projet_niveau'] ? ' <small>(' . $h($r['projet_niveau']) . ')</small>' : '') . '</td>'
                . '<td>' . $h($r['equipe']) . '</td><td>' . $h($r['encadrant'] ?: '—') . '</td><td>' . ($r['taux'] !== null ? (int)$r['taux'] . ' %' : '—') . '</td><td>' . $note . '</td></tr>';
        }
        $o .= '</tbody></table></div>';
    }
    $o .= '<h3 style="margin:20px 0 8px;font-size:16px;"><i class="fas fa-handshake"></i> Projets partenaires (facultatifs, sans note)</h3>';
    if (!$p['partenaires']) $o .= '<p style="color:var(--text-muted);font-size:13px;">Aucun projet partenaire.</p>';
    else {
        $o .= '<div class="table-wrap"><table><thead><tr><th>Période</th><th>Projet</th><th>Organisation</th><th>Encadrant</th><th>Statut</th><th>Attestation</th></tr></thead><tbody>';
        foreach ($p['partenaires'] as $r) {
            $periode = ($r['date_creation'] ? date('m/Y', strtotime($r['date_creation'])) : '—') . ($r['date_cloture'] ? ' → ' . date('m/Y', strtotime($r['date_cloture'])) : '');
            $o .= '<tr><td>' . $periode . '</td><td><strong>' . $h($r['titre']) . '</strong><br><small>' . $h($r['equipe']) . '</small></td><td>' . $h($r['organisation'] ?: '—') . '</td><td>' . $h($r['encadrant'] ?: '—') . '</td>'
                . '<td>' . ($r['date_cloture'] ? '<span class="badge badge-success">Terminé</span>' : '<span class="badge badge-info">En cours</span>') . '</td>'
                . '<td>' . ($r['date_cloture'] ? '<a class="btn btn-primary btn-sm" href="' . $h($base) . 'attestation_devlab.php?groupe=' . (int)$r['groupe_id'] . '&etudiant=' . $etudiant_id . '" target="_blank"><i class="fas fa-award"></i> Attestation</a>' : '<span style="color:var(--text-muted);font-size:12px;">après clôture</span>') . '</td></tr>';
        }
        $o .= '</tbody></table></div>';
    }
    return $o;
}
