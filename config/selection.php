<?php
// ============================================================
// config/selection.php — Étape 2 DevLab : Analyse et sélection d'un projet partenaire
// Grille : faisabilité + niveau de maturité (0 à 3) + disponibilité des données
//          + nombre d'étudiants + niveaux concernés (L1 … M2) + durée (1 ou 2 semestres) + période
//          + décision (retenu / refusé) avec motif obligatoire.
// ============================================================
require_once __DIR__ . '/niveau_utilisateur.php';

const SEL_NB_MIN = 3;   // nombre d'étudiants demandés : choix proposés
const SEL_NB_MAX = 8;

function sel_faisabilites(): array {
    return [
        'faisable'        => ['Faisable', 'badge-success'],
        'sous_conditions' => ['Faisable sous conditions', 'badge-warning'],
        'non_faisable'    => ['Non faisable', 'badge-danger'],
    ];
}

/** Niveaux de maturité 0 à 3 (définitions modifiables ici). */
function sel_maturites(): array {
    return [
        0 => ['Idée', "Besoin encore flou, pas de données identifiées."],
        1 => ['Besoin défini', "Le besoin est clair mais les données restent à collecter ou à préparer."],
        2 => ['Données disponibles', "Besoin clair et données existantes, quelques points à préciser."],
        3 => ['Prêt à démarrer', "Besoin, données et référent prêts : l'équipe peut commencer tout de suite."],
    ];
}

/** Disponibilité des données nécessaires au projet. */
function sel_disponibilites(): array {
    return [
        'disponibles'   => ['Disponibles', 'badge-success'],
        'partielles'    => ['Partiellement disponibles', 'badge-warning'],
        'a_collecter'   => ['À collecter', 'badge-warning'],
        'indisponibles' => ['Non disponibles', 'badge-danger'],
    ];
}

/** Niveaux demandés pour le projet : ['L2', 'M1']. */
function sel_niveaux(array $p): array {
    return array_values(array_intersect(array_keys(nu_niveaux()), explode(',', (string)($p['niveaux_cibles'] ?? ''))));
}

/** Période de rattachement au calendrier des semestres. */
function sel_periodes(): array {
    return [
        'S1'     => 'Semestre 1 (impair : S1, S3, S5)',
        'S2'     => 'Semestre 2 (pair : S2, S4, S6)',
        'annuel' => 'Annuel (S1 + S2)',
    ];
}

function sel_installer(PDO $db): void {
    static $fait = false;
    if ($fait) return;
    $fait = true;
    try { $cols = $db->query("SHOW COLUMNS FROM projets_partenariat")->fetchAll(PDO::FETCH_COLUMN); }
    catch (Exception $e) { return; }
    $ajouts = [
        'faisabilite'     => "VARCHAR(20) NULL",
        'maturite'        => "TINYINT NULL",
        'dispo_donnees'   => "VARCHAR(20) NULL",
        'nb_requis'       => "TINYINT NULL",
        'niveaux_cibles'  => "VARCHAR(40) NULL",
        'duree_semestres' => "TINYINT NULL",
        'periode'         => "VARCHAR(10) NULL",
        'decision'        => "VARCHAR(10) NULL",
        'decision_motif'  => "TEXT NULL",
        'date_evaluation' => "DATETIME NULL",
        'evalue_par'      => "INT NULL",
    ];
    foreach ($ajouts as $nom => $def) {
        if (!in_array($nom, $cols, true)) $db->exec("ALTER TABLE projets_partenariat ADD COLUMN $nom $def");
    }
}

/** Vrai si l'avis de sélection a été rempli. */
function sel_evalue(array $p): bool {
    return !empty($p['decision']);
}

/** Lit et vérifie la grille envoyée. Retourne [donnees, erreur]. */
function sel_lire_post(array $post): array {
    $d = [
        'faisabilite'     => $post['faisabilite'] ?? '',
        'maturite'        => $post['maturite'] ?? '',
        'dispo_donnees'   => $post['dispo_donnees'] ?? '',
        'nb_requis'       => (int)($post['nb_requis'] ?? 0),
        'niveaux_cibles'  => implode(',', array_intersect(array_keys(nu_niveaux()), (array)($post['niveaux_cibles'] ?? []))),
        'duree_semestres' => (int)($post['duree_semestres'] ?? 0),
        'periode'         => $post['periode'] ?? '',
        'decision'        => $post['decision'] ?? '',
        'decision_motif'  => trim($post['decision_motif'] ?? ''),
    ];
    if (!array_key_exists($d['faisabilite'], sel_faisabilites())) return [$d, "Choisissez la faisabilité."];
    if (!is_numeric($d['maturite']) || !array_key_exists((int)$d['maturite'], sel_maturites())) return [$d, "Choisissez le niveau de maturité (0 à 3)."];
    $d['maturite'] = (int)$d['maturite'];
    if (!isset(sel_disponibilites()[$d['dispo_donnees']])) return [$d, "Choisissez la disponibilité des données."];
    if (!in_array($d['decision'], ['retenu', 'refuse'], true)) return [$d, "Choisissez la décision : retenu ou refusé."];
    if (mb_strlen($d['decision_motif']) < 10) return [$d, "Motivez la décision (au moins une phrase)."];
    if ($d['decision'] === 'retenu') {
        if ($d['faisabilite'] === 'non_faisable') return [$d, "Un projet « non faisable » ne peut pas être retenu."];
        if ($d['nb_requis'] < SEL_NB_MIN || $d['nb_requis'] > SEL_NB_MAX) return [$d, "Choisissez le nombre d'étudiants demandés."];
        if ($d['niveaux_cibles'] === '') return [$d, "Cochez au moins un niveau (L1, L2, L3, M1 ou M2)."];
        if (!in_array($d['duree_semestres'], [1, 2], true)) return [$d, "Choisissez la durée : 1 ou 2 semestres."];
        if ($d['duree_semestres'] === 2) $d['periode'] = 'annuel';
        elseif (!in_array($d['periode'], ['S1', 'S2'], true)) return [$d, "Choisissez le semestre (S1 ou S2)."];
    } else {
        $d['duree_semestres'] = null;
        $d['periode'] = null;
        $d['nb_requis'] = null;
        $d['niveaux_cibles'] = null;
    }
    return [$d, ''];
}

/** Résumé court : « 1 semestre · Semestre 2 ». */
function sel_resume(array $p): string {
    if (empty($p['duree_semestres'])) return '';
    $per = sel_periodes()[$p['periode'] ?? ''] ?? '';
    return ((int)$p['duree_semestres'] === 2 ? '2 semestres' : '1 semestre') . ($per ? ' · ' . $per : '');
}

/** Équipe demandée : « 4 étudiants · L2, M1 ». */
function sel_equipe(array $p): string {
    return implode(' · ', array_filter([empty($p['nb_requis']) ? '' : (int)$p['nb_requis'] . ' étudiants', implode(', ', sel_niveaux($p))]));
}

/** Bloc « Avis de sélection » (admin et partenaire). */
function sel_bloc(array $p): string {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    if (!sel_evalue($p)) {
        if (in_array($p['statut'] ?? '', ['approuve', 'termine'], true)) {
            return '<div style="border:1px dashed var(--border);border-radius:10px;padding:10px 14px;margin:8px 0;font-size:13px;color:var(--text-muted);">'
                 . '<i class="fas fa-check"></i> Projet validé avant la mise en place de la grille de sélection.</div>';
        }
        return '<div style="border:1px dashed var(--border);border-radius:10px;padding:10px 14px;margin:8px 0;font-size:13px;color:var(--text-muted);">'
             . '<i class="fas fa-hourglass-half"></i> Avis de sélection : en cours d\'analyse par SUPNUM.</div>';
    }
    $f = sel_faisabilites()[$p['faisabilite']] ?? null;
    $m = sel_maturites()[(int)$p['maturite']] ?? null;
    $dd = sel_disponibilites()[$p['dispo_donnees'] ?? ''] ?? null;
    $retenu = $p['decision'] === 'retenu';
    $html  = '<div style="border:1px solid var(--border);border-left:4px solid ' . ($retenu ? 'var(--green-main)' : '#ef4444') . ';border-radius:10px;padding:12px 14px;margin:8px 0;background:var(--bg);font-size:13px;">';
    $html .= '<div style="font-weight:700;margin-bottom:8px;"><i class="fas fa-gavel"></i> Avis de sélection — '
           . ($retenu ? '<span class="badge badge-success">Retenu</span>' : '<span class="badge badge-danger">Refusé</span>') . '</div>';
    $html .= '<div style="display:flex;gap:18px;flex-wrap:wrap;margin-bottom:6px;">';
    if ($f) $html .= '<div><small style="color:var(--text-muted);">Faisabilité</small><br><span class="badge ' . $f[1] . '">' . $h($f[0]) . '</span></div>';
    if ($m) $html .= '<div><small style="color:var(--text-muted);">Maturité</small><br><b>' . (int)$p['maturite'] . '/3</b> — ' . $h($m[0]) . '</div>';
    if ($dd) $html .= '<div><small style="color:var(--text-muted);">Données</small><br><span class="badge ' . $dd[1] . '">' . $h($dd[0]) . '</span></div>';
    if ($retenu && sel_equipe($p)) $html .= '<div><small style="color:var(--text-muted);">Équipe demandée</small><br><b>' . $h(sel_equipe($p)) . '</b></div>';
    if ($retenu && sel_resume($p)) $html .= '<div><small style="color:var(--text-muted);">Durée</small><br><b>' . $h(sel_resume($p)) . '</b></div>';
    $html .= '</div>';
    $html .= '<div><small style="color:var(--text-muted);">Motif de la décision</small><br>' . nl2br($h($p['decision_motif'])) . '</div>';
    if (!empty($p['date_evaluation'])) $html .= '<div style="margin-top:6px;font-size:11px;color:var(--text-muted);">Avis rendu le ' . date('d/m/Y', strtotime($p['date_evaluation'])) . '</div>';
    $html .= '</div>';
    return $html;
}

/** Formulaire de la grille d'évaluation (admin). */
function sel_formulaire(array $p): string {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $id = (int)$p['id'];
    $sel = fn($a, $b) => ((string)$a === (string)$b && $a !== null && $a !== '') ? ' selected' : '';
    $chk = fn($a, $b) => ((string)$a === (string)$b) ? ' checked' : '';
    $o = '<form method="POST" class="sel-form" style="border:1px solid var(--border);border-radius:10px;padding:14px;margin:10px 0;background:var(--surface);">';
    $o .= '<input type="hidden" name="action" value="evaluer"><input type="hidden" name="projet_id" value="' . $id . '">';
    $o .= '<div style="font-weight:700;margin-bottom:10px;"><i class="fas fa-clipboard-check"></i> Grille d\'analyse et de sélection</div>';
    $o .= '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;">';

    $o .= '<label style="font-size:12px;font-weight:600;">Faisabilité *<select name="faisabilite" required style="width:100%;padding:7px;margin-top:4px;border:1.5px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);"><option value="">Choisir…</option>';
    foreach (sel_faisabilites() as $k => [$lib]) $o .= '<option value="' . $k . '"' . $sel($p['faisabilite'] ?? '', $k) . '>' . $h($lib) . '</option>';
    $o .= '</select></label>';

    $o .= '<label style="font-size:12px;font-weight:600;">Niveau de maturité *<select name="maturite" required style="width:100%;padding:7px;margin-top:4px;border:1.5px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);"><option value="">Choisir…</option>';
    foreach (sel_maturites() as $k => [$lib, $desc]) $o .= '<option value="' . $k . '" title="' . $h($desc) . '"' . $sel($p['maturite'] ?? '', $k) . '>' . $k . ' — ' . $h($lib) . '</option>';
    $o .= '</select></label>';

    $o .= '<label style="font-size:12px;font-weight:600;">Disponibilité des données *<select name="dispo_donnees" required style="width:100%;padding:7px;margin-top:4px;border:1.5px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);"><option value="">Choisir…</option>';
    foreach (sel_disponibilites() as $k => [$lib]) $o .= '<option value="' . $k . '"' . $sel($p['dispo_donnees'] ?? '', $k) . '>' . $h($lib) . '</option>';
    $o .= '</select></label>';

    $o .= '<label style="font-size:12px;font-weight:600;" class="sel-retenu">Nombre d\'étudiants demandés *<select name="nb_requis" style="width:100%;padding:7px;margin-top:4px;border:1.5px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);"><option value="">Choisir…</option>';
    for ($n = SEL_NB_MIN; $n <= SEL_NB_MAX; $n++) $o .= '<option value="' . $n . '"' . $sel($p['nb_requis'] ?? '', $n) . '>' . $n . ' étudiants</option>';
    $o .= '</select></label>';

    $o .= '<label style="font-size:12px;font-weight:600;" class="sel-duree">Durée du projet *<select name="duree_semestres" style="width:100%;padding:7px;margin-top:4px;border:1.5px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);" onchange="selMaj(this.form)"><option value="">Choisir…</option>'
        . '<option value="1"' . $sel($p['duree_semestres'] ?? '', 1) . '>1 semestre</option><option value="2"' . $sel($p['duree_semestres'] ?? '', 2) . '>2 semestres (annuel)</option></select></label>';

    $o .= '<label style="font-size:12px;font-weight:600;" class="sel-periode">Semestre *<select name="periode" style="width:100%;padding:7px;margin-top:4px;border:1.5px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);"><option value="">Choisir…</option>'
        . '<option value="S1"' . $sel($p['periode'] ?? '', 'S1') . '>' . $h(sel_periodes()['S1']) . '</option><option value="S2"' . $sel($p['periode'] ?? '', 'S2') . '>' . $h(sel_periodes()['S2']) . '</option></select></label>';
    $o .= '</div>';

    $o .= '<fieldset class="sel-retenu" style="border:0;margin-top:12px;"><legend style="font-size:12px;font-weight:600;">Niveaux concernés * <small style="font-weight:400;color:var(--text-muted);">(un ou plusieurs)</small></legend>'
        . '<div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:6px;">';
    foreach (array_keys(nu_niveaux()) as $n) {
        $o .= '<label style="display:flex;gap:8px;align-items:center;padding:8px 14px;border:1.5px solid var(--border);border-radius:8px;background:var(--bg);font-size:14px;font-weight:600;cursor:pointer;">'
            . '<input type="checkbox" name="niveaux_cibles[]" value="' . $n . '" onchange="selMaj(this.form)"' . (in_array($n, sel_niveaux($p), true) ? ' checked' : '') . '> ' . $n . '</label>';
    }
    $o .= '</div></fieldset>';

    $o .= '<details style="margin:8px 0;font-size:12px;"><summary style="cursor:pointer;color:var(--blue-main);">Aide : que signifient les niveaux de maturité ?</summary><ul style="margin:6px 0 0 18px;">';
    foreach (sel_maturites() as $k => [$lib, $desc]) $o .= '<li><b>' . $k . ' — ' . $h($lib) . '</b> : ' . $h($desc) . '</li>';
    $o .= '</ul></details>';

    $o .= '<div style="margin:10px 0 6px;font-size:12px;font-weight:600;">Décision *</div><div style="display:flex;gap:16px;font-size:13px;">'
        . '<label><input type="radio" name="decision" value="retenu" required onchange="selMaj(this.form)"' . $chk($p['decision'] ?? '', 'retenu') . '> ✅ Retenu</label>'
        . '<label><input type="radio" name="decision" value="refuse" onchange="selMaj(this.form)"' . $chk($p['decision'] ?? '', 'refuse') . '> ❌ Refusé</label></div>';
    $o .= '<label style="display:block;font-size:12px;font-weight:600;margin-top:10px;">Motif de la décision * <small style="font-weight:400;color:var(--text-muted);">(envoyé à l\'organisation)</small>'
        . '<textarea name="decision_motif" rows="9" required minlength="10" style="width:100%;min-height:200px;resize:vertical;line-height:1.6;font-size:14px;padding:12px;margin-top:4px;border:1.5px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);font-family:inherit;" placeholder="Ex : Besoin clair et données disponibles ; projet adapté à des étudiants de L2.">' . $h($p['decision_motif'] ?? '') . '</textarea></label>';
    $o .= '<button type="submit" class="btn btn-green" style="margin-top:10px;"><i class="fas fa-save"></i> Enregistrer l\'avis et prévenir l\'organisation</button>';
    $o .= '</form>';
    return $o;
}

/** Script pour masquer équipe/durée/semestre si refusé, et le semestre si annuel. À afficher une fois par page. */
function sel_script(): string {
    return "<script>
function selMaj(f){
  var d=f.querySelector('input[name=decision]:checked'), ref=d&&d.value==='refuse';
  var du=f.querySelector('select[name=duree_semestres]'), pe=f.querySelector('select[name=periode]');
  f.querySelector('.sel-duree').style.display=ref?'none':'';
  f.querySelector('.sel-periode').style.display=(ref||du.value==='2')?'none':'';
  f.querySelectorAll('.sel-retenu').forEach(function(x){x.style.display=ref?'none':'';});
  f.querySelector('select[name=nb_requis]').required=!ref;
  var niv=f.querySelectorAll('input[name^=niveaux_cibles]'), un=Array.from(niv).some(function(c){return c.checked;});
  niv[0].setCustomValidity(ref||un?'':'Cochez au moins un niveau.');
  du.required=!ref; pe.required=!ref&&du.value!=='2';
}
document.querySelectorAll('form.sel-form').forEach(selMaj);
</script>";
}
